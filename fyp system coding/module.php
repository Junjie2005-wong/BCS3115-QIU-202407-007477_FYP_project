<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/random_forest.php';
start_app_session();
require_login();

$csrfToken = csrf_token();

const PREDICTION_LEVELS = RF_PERFORMANCE_LEVELS;
const MIN_TRAINING_SAMPLES = RF_MIN_TRAINING_SAMPLES;
const MIN_SAMPLES_PER_LEVEL = RF_MIN_SAMPLES_PER_LEVEL;
const ATTENDANCE_START_DATE = '2021-01-01';
const MODULE_PAGE_KEYS = [
    'attendance' => 'attendance',
    'competitions' => 'competition',
    'achievements' => 'achievement',
    'grading' => 'belt',
    'prediction' => 'prediction',
    'reports' => 'reports',
];

const DEFAULT_PERIOD_DAYS = 365;

function performance_features(PDO $pdo, int $studentId, string $asOf, int $periodDays = DEFAULT_PERIOD_DAYS): array
{
    $asOfDate = new DateTimeImmutable($asOf);
    $periodStartDate = $periodDays > 0
        ? $asOfDate->modify('-' . max(1, $periodDays - 1) . ' days')
        : new DateTimeImmutable(ATTENDANCE_START_DATE);
    $recent30dStartStr = $asOfDate->modify('-29 days')->format('Y-m-d');

    $stuStmt = $pdo->prepare(
        'SELECT s.belt_level, DATE(s.created_at) AS created_date,
                sdf.total_sessions_scheduled, sdf.total_sessions_attended,
                sdf.attendance_rate AS dataset_attendance_rate,
                sdf.recent_30d_attendance_rate AS dataset_recent_30d,
                sdf.consecutive_absence_max AS dataset_consec_abs,
                sdf.first_observed_session_date
         FROM students s
         LEFT JOIN student_dataset_features sdf ON sdf.student_id = s.id
         WHERE s.id = ? LIMIT 1'
    );
    $stuStmt->execute([$studentId]);
    $stuInfo = $stuStmt->fetch() ?: [];

    $earliestStmt = $pdo->prepare(
        "SELECT MIN(dt) FROM (
            SELECT MIN(session_date) AS dt FROM attendance_history WHERE student_id = ? AND status IN ('Present', 'Absent')
            UNION ALL
            SELECT MIN(attended_on) AS dt FROM attendance WHERE student_id = ? AND activity = 'Training'
        ) t"
    );
    $earliestStmt->execute([$studentId, $studentId]);
    $earliestAtt = $earliestStmt->fetchColumn();

    $startCandidates = [];
    foreach ([$earliestAtt, $stuInfo['first_observed_session_date'] ?? null, $stuInfo['created_date'] ?? null] as $candidate) {
        if (is_string($candidate) && module_valid_date($candidate)) {
            $startCandidates[] = $candidate;
        }
    }
    $studentStartStr = $startCandidates ? min($startCandidates) : $periodStartDate->format('Y-m-d');
    $effectiveStartStr = $periodDays > 0
        ? max($studentStartStr, $periodStartDate->format('Y-m-d'))
        : $studentStartStr;
    if ($effectiveStartStr > $asOf) {
        $effectiveStartStr = $asOf;
    }
    $effectiveStartDate = new DateTimeImmutable($effectiveStartStr);
    $actualPeriodLength = max(1, (int) $effectiveStartDate->diff($asOfDate)->days + 1);

    // Cap attendance evaluation at the latest date with any recorded training attendance
    // so unlogged future/holiday sessions do not create false consecutive absences.
    $latestRecordedStmt = $pdo->prepare(
        "SELECT GREATEST(
             COALESCE((SELECT MAX(session_date) FROM attendance_history WHERE session_date <= ? AND status IN ('Present', 'Absent')), '1900-01-01'),
             COALESCE((SELECT MAX(attended_on) FROM attendance WHERE activity = 'Training' AND attended_on <= ?), '1900-01-01')
         ) AS latest_recorded"
    );
    $latestRecordedStmt->execute([$asOf, $asOf]);
    $latestRecordedAtt = (string) ($latestRecordedStmt->fetchColumn() ?: '');
    $attendanceEndStr = ($latestRecordedAtt !== '' && $latestRecordedAtt > '1900-01-01' && $latestRecordedAtt < $asOf)
        ? $latestRecordedAtt
        : $asOf;
    $recent30dStartStr = (new DateTimeImmutable($attendanceEndStr))->modify('-29 days')->format('Y-m-d');

    // 1. Attendance: attended_sessions, eligible_sessions, attendance_rate, recent 30d rate, max consecutive absences
    $sessionStatusStmt = $pdo->prepare(
        "SELECT ts.session_date,
                CASE WHEN combined.status = 'Present' THEN 'Present' ELSE 'Absent' END AS status
         FROM training_sessions ts
         LEFT JOIN (
             SELECT h.student_id, h.session_date,
                    CASE WHEN a.id IS NULL THEN h.status ELSE 'Present' END AS status
             FROM attendance_history h
             LEFT JOIN attendance a
               ON a.student_id = h.student_id
              AND a.activity = 'Training'
              AND a.attended_on = h.session_date
             WHERE h.student_id = ? AND h.status IN ('Present', 'Absent')
             UNION ALL
             SELECT a.student_id, a.attended_on AS session_date, 'Present' AS status
             FROM attendance a
             WHERE a.student_id = ? AND a.activity = 'Training'
               AND NOT EXISTS (
                   SELECT 1 FROM attendance_history h
                   WHERE h.student_id = a.student_id
                     AND h.session_date = a.attended_on
               )
         ) combined ON combined.session_date = ts.session_date
         WHERE ts.session_date BETWEEN ? AND ?
         ORDER BY ts.session_date ASC"
    );
    $sessionStatusStmt->execute([$studentId, $studentId, $effectiveStartStr, $attendanceEndStr]);
    $sessionRows = $sessionStatusStmt->fetchAll();

    $eligibleSessions = count($sessionRows);
    $attendedSessions = 0;
    $maxConsecAbsences = 0;
    $currentStreak = 0;
    $recentEligible = 0;
    $recentPresent = 0;

    foreach ($sessionRows as $sr) {
        $isPresent = ($sr['status'] === 'Present');
        if ($isPresent) {
            $attendedSessions++;
            $currentStreak = 0;
        } else {
            $currentStreak++;
            if ($currentStreak > $maxConsecAbsences) {
                $maxConsecAbsences = $currentStreak;
            }
        }
        if ((string) $sr['session_date'] >= $recent30dStartStr) {
            $recentEligible++;
            if ($isPresent) {
                $recentPresent++;
            }
        }
    }

    $attendanceRate = rf_calculate_attendance_rate((float) $attendedSessions, (float) $eligibleSessions);
    $recent30dRate = $recentEligible > 0
        ? rf_calculate_attendance_rate((float) $recentPresent, (float) $recentEligible)
        : $attendanceRate;

    // Fall back to imported 500-student summary counts when live/history sessions are absent.
    if ($attendedSessions === 0) {
        $dsScheduled = (int) ($stuInfo['total_sessions_scheduled'] ?? 0);
        $dsAttended = (int) ($stuInfo['total_sessions_attended'] ?? 0);
        if ($dsScheduled > 0 && $dsAttended > 0) {
            $eligibleSessions = $dsScheduled;
            $attendedSessions = min($dsAttended, $dsScheduled);
            $attendanceRate = rf_calculate_attendance_rate((float) $attendedSessions, (float) $eligibleSessions);
            if (isset($stuInfo['dataset_recent_30d']) && is_numeric($stuInfo['dataset_recent_30d'])) {
                $recent30dRate = round(((float) $stuInfo['dataset_recent_30d']) * 100, 2);
            }
            if (isset($stuInfo['dataset_consec_abs']) && is_numeric($stuInfo['dataset_consec_abs'])) {
                $maxConsecAbsences = (int) $stuInfo['dataset_consec_abs'];
            }
        } elseif ($eligibleSessions === 0 && isset($stuInfo['dataset_attendance_rate']) && is_numeric($stuInfo['dataset_attendance_rate'])) {
            $attendanceRate = round(((float) $stuInfo['dataset_attendance_rate']) * 100, 2);
            $recent30dRate = isset($stuInfo['dataset_recent_30d']) && is_numeric($stuInfo['dataset_recent_30d'])
                ? round(((float) $stuInfo['dataset_recent_30d']) * 100, 2)
                : $attendanceRate;
            $maxConsecAbsences = (int) ($stuInfo['dataset_consec_abs'] ?? 0);
        }
    }

    if ($eligibleSessions === 0 && $attendanceRate === 0.0) {
        $totalSessions = (int) $pdo->query('SELECT COUNT(*) FROM training_sessions')->fetchColumn();
        if ($totalSessions === 0) {
            throw new InvalidArgumentException('Record at least one training session before assessing or predicting performance.');
        }
    }

    // Context: dominant training_type within the observation period
    $trainingType = 'Regular';
    try {
        $ttStmt = $pdo->prepare(
            'SELECT training_type, COUNT(*) AS cnt
             FROM training_sessions
             WHERE session_date BETWEEN ? AND ?
             GROUP BY training_type
             ORDER BY cnt DESC
             LIMIT 1'
        );
        $ttStmt->execute([$effectiveStartStr, $asOf]);
        $ttRow = $ttStmt->fetch();
        if ($ttRow && !empty($ttRow['training_type'])) {
            $trainingType = (string) $ttRow['training_type'];
        }
    } catch (Throwable $ignored) {
        $trainingType = 'Regular';
    }

    // 2. Competition & 3. Achievement: cleanly separate podium medals, competition losses, and general achievements
    $compDatesStmt = $pdo->prepare(
        "SELECT DISTINCT attended_on FROM attendance
         WHERE student_id = ? AND activity = 'Competition' AND attended_on BETWEEN ? AND ?"
    );
    $compDatesStmt->execute([$studentId, $effectiveStartStr, $asOf]);
    $compAttDates = array_fill_keys($compDatesStmt->fetchAll(PDO::FETCH_COLUMN), true);

    $achRowsStmt = $pdo->prepare(
        'SELECT title, achievement_type, achieved_on
         FROM achievements
         WHERE student_id = ? AND achieved_on IS NOT NULL AND achieved_on BETWEEN ? AND ?'
    );
    $achRowsStmt->execute([$studentId, $effectiveStartStr, $asOf]);
    $achRows = $achRowsStmt->fetchAll();

    $goldCount = 0;
    $silverCount = 0;
    $bronzeCount = 0;
    $generalAchCount = 0;
    $lossRecords = 0;
    $compResultDates = [];

    foreach ($achRows as $ar) {
        $atype = strtolower(trim((string) ($ar['achievement_type'] ?? '')));
        $title = strtolower(trim((string) ($ar['title'] ?? '')));
        $dt = (string) $ar['achieved_on'];

        if (
            in_array($atype, ['competition participant (no medal)', 'participant (no medal)', 'competition participant', 'lost', 'did not place'], true)
            || str_contains($atype, 'no medal')
        ) {
            $lossRecords++;
            $compResultDates[$dt] = true;
        } elseif (
            in_array($atype, ['champion (gold)', 'gold', 'champion'], true)
            || str_contains($title, 'gold')
            || str_contains($title, 'champion')
        ) {
            $goldCount++;
            $compResultDates[$dt] = true;
        } elseif (
            in_array($atype, ['first runner-up (silver)', 'silver', 'first runner-up'], true)
            || str_contains($title, 'silver')
            || str_contains($title, 'first runner-up')
        ) {
            $silverCount++;
            $compResultDates[$dt] = true;
        } elseif (
            in_array($atype, ['second runner-up (bronze)', 'bronze', 'second runner-up'], true)
            || str_contains($title, 'bronze')
            || str_contains($title, 'second runner-up')
        ) {
            $bronzeCount++;
            $compResultDates[$dt] = true;
        } else {
            $generalAchCount++;
        }
    }

    $competitionWins = $goldCount + $silverCount + $bronzeCount;
    $unmatchedAttLosses = 0;
    foreach (array_keys($compAttDates) as $attDate) {
        if (!isset($compResultDates[$attDate])) {
            $unmatchedAttLosses++;
        }
    }
    $competitionLosses = $lossRecords + $unmatchedAttLosses;
    $competitionCount = $competitionWins + $competitionLosses;
    $competitionWinRate = $competitionCount > 0 ? round(($competitionWins / $competitionCount) * 100.0, 2) : 0.0;
    $competitionResultScore = ($goldCount * 3) + ($silverCount * 2) + ($bronzeCount * 1);

    // Earned achievements exclude Competition Participant (No Medal) losses
    $achievementCount = $competitionWins + $generalAchCount;

    if ($goldCount > 0) {
        $achievementTypeCode = 4;
        $competitionOutcome = 4;
    } elseif ($silverCount > 0) {
        $achievementTypeCode = 3;
        $competitionOutcome = 3;
    } elseif ($bronzeCount > 0) {
        $achievementTypeCode = 2;
        $competitionOutcome = 2;
    } else {
        $achievementTypeCode = $generalAchCount > 0 ? 1 : 0;
        $competitionOutcome = $competitionCount > 0 ? 1 : 0;
    }

    // 4. Belt Progression: current_belt, previous_belt, ordinal ranks, belt_change, grading attempts & pass rate
    $gradingStmt = $pdo->prepare(
        'SELECT previous_belt, belt_level, grading_date, result
         FROM belt_gradings
         WHERE student_id = ? AND grading_date IS NOT NULL AND grading_date <= ?
         ORDER BY grading_date ASC, id ASC'
    );
    $gradingStmt->execute([$studentId, $asOf]);
    $allGradings = $gradingStmt->fetchAll();

    $gradingAttempts = 0;
    $periodPassed = [];
    $priorPassed = [];
    foreach ($allGradings as $g) {
        $gDate = (string) $g['grading_date'];
        $isPassed = in_array(strtolower(trim((string) ($g['result'] ?? ''))), ['pass', 'passed'], true);
        if ($gDate >= $effectiveStartStr) {
            $gradingAttempts++;
            if ($isPassed) {
                $periodPassed[] = $g;
            }
        } elseif ($isPassed) {
            $priorPassed[] = $g;
        }
    }
    $beltProgression = count($periodPassed);
    $gradingPassRate = $gradingAttempts > 0 ? round(($beltProgression / $gradingAttempts) * 100.0, 2) : 0.0;

    $currentBelt = $periodPassed
        ? (string) $periodPassed[count($periodPassed) - 1]['belt_level']
        : ($priorPassed ? (string) $priorPassed[count($priorPassed) - 1]['belt_level'] : ($stuInfo['belt_level'] ?? null));

    if ($periodPassed && !empty($periodPassed[0]['previous_belt'])) {
        $previousBelt = (string) $periodPassed[0]['previous_belt'];
    } elseif ($priorPassed) {
        $previousBelt = (string) $priorPassed[count($priorPassed) - 1]['belt_level'];
    } else {
        $previousBelt = $beltProgression === 0 ? $currentBelt : null;
    }

    $currentBeltRank = belt_level_to_rank($currentBelt);
    if ($previousBelt !== null && $previousBelt !== '') {
        $previousBeltRank = belt_level_to_rank($previousBelt);
    } elseif ($beltProgression > 0 && $currentBeltRank > 0) {
        $previousBeltRank = max(0, $currentBeltRank - $beltProgression);
    } else {
        $previousBeltRank = $currentBeltRank;
    }
    $beltChange = max(0, $currentBeltRank - $previousBeltRank);
    if ($beltChange === 0 && $beltProgression > 0 && $currentBeltRank === 0) {
        $beltChange = $beltProgression;
    }

    return [
        'period_length' => $actualPeriodLength,
        'training_type' => $trainingType,
        'training_type_code' => training_type_to_code($trainingType),
        'attended_sessions' => $attendedSessions,
        'eligible_sessions' => $eligibleSessions,
        'attendance_rate' => $attendanceRate,
        'recent_30d_attendance_rate' => $recent30dRate,
        'max_consecutive_absences' => $maxConsecAbsences,
        'competition_count' => $competitionCount,
        'competition_wins' => $competitionWins,
        'competition_losses' => $competitionLosses,
        'competition_win_rate' => $competitionWinRate,
        'competition_outcome' => $competitionOutcome,
        'competition_result_score' => $competitionResultScore,
        'achievement_count' => $achievementCount,
        'achievement_type_code' => $achievementTypeCode,
        'gold_count' => $goldCount,
        'silver_count' => $silverCount,
        'bronze_count' => $bronzeCount,
        'general_achievement_count' => $generalAchCount,
        'current_belt' => $currentBelt,
        'previous_belt' => $previousBelt,
        'current_belt_rank' => $currentBeltRank,
        'previous_belt_rank' => $previousBeltRank,
        'belt_change' => $beltChange,
        'belt_progression' => $beltProgression,
        'grading_attempts' => $gradingAttempts,
        'grading_pass_rate' => $gradingPassRate,
    ];
}

function module_valid_date(string $value): bool
{
    if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value)) {
        return false;
    }

    [$year, $month, $day] = array_map('intval', explode('-', $value));
    return checkdate($month, $day, $year);
}

function module_text_length(string $value): int
{
    $length = preg_match_all('/./us', $value, $matches);
    return $length === false ? PHP_INT_MAX : $length;
}

function active_module_student_id(PDO $pdo, mixed $rawId): int
{
    $studentId = filter_var($rawId, FILTER_VALIDATE_INT);
    if (!$studentId || $studentId < 1) {
        throw new InvalidArgumentException('Select a valid student.');
    }

    $studentStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM students WHERE id = ? AND account_status = 'active'"
    );
    $studentStmt->execute([$studentId]);
    if ((int) $studentStmt->fetchColumn() !== 1) {
        throw new InvalidArgumentException('Select an active student.');
    }
    return (int) $studentId;
}

function train_performance_forest_with_metrics(array $assessments): array
{
    return rf_train_performance_forest($assessments);
}

function predict_performance(array $model, array $features): array
{
    return rf_predict_performance($model, $features);
}

function attendance_model_dataset(PDO $pdo, string $cutoffDate, int $forecastWeekday): array
{
    return rf_attendance_model_dataset($pdo, $cutoffDate, $forecastWeekday);
}

function train_attendance_forest(array $trainingRows): array
{
    return rf_train_attendance_forest($trainingRows);
}

function predict_attendance(array $trees, array $features): array
{
    return rf_predict_attendance($trees, $features);
}

function next_training_date(string $fromDate): string
{
    $date = new DateTimeImmutable($fromDate);
    do {
        $date = $date->modify('+1 day');
    } while (!in_array((int) $date->format('w'), [0, 4, 6], true));
    return $date->format('Y-m-d');
}

function build_report_data(PDO $pdo, string $reportType, string $fromDate, string $toDate, int $studentId = 0): array
{
    $fromDate = module_valid_date($fromDate) ? $fromDate : ATTENDANCE_START_DATE;
    $toDate = module_valid_date($toDate) ? $toDate : date('Y-m-d');
    if ($fromDate > $toDate) {
        [$fromDate, $toDate] = [$toDate, $fromDate];
    }

    if ($reportType === 'student_roster') {
        $query =
            "SELECT s.full_name, s.student_code, COALESCE(s.belt_level, 'Unassigned') AS belt_level,
                    s.account_status,
                    (SELECT COUNT(*) FROM attendance a WHERE a.student_id = s.id)
                    + (SELECT COUNT(*) FROM attendance_history h
                       WHERE h.student_id = s.id AND h.status IN ('Present', 'Absent')
                         AND NOT EXISTS (
                             SELECT 1 FROM attendance a
                             WHERE a.student_id = h.student_id
                               AND a.activity = 'Training'
                               AND a.attended_on = h.session_date
                         )) AS total_attendance,
                    (SELECT COUNT(*) FROM achievements ac WHERE ac.student_id = s.id) AS achievement_count,
                    (SELECT COUNT(*) FROM belt_gradings bg WHERE bg.student_id = s.id AND LOWER(bg.result) IN ('pass', 'passed')) AS passed_gradings
             FROM students s
             WHERE s.account_status IN ('active', 'inactive')
             " . ($studentId > 0 ? 'AND s.id = ? ' : '') . 'ORDER BY s.full_name ASC';
        $stmt = $pdo->prepare($query);
        $stmt->execute($studentId > 0 ? [$studentId] : []);
        return [
            'title' => 'Student Roster & Progression Report',
            'period' => 'Current roster · lifetime totals',
            'headers' => ['Student Name', 'Student Code', 'Belt Level', 'Status', 'Total Attendance', 'Achievements', 'Passed Gradings'],
            'rows' => array_map(static fn(array $r): array => [
                $r['full_name'],
                $r['student_code'],
                $r['belt_level'],
                $r['account_status'],
                (string) $r['total_attendance'],
                (string) $r['achievement_count'],
                (string) $r['passed_gradings'],
            ], $stmt->fetchAll()),
        ];
    }

    if ($reportType === 'competitions_achievements') {
        $query =
            "SELECT s.full_name, s.student_code, a.title, a.achievement_type, COALESCE(CAST(a.achieved_on AS CHAR), '—') AS achieved_on
             FROM achievements a
             JOIN students s ON s.id = a.student_id
             WHERE a.achieved_on BETWEEN ? AND ?
             " . ($studentId > 0 ? 'AND s.id = ? ' : '') . 'ORDER BY a.achieved_on DESC, s.full_name ASC';
        $stmt = $pdo->prepare($query);
        $params = [$fromDate, $toDate];
        if ($studentId > 0) {
            $params[] = $studentId;
        }
        $stmt->execute($params);
        return [
            'title' => 'Student Achievements & Medal Report',
            'period' => $fromDate . ' to ' . $toDate,
            'headers' => ['Student Name', 'Student Code', 'Achievement / Event Title', 'Award Type', 'Date'],
            'rows' => array_map(static fn(array $r): array => [
                $r['full_name'],
                $r['student_code'],
                $r['title'],
                $r['achievement_type'],
                $r['achieved_on'],
            ], $stmt->fetchAll()),
        ];
    }

    if ($reportType === 'performance_predictions') {
        $baseSelect =
            "SELECT p.student_id, s.full_name, s.student_code, p.predicted_level, p.vote_share,
                    p.vote_high_pct, p.vote_medium_pct, p.vote_low_pct,
                    p.performance_score, p.attendance_score, p.competition_score, p.achievement_score, p.belt_score,
                    p.risk_level, p.grading_readiness, p.competition_readiness, p.analysis_summary,
                    p.attended_sessions, p.eligible_sessions, p.attendance_rate,
                    p.recent_30d_attendance_rate, p.max_consecutive_absences,
                    p.competition_count, p.competition_wins, p.competition_losses, p.competition_win_rate,
                    p.competition_outcome, p.competition_result_score,
                    p.achievement_count, p.achievement_type_code, p.gold_count, p.silver_count, p.bronze_count, p.general_achievement_count,
                    p.current_belt, p.previous_belt, p.current_belt_rank, p.previous_belt_rank, p.belt_change, p.belt_progression,
                    p.grading_attempts, p.grading_pass_rate,
                    p.attendance_dt_level, p.competition_dt_level, p.achievement_dt_level, p.belt_dt_level,
                    p.period_length, p.training_type, p.training_sample_count,
                    p.generated_at
             FROM model_predictions p
             JOIN (
                 SELECT student_id, MAX(id) AS latest_id
                 FROM model_predictions
                 GROUP BY student_id
             ) latest ON latest.latest_id = p.id
             JOIN students s ON s.id = p.student_id";
        $allLatestRows = $pdo->query(
            $baseSelect . " ORDER BY FIELD(p.predicted_level, 'High', 'Medium', 'Low'), s.full_name ASC"
        )->fetchAll();
        $cohortBench = rf_compute_cohort_benchmarks($allLatestRows);

        $filteredRows = $studentId > 0
            ? array_values(array_filter($allLatestRows, static fn(array $r): bool => (int) $r['student_id'] === $studentId))
            : $allLatestRows;

        $detailedProfiles = [];
        $tableRows = [];
        foreach ($filteredRows as $r) {
            $eval = rf_build_detailed_evaluation(
                $r,
                (string) $r['predicted_level'],
                (float) $r['vote_share'],
                rf_extract_row_vote_percentages($r),
                rf_extract_row_specialists($r),
                $cohortBench
            );
            $detailedProfiles[] = ['row' => $r, 'eval' => $eval];
            $ds = $eval['domain_scores'];
            $vp = $eval['vote_percentages'];
            $tableRows[] = [
                (string) $r['full_name'],
                (string) $r['student_code'],
                number_format((float) $eval['performance_score'], 1) . '/100',
                (string) $eval['predicted_level'] . ' (' . $eval['performance_band'] . ')',
                'H ' . number_format((float) $vp['High'], 0) . '% / M ' . number_format((float) $vp['Medium'], 0) . '% / L ' . number_format((float) $vp['Low'], 0) . '%',
                sprintf('A:%.0f C:%.0f Ac:%.0f B:%.0f', $ds['attendance'], $ds['competition'], $ds['achievement'], $ds['belt']),
                (string) $eval['risk_level'],
                (string) $eval['grading_readiness'],
                (string) $eval['competition_readiness'],
                (string) ($eval['improvement_targets'][0] ?? $eval['recommendations'][0] ?? 'Maintain current progress'),
            ];
        }

        $reportData = [
            'title' => $studentId > 0 && $detailedProfiles
                ? 'Individual Student Performance Analytics Report — ' . (string) $detailedProfiles[0]['row']['full_name']
                : 'Detailed Taekwondo Random Forest Performance Report',
            'period' => '4 Specialist Decision Trees -> 101-Tree Random Forest · Composite Score, Readiness & Coaching Plan',
            'headers' => [
                'Student Name',
                'Code',
                'Score',
                'RF Tier & Band',
                'Tree Votes (H/M/L)',
                '4-Domain Scores',
                'Risk',
                'Grading Ready',
                'Comp. Ready',
                'Priority Target / Next Action',
            ],
            'rows' => $tableRows,
            'detailed_profiles' => $detailedProfiles,
            'cohort_benchmarks' => $cohortBench,
        ];

        // If a single student is selected, attach clean multi-section lines for PDF export
        if ($studentId > 0 && count($detailedProfiles) === 1) {
            $stuRow = $detailedProfiles[0]['row'];
            $ev = $detailedProfiles[0]['eval'];
            $vp = $ev['vote_percentages'];
            $sections = [
                'STUDENT PROFILE & OVERALL PERFORMANCE SUMMARY',
                'Student: ' . $stuRow['full_name'] . ' (' . $stuRow['student_code'] . ') | Generated: ' . $stuRow['generated_at'],
                sprintf(
                    'Predicted Tier: %s | Composite Score: %.1f / 100 (%s) | Certainty: %s (%.1f%%)',
                    $ev['predicted_level'],
                    $ev['performance_score'],
                    $ev['performance_band'],
                    $ev['certainty_label'],
                    $ev['vote_share']
                ),
                sprintf(
                    '101-Tree Vote Distribution: High %.1f%% | Medium %.1f%% | Low %.1f%%',
                    $vp['High'],
                    $vp['Medium'],
                    $vp['Low']
                ),
                'Risk Status: ' . $ev['risk_level'] . ' — ' . $ev['risk_reason'],
                'Belt Grading Readiness: ' . $ev['grading_readiness'] . ' — ' . $ev['grading_reason'],
                'Competition Readiness: ' . $ev['competition_readiness'] . ' — ' . $ev['competition_reason'],
                '',
                'EXPLAINABLE AI DECISION REASONING',
                $ev['decision_explanation'],
                '',
                '4-DOMAIN PERFORMANCE DIAGNOSTIC BREAKDOWN',
            ];
            foreach ($ev['domains'] as $dInfo) {
                $sections[] = sprintf(
                    '- %s: %.1f/100 [%s | DT: %s] — %s (%s)%s',
                    $dInfo['label'],
                    $dInfo['score'],
                    $dInfo['status'],
                    $dInfo['dt_level'],
                    $dInfo['primary_metric'],
                    $dInfo['secondary_detail'],
                    $dInfo['cohort_delta'] ? ' | ' . $dInfo['cohort_delta'] : ''
                );
            }
            $sections[] = '';
            $sections[] = 'KEY STRENGTHS';
            foreach ($ev['strengths'] as $st) {
                $sections[] = '  + ' . $st;
            }
            $sections[] = '';
            $sections[] = 'AREAS FOR IMPROVEMENT / LIMITING FACTORS';
            foreach ($ev['weaknesses'] as $wk) {
                $sections[] = '  - ' . $wk;
            }
            $sections[] = '';
            $sections[] = 'MEASURABLE TARGETS (' . strtoupper($ev['next_level_goal']) . ')';
            foreach ($ev['improvement_targets'] as $idx => $tgt) {
                $sections[] = '  ' . ($idx + 1) . '. ' . $tgt;
            }
            $sections[] = '';
            $sections[] = 'RECOMMENDED COACHING ACTION PLAN';
            foreach ($ev['recommendations'] as $idx => $rec) {
                $sections[] = '  ' . ($idx + 1) . '. ' . $rec;
            }
            $reportData['pdf_sections'] = $sections;
        }

        return $reportData;
    }

    $query =
        "SELECT s.full_name, s.student_code, combined.activity, combined.attendance_status, combined.attended_on
         FROM (
             SELECT a.student_id, a.activity, 'Present' AS attendance_status, a.attended_on
             FROM attendance a
             UNION ALL
             SELECT h.student_id, 'Training' AS activity, h.status AS attendance_status,
                    h.session_date AS attended_on
             FROM attendance_history h
             WHERE h.status IN ('Present', 'Absent')
               AND NOT EXISTS (
                   SELECT 1 FROM attendance a
                   WHERE a.student_id = h.student_id
                     AND a.activity = 'Training'
                     AND a.attended_on = h.session_date
               )
         ) combined
         JOIN students s ON s.id = combined.student_id
         WHERE combined.attended_on BETWEEN ? AND ?
         " . ($studentId > 0 ? 'AND s.id = ? ' : '') . 'ORDER BY combined.attended_on DESC, s.full_name ASC';
    $stmt = $pdo->prepare($query);
    $params = [$fromDate, $toDate];
    if ($studentId > 0) {
        $params[] = $studentId;
    }
    $stmt->execute($params);
    return [
        'title' => 'Attendance Summary Report',
        'period' => $fromDate . ' to ' . $toDate,
        'headers' => ['Student Name', 'Student Code', 'Activity', 'Status', 'Attended On'],
        'rows' => array_map(static fn(array $r): array => [
            $r['full_name'],
            $r['student_code'],
            $r['activity'],
            $r['attendance_status'],
            $r['attended_on'],
        ], $stmt->fetchAll()),
    ];
}

function pdf_text_escape(string $value): string
{
    $value = iconv('UTF-8', 'Windows-1252//IGNORE', $value);
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $value === false ? '' : $value);
}

function report_pdf(array $report): string
{
    $title = (string) $report['title'];
    $period = 'Period: ' . (string) $report['period'];
    $lines = [];
    $lines[] = $title;
    $lines[] = $period;
    $lines[] = str_repeat('-', 104);
    if (!empty($report['pdf_sections']) && is_array($report['pdf_sections'])) {
        foreach ($report['pdf_sections'] as $sectionLine) {
            $text = (string) $sectionLine;
            if ($text === '') {
                $lines[] = '';
                continue;
            }
            foreach (explode("\n", wordwrap($text, 98, "\n", true)) as $wrapped) {
                $lines[] = $wrapped;
            }
        }
    } else {
        $lines[] = implode(' | ', array_map(
            static fn($header): string => (string) $header,
            $report['headers']
        ));
        $lines[] = str_repeat('-', 104);
        foreach ($report['rows'] as $rowIndex => $row) {
            $joined = ($rowIndex + 1) . '. ' . implode(' | ', array_map(
                static fn($value): string => (string) $value,
                $row
            ));
            foreach (explode("\n", wordwrap($joined, 102, "\n", true)) as $wrapped) {
                $lines[] = $wrapped;
            }
        }
    }

    $objects = [];
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $pages = [];
    $linesPerPage = 48;
    $pageChunks = array_chunk($lines, $linesPerPage);
    if (!$pageChunks) {
        $pageChunks = [[]];
    }

    $nextObjectId = 4;
    foreach ($pageChunks as $pageIndex => $chunk) {
        $pageObjectId = $nextObjectId++;
        $contentObjectId = $nextObjectId++;
        $pages[] = $pageObjectId . ' 0 R';

        $commands = "BT\n/F1 9 Tf\n50 790 Td\n12 TL\n";
        foreach ($chunk as $lineIndex => $line) {
            if ($lineIndex > 0) {
                $commands .= "T*\n";
            }
            $commands .= '(' . pdf_text_escape((string) $line) . ") Tj\n";
        }
        $commands .= "ET";
        $stream = "stream\n" . $commands . "\nendstream";
        $objects[$pageObjectId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents {$contentObjectId} 0 R >>";
        $objects[$contentObjectId] = "<< /Length " . strlen($commands) . " >>\n" . $stream;
    }

    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pages) . '] /Count ' . count($pages) . ' >>';
    $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
    ksort($objects);

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    $maxObjectId = max(array_keys($objects));
    for ($objectId = 1; $objectId <= $maxObjectId; $objectId++) {
        $offsets[$objectId] = strlen($pdf);
        if (!isset($objects[$objectId])) {
            continue;
        }
        $pdf .= $objectId . " 0 obj\n" . $objects[$objectId] . "\nendobj\n";
    }
    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . ($maxObjectId + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($objectId = 1; $objectId <= $maxObjectId; $objectId++) {
        if (!isset($objects[$objectId])) {
            $pdf .= "0000000000 00000 f \n";
        } else {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$objectId]);
        }
    }
    $pdf .= "trailer\n<< /Size " . ($maxObjectId + 1) . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n" . $xrefOffset . "\n%%EOF";
    return $pdf;
}

$type = (string) ($_GET['type'] ?? 'attendance');
$modules = [
    'attendance' => ['title' => 'Attendance', 'heading' => 'Record attendance', 'description' => 'View live and imported training attendance, register sessions, and record check-ins.', 'table' => 'attendance'],
    'competitions' => ['title' => 'Competitions', 'heading' => 'Competition management', 'description' => 'Add events and competition details.', 'table' => 'competitions'],
    'achievements' => ['title' => 'Achievements', 'heading' => 'Achievement management', 'description' => 'Keep a record of student achievements and awards.', 'table' => 'achievements'],
    'grading' => ['title' => 'Belt Grading', 'heading' => 'Belt grading management', 'description' => 'Record student belt progress and grading results.', 'table' => 'belt_gradings'],
    'prediction' => ['title' => 'Performance Prediction', 'heading' => 'Predict attendance and performance', 'description' => 'Forecast session attendance from historical records and performance from coach-verified outcomes.', 'table' => 'model_predictions'],
    'reports' => ['title' => 'Reports', 'heading' => 'Report generation & export', 'description' => 'Generate academy reports, preview live metrics, and download PDF reports.', 'table' => 'reports'],
];
$type = isset($modules[$type]) ? $type : 'attendance';
$module = $modules[$type];
$pageKey = MODULE_PAGE_KEYS[$type];
$isStaff = in_array((string) $_SESSION['user']['role'], ['admin', 'coach'], true);
if (!$isStaff && !in_array($type, ['competitions', 'achievements', 'grading'], true)) {
    http_response_code(403);
    exit('This section is available to staff only.');
}

$message = '';
$error = '';
$rows = [];
$students = [];
$reportStudents = [];
$reportStudentId = 0;
$reportStudentLabel = '';
$assessmentCounts = array_fill_keys(PREDICTION_LEVELS, 0);
$assessmentTotal = 0;
$assessmentRecords = [];
$modelReady = false;
$performanceMetrics = null;
$simulationResult = null;
$simulationInputs = [
    'attended_sessions' => '29',
    'eligible_sessions' => '36',
    'attendance_rate' => '80.56',
    'recent_30d_attendance_rate' => '83.33',
    'max_consecutive_absences' => '2',
    'competition_count' => '2',
    'competition_wins' => '1',
    'competition_losses' => '1',
    'competition_outcome' => '3',
    'competition_result_score' => '2',
    'achievement_count' => '2',
    'achievement_type_code' => '3',
    'gold_count' => '0',
    'silver_count' => '1',
    'bronze_count' => '0',
    'general_achievement_count' => '1',
    'current_belt' => 'Green Belt (6th Gup)',
    'previous_belt' => 'Green Tip (7th Gup)',
    'belt_change' => '1',
    'belt_progression' => '1',
    'grading_attempts' => '1',
    'period_length' => '90',
    'training_type' => 'Regular',
];
$selectedPeriodDays = DEFAULT_PERIOD_DAYS;
$reportModelSummary = null;
$cohortBenchmarks = null;
$competitionResultsByComp = [];
$activePredictionTab = '';
$predictionSummaryCounts = array_fill_keys(PREDICTION_LEVELS, 0);
$showAllPredictionHistory = $isStaff && $type === 'prediction' && (($_GET['history'] ?? '') === 'all');
$trainingSessionCount = 0;
$attendanceEndDate = (new DateTimeImmutable('today'))->format('Y-m-d');
$attendanceHistoryCount = 0;
$attendanceForecastRows = [];
$attendanceForecastDate = next_training_date($attendanceEndDate);
$latestAttendanceForecastDate = null;
$attendanceForecastAccuracy = null;
$attendanceForecastBaseline = null;
$attendanceForecastTrainingCount = 0;
$attendanceForecastValidationCount = 0;

$filterDate = trim((string) ($_GET['filter_date'] ?? ''));
$filterActivity = trim((string) ($_GET['filter_activity'] ?? ''));
$filterStudentId = filter_var($_GET['filter_student_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;

$reportType = in_array((string) ($_GET['report_type'] ?? ''), [
    'attendance_summary',
    'student_roster',
    'competitions_achievements',
    'performance_predictions',
], true) ? (string) $_GET['report_type'] : 'attendance_summary';
$reportFrom = trim((string) ($_GET['from_date'] ?? date('Y-m-01')));
$reportTo = trim((string) ($_GET['to_date'] ?? $attendanceEndDate));
if (module_valid_date($reportFrom) && module_valid_date($reportTo) && $reportFrom > $reportTo) {
    [$reportFrom, $reportTo] = [$reportTo, $reportFrom];
}
$reportUsesDateRange = in_array($reportType, ['attendance_summary', 'competitions_achievements'], true);
$reportTypeHelp = [
    'attendance_summary' => 'Combines live check-ins with imported Present and Absent training history within the selected dates.',
    'student_roster' => 'Shows current active and inactive students with lifetime totals; dates do not apply.',
    'competitions_achievements' => 'Lists dated achievement and medal records within the selected dates.',
    'performance_predictions' => 'Combines the 4 specialist Decision Trees (Attendance, Competition, Achievement, Belt Progression) into the 101-tree Random Forest final performance level.',
][$reportType];
$reportPreview = null;

try {
    $pdo = db();
    ensure_student_account_links($pdo);
    if ($isStaff && $type === 'reports') {
        $rawReportStudentId = trim((string) ($_GET['student_id'] ?? ''));
        if ($rawReportStudentId !== '') {
            $parsedReportStudentId = filter_var($rawReportStudentId, FILTER_VALIDATE_INT);
            if ($parsedReportStudentId === false || $parsedReportStudentId < 1) {
                throw new InvalidArgumentException('Choose a valid student for the report.');
            }
            $reportStudentId = (int) $parsedReportStudentId;
        }
        $reportStudents = $pdo->query(
            "SELECT id, full_name, student_code
             FROM students
             WHERE account_status IN ('active', 'inactive')
             ORDER BY full_name"
        )->fetchAll();
        foreach ($reportStudents as $reportStudent) {
            if ((int) $reportStudent['id'] === $reportStudentId) {
                $reportStudentLabel = (string) $reportStudent['full_name']
                    . ' (' . (string) $reportStudent['student_code'] . ')';
                break;
            }
        }
        if ($reportStudentId > 0 && $reportStudentLabel === '') {
            throw new InvalidArgumentException('The selected student is not available for reports.');
        }
    }
    if ($type === 'attendance') {
        ensure_attendance_unique_key($pdo);
        ensure_prediction_feature_columns($pdo);
        $trainingSessionCount = ensure_recurring_training_sessions($pdo);
    }
    if ($type === 'grading') {
        ensure_prediction_feature_columns($pdo);
    }
    if ($type === 'competitions') {
        ensure_competition_date_columns($pdo);
    }
    if ($isStaff && (
        $type === 'prediction'
        || ($type === 'reports' && $reportType === 'performance_predictions')
    )) {
        ensure_prediction_feature_columns($pdo);
    }
    if ($isStaff && $type === 'prediction') {
        ensure_attendance_prediction_table($pdo);
    }
    if ($isStaff && $type === 'reports' && (($_GET['export'] ?? '') === 'pdf')) {
        $pdfReport = build_report_data($pdo, $reportType, $reportFrom, $reportTo, $reportStudentId);
        if ($reportStudentLabel !== '') {
            $pdfReport['period'] .= ' · Student: ' . $reportStudentLabel;
        }
        $pdf = report_pdf($pdfReport);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $reportType . '_' . date('Ymd') . '.pdf"');
        header('Cache-Control: no-store, private');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }

    $students = $pdo->query(
        "SELECT id, full_name, student_code, belt_level FROM students
         WHERE account_status = 'active' ORDER BY full_name"
    )->fetchAll();

    if ($type === 'prediction') {
        $trainingSessionCount = (int) $pdo->query('SELECT COUNT(*) FROM training_sessions')->fetchColumn();
        $attendanceHistoryCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM (' . combined_training_attendance_sql() . ') combined'
        )->fetchColumn();
        $assessmentRows = $pdo->query(
            'SELECT period_length, training_type, attended_sessions, eligible_sessions, attendance_rate,
                    recent_30d_attendance_rate, max_consecutive_absences,
                    competition_count, competition_wins, competition_losses, competition_win_rate,
                    competition_outcome, competition_result_score,
                    achievement_count, achievement_type_code, gold_count, silver_count, bronze_count, general_achievement_count,
                    current_belt, previous_belt, current_belt_rank, previous_belt_rank, belt_change, belt_progression,
                    grading_attempts, grading_pass_rate,
                    actual_level AS label
             FROM performance_assessments ORDER BY id'
        )->fetchAll();
        $assessmentTotal = count($assessmentRows);
        foreach ($assessmentRows as $assessment) {
            $assessmentCounts[$assessment['label']]++;
        }
        $modelReady = ($trainingSessionCount > 0 || $assessmentTotal > 0) && $assessmentTotal >= MIN_TRAINING_SAMPLES;
        foreach ($assessmentCounts as $count) {
            $modelReady = $modelReady && $count >= MIN_SAMPLES_PER_LEVEL;
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_roles(['admin', 'coach']);
        if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
            throw new InvalidArgumentException('Your form expired. Reload the page and try again.');
        }
        $action = (string) ($_POST['action'] ?? '');
        $requiresStudent = in_array($type, ['attendance', 'achievements', 'grading', 'prediction'], true)
            && !in_array($action, ['create_session', 'delete_attendance', 'delete_achievement', 'delete_grading', 'delete_assessment', 'generate_attendance_forecast', 'simulate_prediction'], true);
        if ($requiresStudent && !$students) {
            throw new InvalidArgumentException('Add a student before creating this record.');
        }

        if ($type === 'attendance') {
            if ($action === 'delete_attendance') {
                $recordId = filter_var($_POST['record_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$recordId) {
                    throw new InvalidArgumentException('Select a valid attendance record to delete.');
                }
                $del = $pdo->prepare('DELETE FROM attendance WHERE id = ?');
                $del->execute([$recordId]);
                $message = $del->rowCount() > 0 ? 'Attendance record deleted.' : 'The selected attendance record no longer exists.';
            } else {
                $date = trim((string) ($_POST['record_date'] ?? ''));
                if (!module_valid_date($date)) {
                    throw new InvalidArgumentException('Enter a valid date.');
                }
                if ($date < ATTENDANCE_START_DATE || $date > $attendanceEndDate) {
                    throw new InvalidArgumentException('Attendance dates must be between 1 January 2021 and today.');
                }
                if ($action === 'create_session') {
                    $sessionType = trim((string) ($_POST['training_type'] ?? 'Regular'));
                    if (!in_array($sessionType, TRAINING_TYPES, true)) {
                        $sessionType = 'Regular';
                    }
                    $stmt = $pdo->prepare(
                        'INSERT INTO training_sessions (session_date, training_type) VALUES (?, ?)
                         ON DUPLICATE KEY UPDATE training_type = VALUES(training_type)'
                    );
                    $stmt->execute([$date, $sessionType]);
                    if ($stmt->rowCount() === 1) {
                        $trainingSessionCount++;
                        $message = $sessionType . ' training session registered for ' . $date . '.';
                    } else {
                        $message = 'Training session for ' . $date . ' updated to ' . $sessionType . '.';
                    }
                } else {
                    $studentId = active_module_student_id($pdo, $_POST['student_id'] ?? null);
                    $activity = (string) ($_POST['activity'] ?? '');
                    if (!in_array($activity, ['Training', 'Competition', 'Belt Grading'], true)) {
                        throw new InvalidArgumentException('Select a student and a valid activity.');
                    }
                    if ($activity === 'Training') {
                        $sessionStmt = $pdo->prepare('SELECT COUNT(*) FROM training_sessions WHERE session_date = ?');
                        $sessionStmt->execute([$date]);
                        if ((int) $sessionStmt->fetchColumn() === 0) {
                            throw new InvalidArgumentException('Register the training session before recording attendance.');
                        }
                    }
                    $duplicateStmt = $pdo->prepare(
                        'SELECT COUNT(*) FROM attendance WHERE student_id = ? AND activity = ? AND attended_on = ?'
                    );
                    $duplicateStmt->execute([$studentId, $activity, $date]);
                    if ((int) $duplicateStmt->fetchColumn() > 0) {
                        throw new InvalidArgumentException('Attendance for this student, activity, and date is already recorded.');
                    }
                    $stmt = $pdo->prepare('INSERT INTO attendance (student_id, activity, attended_on) VALUES (?, ?, ?)');
                    $stmt->execute([$studentId, $activity, $date]);
                    $message = 'Attendance recorded successfully.';
                }
            }
        } elseif ($type === 'competitions') {
            if ($action === 'delete_competition') {
                $eventId = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$eventId) {
                    throw new InvalidArgumentException('Select a valid event to delete.');
                }
                $del = $pdo->prepare('DELETE FROM competitions WHERE id = ?');
                $del->execute([$eventId]);
                $message = $del->rowCount() > 0 ? 'Competition event deleted.' : 'The selected event no longer exists.';
            } else {
                $eventName = trim((string) ($_POST['name'] ?? ''));
                $eventDate = trim((string) ($_POST['record_date'] ?? ''));
                $endDate = trim((string) ($_POST['end_date'] ?? ''));
                $eventLocation = trim((string) ($_POST['location'] ?? ''));
                if ($eventName === '' || module_text_length($eventName) > 150) {
                    throw new InvalidArgumentException('Enter a competition name.');
                }
                if (module_text_length($eventLocation) > 150) {
                    throw new InvalidArgumentException('Competition locations must be 150 characters or fewer.');
                }
                if ($eventDate !== '' && !module_valid_date($eventDate)) {
                    throw new InvalidArgumentException('Enter a valid start date.');
                }
                if ($endDate !== '' && !module_valid_date($endDate)) {
                    throw new InvalidArgumentException('Enter a valid end date.');
                }
                if ($endDate !== '' && $eventDate === '') {
                    throw new InvalidArgumentException('Select a start date before choosing an end date.');
                }
                if ($eventDate !== '' && $endDate !== '' && $endDate < $eventDate) {
                    throw new InvalidArgumentException('Competition end date cannot be earlier than the start date.');
                }
                $storedEndDate = ($eventDate !== '' && $endDate !== '' && $endDate > $eventDate) ? $endDate : null;
                if ($action === 'update_competition') {
                    $eventId = filter_var($_POST['event_id'] ?? null, FILTER_VALIDATE_INT);
                    if (!$eventId) {
                        throw new InvalidArgumentException('Select a valid event to update.');
                    }
                    $stmt = $pdo->prepare('UPDATE competitions SET name = ?, event_date = ?, end_date = ?, location = ? WHERE id = ?');
                    $stmt->execute([$eventName, $eventDate ?: null, $storedEndDate, $eventLocation ?: null, $eventId]);
                    if ($stmt->rowCount() === 0) {
                        $exists = $pdo->prepare('SELECT COUNT(*) FROM competitions WHERE id = ?');
                        $exists->execute([$eventId]);
                        if ((int) $exists->fetchColumn() === 0) {
                            throw new InvalidArgumentException('The selected event no longer exists.');
                        }
                    }
                    $message = 'Competition event updated successfully.';
                } else {
                    $dupComp = $pdo->prepare(
                        'SELECT COUNT(*) FROM competitions WHERE LOWER(name) = LOWER(?) AND (event_date <=> ?)'
                    );
                    $dupComp->execute([$eventName, $eventDate ?: null]);
                    if ((int) $dupComp->fetchColumn() > 0) {
                        throw new InvalidArgumentException('A competition event with this name and start date already exists.');
                    }
                    $stmt = $pdo->prepare('INSERT INTO competitions (name, event_date, end_date, location) VALUES (?, ?, ?, ?)');
                    $stmt->execute([$eventName, $eventDate ?: null, $storedEndDate, $eventLocation ?: null]);
                    $message = 'Competition event added successfully.';
                }
            }
        } elseif ($type === 'achievements') {
            if ($action === 'delete_achievement') {
                $recordId = filter_var($_POST['record_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$recordId) {
                    throw new InvalidArgumentException('Select a valid achievement to delete.');
                }
                $del = $pdo->prepare('DELETE FROM achievements WHERE id = ?');
                $del->execute([$recordId]);
                $message = $del->rowCount() > 0 ? 'Achievement deleted.' : 'The selected achievement no longer exists.';
            } else {
                $achievementType = (string) ($_POST['achievement_type'] ?? 'General');
                $achievementName = trim((string) ($_POST['name'] ?? ''));
                $achievementDate = trim((string) ($_POST['record_date'] ?? ''));
                if (!array_key_exists($achievementType, ACHIEVEMENT_FORM_TYPES)) {
                    throw new InvalidArgumentException('Select a valid achievement or competition result type.');
                }
                if ($achievementName === '' || module_text_length($achievementName) > 150) {
                    throw new InvalidArgumentException('Enter an achievement name using no more than 150 characters.');
                }
                if ($achievementDate !== '' && !module_valid_date($achievementDate)) {
                    throw new InvalidArgumentException('Enter a valid achievement date.');
                }
                if ($action === 'update_achievement') {
                    $recordId = filter_var($_POST['record_id'] ?? null, FILTER_VALIDATE_INT);
                    if (!$recordId) {
                        throw new InvalidArgumentException('Select a valid achievement to update.');
                    }
                    $stmt = $pdo->prepare('UPDATE achievements SET title = ?, achievement_type = ?, achieved_on = ? WHERE id = ?');
                    $stmt->execute([$achievementName, $achievementType, $achievementDate ?: null, $recordId]);
                    $message = 'Achievement updated successfully.';
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO achievements (student_id, title, achievement_type, achieved_on) VALUES (?, ?, ?, ?)'
                    );
                    $stmt->execute([
                        active_module_student_id($pdo, $_POST['student_id'] ?? null),
                        $achievementName,
                        $achievementType,
                        $achievementDate ?: null,
                    ]);
                    $message = 'Achievement saved successfully.';
                }
            }
        } elseif ($type === 'grading') {
            if ($action === 'delete_grading') {
                $recordId = filter_var($_POST['record_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$recordId) {
                    throw new InvalidArgumentException('Select a valid belt grading record to delete.');
                }
                $del = $pdo->prepare('DELETE FROM belt_gradings WHERE id = ?');
                $del->execute([$recordId]);
                $message = $del->rowCount() > 0 ? 'Belt grading record deleted.' : 'The selected record no longer exists.';
            } else {
                $beltLevel = trim((string) ($_POST['belt_level'] ?? ''));
                $gradingResult = trim((string) ($_POST['result'] ?? ''));
                $gradingDate = trim((string) ($_POST['record_date'] ?? ''));
                if (!in_array($beltLevel, BELT_LEVELS, true)) {
                    throw new InvalidArgumentException('Select a valid belt level.');
                }
                if (!in_array($gradingResult, BELT_GRADING_RESULTS, true)) {
                    throw new InvalidArgumentException('Select Passed, Failed, or Absent as the grading result.');
                }
                if ($gradingDate !== '' && !module_valid_date($gradingDate)) {
                    throw new InvalidArgumentException('Enter a valid grading date.');
                }
                $previousBelt = trim((string) ($_POST['previous_belt'] ?? ''));
                if ($previousBelt !== '' && !in_array($previousBelt, BELT_LEVELS, true)) {
                    throw new InvalidArgumentException('Select a valid previous belt level.');
                }
                if ($action === 'update_grading') {
                    $recordId = filter_var($_POST['record_id'] ?? null, FILTER_VALIDATE_INT);
                    if (!$recordId) {
                        throw new InvalidArgumentException('Select a valid belt grading record to update.');
                    }
                    $stmt = $pdo->prepare('UPDATE belt_gradings SET previous_belt = ?, belt_level = ?, grading_date = ?, result = ? WHERE id = ?');
                    $stmt->execute([$previousBelt ?: null, $beltLevel, $gradingDate ?: null, $gradingResult, $recordId]);
                    $message = 'Belt grading record updated.';
                } else {
                    $studentId = active_module_student_id($pdo, $_POST['student_id'] ?? null);
                    if ($previousBelt === '') {
                        $currBeltStmt = $pdo->prepare('SELECT belt_level FROM students WHERE id = ? LIMIT 1');
                        $currBeltStmt->execute([$studentId]);
                        $existingBelt = $currBeltStmt->fetchColumn();
                        if (is_string($existingBelt) && $existingBelt !== '') {
                            $previousBelt = $existingBelt;
                        }
                    }
                    $syncBelt = !empty($_POST['sync_student_belt']) && $gradingResult === 'Passed';
                    $pdo->beginTransaction();
                    try {
                        $stmt = $pdo->prepare('INSERT INTO belt_gradings (student_id, previous_belt, belt_level, grading_date, result) VALUES (?, ?, ?, ?, ?)');
                        $stmt->execute([$studentId, $previousBelt ?: null, $beltLevel, $gradingDate ?: null, $gradingResult]);
                        if ($syncBelt) {
                            $updBelt = $pdo->prepare('UPDATE students SET belt_level = ? WHERE id = ?');
                            $updBelt->execute([$beltLevel, $studentId]);
                        }
                        $pdo->commit();
                    } catch (Throwable $exception) {
                        $pdo->rollBack();
                        throw $exception;
                    }
                    $message = $syncBelt
                        ? 'Belt grading saved and student belt level updated to ' . $beltLevel . '.'
                        : 'Belt grading saved successfully.';
                }
            }
        } elseif ($type === 'prediction') {
            $predictionAction = $action;
            if ($predictionAction === 'generate_attendance_forecast') {
                $forecastDate = trim((string) ($_POST['forecast_date'] ?? ''));
                $today = (new DateTimeImmutable('today'))->format('Y-m-d');
                if (!module_valid_date($forecastDate) || $forecastDate <= $today) {
                    throw new InvalidArgumentException('Choose a valid future date for the attendance forecast.');
                }
                $forecastWeekday = (int) (new DateTimeImmutable($forecastDate))->format('w');
                if (!in_array($forecastWeekday, [0, 4, 6], true)) {
                    throw new InvalidArgumentException('Attendance forecasts are available for Thursday, Saturday, or Sunday sessions.');
                }
                $latestHistoryDate = $pdo->query(
                    'SELECT MAX(session_date) FROM (' . combined_training_attendance_sql() . ') combined'
                )->fetchColumn();
                if (!is_string($latestHistoryDate) || $forecastDate <= $latestHistoryDate) {
                    throw new InvalidArgumentException('The forecast date must be later than all available training attendance.');
                }
                $sessionDates = $pdo->query(
                    'SELECT DISTINCT session_date FROM (' . combined_training_attendance_sql() . ') combined
                     ORDER BY session_date'
                )->fetchAll(PDO::FETCH_COLUMN);
                if (count($sessionDates) < 20) {
                    throw new InvalidArgumentException('Record or import sufficient training attendance before training the model.');
                }
                $cutoffDate = $sessionDates[(int) floor(count($sessionDates) * 0.8)];
                mt_srand(crc32($forecastDate));
                $attendanceData = attendance_model_dataset($pdo, (string) $cutoffDate, $forecastWeekday);
                $trainingLabels = $attendanceData['training_labels'];
                if (
                    $attendanceData['training_total'] < 100
                    || $trainingLabels['Absent'] < 20
                    || $trainingLabels['Present'] < 20
                    || count($attendanceData['validation_rows']) === 0
                ) {
                    throw new InvalidArgumentException('The historical data does not yet contain enough examples of both attendance outcomes for a time-based validation.');
                }

                $validationTrees = train_attendance_forest($attendanceData['training_rows']);
                $validationCorrect = 0;
                foreach ($attendanceData['validation_rows'] as $example) {
                    if (predict_attendance($validationTrees, $example['features'])[0] === $example['label']) {
                        $validationCorrect++;
                    }
                }
                $validationSampleCount = count($attendanceData['validation_rows']);
                $validationAccuracy = round(($validationCorrect / $validationSampleCount) * 100, 2);
                arsort($trainingLabels);
                $baselineLabel = (string) array_key_first($trainingLabels);
                $baselineCorrect = 0;
                foreach ($attendanceData['validation_rows'] as $example) {
                    if ($example['label'] === $baselineLabel) {
                        $baselineCorrect++;
                    }
                }
                $baselineAccuracy = round(($baselineCorrect / $validationSampleCount) * 100, 2);

                $trees = train_attendance_forest($attendanceData['all_rows']);
                $activeStudentIds = array_fill_keys(
                    array_map(static fn(array $student): int => (int) $student['id'], $students),
                    true
                );
                $forecastRows = [];
                foreach ($attendanceData['student_features'] as $studentId => $features) {
                    if (!isset($activeStudentIds[$studentId])) {
                        continue;
                    }
                    [$status, $voteShare] = predict_attendance($trees, $features);
                    $forecastRows[] = [
                        (int) $studentId,
                        $forecastDate,
                        $status,
                        $voteShare,
                        count($attendanceData['all_rows']),
                        $validationSampleCount,
                        $validationAccuracy,
                        $baselineAccuracy,
                    ];
                }
                if (!$forecastRows) {
                    throw new InvalidArgumentException('No active students have enough historical attendance for a forecast.');
                }

                $pdo->beginTransaction();
                try {
                    $delete = $pdo->prepare('DELETE FROM attendance_predictions WHERE forecast_date = ?');
                    $delete->execute([$forecastDate]);
                    $insert = $pdo->prepare(
                        'INSERT INTO attendance_predictions
                         (student_id, forecast_date, predicted_status, vote_share,
                          training_sample_count, validation_sample_count,
                          validation_accuracy, baseline_accuracy)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    foreach ($forecastRows as $forecastRow) {
                        $insert->execute($forecastRow);
                    }
                    $pdo->commit();
                } catch (Throwable $exception) {
                    $pdo->rollBack();
                    throw $exception;
                }
                $attendanceForecastDate = $forecastDate;
                $attendanceForecastAccuracy = $validationAccuracy;
                $attendanceForecastBaseline = $baselineAccuracy;
                $attendanceForecastTrainingCount = count($attendanceData['all_rows']);
                $attendanceForecastValidationCount = $validationSampleCount;
                $activePredictionTab = 'attendance';
                $message = 'Attendance forecasts generated for ' . count($forecastRows)
                    . ' students on ' . $forecastDate . '. Time-based validation accuracy: '
                    . number_format($validationAccuracy, 2) . '% versus a '
                    . number_format($baselineAccuracy, 2) . '% majority-class baseline.';
            } elseif ($predictionAction === 'generate_predictions') {
                $periodDaysInput = filter_var($_POST['period_days'] ?? DEFAULT_PERIOD_DAYS, FILTER_VALIDATE_INT);
                $selectedPeriodDays = ($periodDaysInput !== false && $periodDaysInput >= 0 && $periodDaysInput <= 3650)
                    ? (int) $periodDaysInput
                    : DEFAULT_PERIOD_DAYS;
                $forestRun = train_performance_forest_with_metrics($assessmentRows);
                $performanceMetrics = $forestRun;
                rf_save_model($forestRun);
                $pdo->beginTransaction();
                try {
                    $insert = $pdo->prepare(
                        'INSERT INTO model_predictions (
                             student_id, period_length, training_type,
                             attended_sessions, eligible_sessions, attendance_rate,
                             recent_30d_attendance_rate, max_consecutive_absences,
                             competition_count, competition_wins, competition_losses, competition_win_rate,
                             competition_outcome, competition_result_score,
                             achievement_count, achievement_type_code, gold_count, silver_count, bronze_count, general_achievement_count,
                             current_belt, previous_belt, current_belt_rank, previous_belt_rank, belt_change, belt_progression,
                             grading_attempts, grading_pass_rate,
                             attendance_dt_level, competition_dt_level, achievement_dt_level, belt_dt_level,
                             predicted_level, vote_share,
                             vote_high_pct, vote_medium_pct, vote_low_pct,
                             performance_score, attendance_score, competition_score, achievement_score, belt_score,
                             risk_level, grading_readiness, competition_readiness, analysis_summary,
                             training_sample_count
                         ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
                    foreach ($students as $student) {
                        $features = performance_features($pdo, (int) $student['id'], $today, $selectedPeriodDays);
                        $pred = predict_performance($forestRun, $features);
                        $specs = $pred['specialists'] ?? [];
                        $det = $pred['details'] ?? [];
                        $vp = $pred['vote_percentages'] ?? ['High' => 0, 'Medium' => 0, 'Low' => 0];
                        $ds = $det['domain_scores'] ?? ['attendance' => 0, 'competition' => 0, 'achievement' => 0, 'belt' => 0];
                        $insert->execute([
                            (int) $student['id'],
                            $features['period_length'],
                            $features['training_type'],
                            $features['attended_sessions'],
                            $features['eligible_sessions'],
                            $features['attendance_rate'],
                            $features['recent_30d_attendance_rate'],
                            $features['max_consecutive_absences'],
                            $features['competition_count'],
                            $features['competition_wins'],
                            $features['competition_losses'],
                            $features['competition_win_rate'],
                            $features['competition_outcome'],
                            $features['competition_result_score'],
                            $features['achievement_count'],
                            $features['achievement_type_code'],
                            $features['gold_count'],
                            $features['silver_count'],
                            $features['bronze_count'],
                            $features['general_achievement_count'],
                            $features['current_belt'],
                            $features['previous_belt'],
                            $features['current_belt_rank'],
                            $features['previous_belt_rank'],
                            $features['belt_change'],
                            $features['belt_progression'],
                            $features['grading_attempts'],
                            $features['grading_pass_rate'],
                            $specs['attendance']['predicted_level'] ?? null,
                            $specs['competition']['predicted_level'] ?? null,
                            $specs['achievement']['predicted_level'] ?? null,
                            $specs['belt']['predicted_level'] ?? null,
                            $pred['predicted_level'],
                            $pred['vote_share'],
                            $vp['High'] ?? 0,
                            $vp['Medium'] ?? 0,
                            $vp['Low'] ?? 0,
                            $det['performance_score'] ?? null,
                            $ds['attendance'] ?? null,
                            $ds['competition'] ?? null,
                            $ds['achievement'] ?? null,
                            $ds['belt'] ?? null,
                            $det['risk_level'] ?? null,
                            $det['grading_readiness'] ?? null,
                            $det['competition_readiness'] ?? null,
                            $det['decision_explanation'] ?? null,
                            count($assessmentRows),
                        ]);
                    }
                    $pdo->commit();
                } catch (Throwable $exception) {
                    $pdo->rollBack();
                    throw $exception;
                }
                $activePredictionTab = 'results';
                $message = 'Taekwondo Stacked 4-Decision-Tree + 101-Tree Random Forest trained and predictions generated for ' . count($students) . ' students.'
                    . ($forestRun['oob_accuracy'] !== null ? ' Out-of-bag accuracy: ' . number_format($forestRun['oob_accuracy'], 2) . '%.' : '');
            } elseif ($predictionAction === 'bootstrap_rubric_assessments') {
                if (!$students) {
                    throw new InvalidArgumentException('Add or import active students before bootstrapping starter assessments.');
                }
                ensure_recurring_training_sessions($pdo);
                $periodDaysInput = filter_var($_POST['period_days'] ?? DEFAULT_PERIOD_DAYS, FILTER_VALIDATE_INT);
                $selectedPeriodDays = ($periodDaysInput !== false && $periodDaysInput >= 0 && $periodDaysInput <= 3650)
                    ? (int) $periodDaysInput
                    : DEFAULT_PERIOD_DAYS;
                $today = (new DateTimeImmutable('today'))->format('Y-m-d');
                $insert = $pdo->prepare(
                    'INSERT INTO performance_assessments (
                        student_id, assessed_on, period_length, training_type,
                        attended_sessions, eligible_sessions, attendance_rate,
                        recent_30d_attendance_rate, max_consecutive_absences,
                        competition_count, competition_wins, competition_losses, competition_win_rate,
                        competition_outcome, competition_result_score,
                        achievement_count, achievement_type_code, gold_count, silver_count, bronze_count, general_achievement_count,
                        current_belt, previous_belt, current_belt_rank, previous_belt_rank, belt_change,
                        belt_progression, grading_attempts, grading_pass_rate, actual_level
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        period_length = VALUES(period_length),
                        training_type = VALUES(training_type),
                        attended_sessions = VALUES(attended_sessions),
                        eligible_sessions = VALUES(eligible_sessions),
                        attendance_rate = VALUES(attendance_rate),
                        recent_30d_attendance_rate = VALUES(recent_30d_attendance_rate),
                        max_consecutive_absences = VALUES(max_consecutive_absences),
                        competition_count = VALUES(competition_count),
                        competition_wins = VALUES(competition_wins),
                        competition_losses = VALUES(competition_losses),
                        competition_win_rate = VALUES(competition_win_rate),
                        competition_outcome = VALUES(competition_outcome),
                        competition_result_score = VALUES(competition_result_score),
                        achievement_count = VALUES(achievement_count),
                        achievement_type_code = VALUES(achievement_type_code),
                        gold_count = VALUES(gold_count),
                        silver_count = VALUES(silver_count),
                        bronze_count = VALUES(bronze_count),
                        general_achievement_count = VALUES(general_achievement_count),
                        current_belt = VALUES(current_belt),
                        previous_belt = VALUES(previous_belt),
                        current_belt_rank = VALUES(current_belt_rank),
                        previous_belt_rank = VALUES(previous_belt_rank),
                        belt_change = VALUES(belt_change),
                        belt_progression = VALUES(belt_progression),
                        grading_attempts = VALUES(grading_attempts),
                        grading_pass_rate = VALUES(grading_pass_rate),
                        actual_level = VALUES(actual_level)'
                );
                $syncedCount = 0;
                $pdo->beginTransaction();
                try {
                    foreach ($students as $student) {
                        $features = performance_features($pdo, (int) $student['id'], $today, $selectedPeriodDays);
                        $suggested = rf_suggest_rubric_level($features);
                        $insert->execute([
                            (int) $student['id'],
                            $today,
                            $features['period_length'],
                            $features['training_type'],
                            $features['attended_sessions'],
                            $features['eligible_sessions'],
                            $features['attendance_rate'],
                            $features['recent_30d_attendance_rate'],
                            $features['max_consecutive_absences'],
                            $features['competition_count'],
                            $features['competition_wins'],
                            $features['competition_losses'],
                            $features['competition_win_rate'],
                            $features['competition_outcome'],
                            $features['competition_result_score'],
                            $features['achievement_count'],
                            $features['achievement_type_code'],
                            $features['gold_count'],
                            $features['silver_count'],
                            $features['bronze_count'],
                            $features['general_achievement_count'],
                            $features['current_belt'],
                            $features['previous_belt'],
                            $features['current_belt_rank'],
                            $features['previous_belt_rank'],
                            $features['belt_change'],
                            $features['belt_progression'],
                            $features['grading_attempts'],
                            $features['grading_pass_rate'],
                            $suggested,
                        ]);
                        $syncedCount++;
                    }
                    $pdo->commit();
                } catch (Throwable $exception) {
                    $pdo->rollBack();
                    throw $exception;
                }
                $activePredictionTab = 'assessments';
                $message = 'Synced ' . $syncedCount . ' Taekwondo rubric assessments across active students (' . ($selectedPeriodDays > 0 ? 'Last ' . $selectedPeriodDays . ' days' : 'Full history') . '). Review or adjust any label below, then train the Random Forest.';
            } elseif ($predictionAction === 'simulate_prediction') {
                $simEligible = max(1, (int) ($_POST['sim_eligible_sessions'] ?? 36));
                $simAttended = max(0, min($simEligible, (int) ($_POST['sim_attended_sessions'] ?? 0)));
                $simAttendanceRate = rf_calculate_attendance_rate((float) $simAttended, (float) $simEligible);
                $simRecent30d = round(max(0.0, min(100.0, (float) ($_POST['sim_recent_30d_attendance_rate'] ?? $simAttendanceRate))), 2);
                $simMaxAbs = max(0, (int) ($_POST['sim_max_consecutive_absences'] ?? 0));
                $simCompWins = max(0, (int) ($_POST['sim_competition_wins'] ?? 0));
                $simCompLosses = max(0, (int) ($_POST['sim_competition_losses'] ?? 0));
                $simCompCount = $simCompWins + $simCompLosses;
                $simCompWinRate = $simCompCount > 0 ? round(($simCompWins / $simCompCount) * 100.0, 2) : 0.0;
                $simCompOutcome = max(0, min(4, (int) ($_POST['sim_competition_outcome'] ?? 0)));
                if ($simCompCount === 0) {
                    $simCompOutcome = 0;
                } elseif ($simCompWins === 0) {
                    $simCompOutcome = 1;
                } elseif ($simCompOutcome < 2) {
                    $simCompOutcome = 2;
                }
                $simAchCount = max($simCompWins, (int) ($_POST['sim_achievement_count'] ?? 0));
                $simAchType = max(0, min(4, (int) ($_POST['sim_achievement_type_code'] ?? 0)));
                if ($simAchCount === 0) {
                    $simAchType = 0;
                } elseif ($simAchType === 0) {
                    $simAchType = $simCompWins > 0 ? max(2, $simCompOutcome) : 1;
                }
                $simGold = $simCompWins > 0 && $simCompOutcome === 4 ? 1 : 0;
                $simSilver = $simCompWins > 0 && $simCompOutcome === 3 ? 1 : 0;
                $simBronze = max(0, $simCompWins - $simGold - $simSilver);
                $simGeneralAch = max(0, $simAchCount - $simCompWins);
                $simMedalScore = ($simGold * 3) + ($simSilver * 2) + ($simBronze * 1);

                $simCurrBelt = trim((string) ($_POST['sim_current_belt'] ?? ''));
                $simPrevBelt = trim((string) ($_POST['sim_previous_belt'] ?? ''));
                $simCurrRank = belt_level_to_rank($simCurrBelt);
                $simPrevRank = belt_level_to_rank($simPrevBelt);
                $simBeltChange = max(0, $simCurrRank - $simPrevRank);
                $simGradingAttempts = max($simBeltChange, (int) ($_POST['sim_grading_attempts'] ?? $simBeltChange));
                $simGradingPassRate = $simGradingAttempts > 0 ? round(($simBeltChange / $simGradingAttempts) * 100.0, 2) : 0.0;
                $simPeriodLen = max(1, (int) ($_POST['sim_period_length'] ?? DEFAULT_PERIOD_DAYS));
                $simTrainingType = trim((string) ($_POST['sim_training_type'] ?? 'Regular'));
                if (!in_array($simTrainingType, TRAINING_TYPES, true)) {
                    $simTrainingType = 'Regular';
                }

                $simulationInputs = [
                    'attended_sessions' => (string) $simAttended,
                    'eligible_sessions' => (string) $simEligible,
                    'attendance_rate' => number_format($simAttendanceRate, 2, '.', ''),
                    'recent_30d_attendance_rate' => number_format($simRecent30d, 2, '.', ''),
                    'max_consecutive_absences' => (string) $simMaxAbs,
                    'competition_count' => (string) $simCompCount,
                    'competition_wins' => (string) $simCompWins,
                    'competition_losses' => (string) $simCompLosses,
                    'competition_outcome' => (string) $simCompOutcome,
                    'competition_result_score' => (string) $simMedalScore,
                    'achievement_count' => (string) $simAchCount,
                    'achievement_type_code' => (string) $simAchType,
                    'gold_count' => (string) $simGold,
                    'silver_count' => (string) $simSilver,
                    'bronze_count' => (string) $simBronze,
                    'general_achievement_count' => (string) $simGeneralAch,
                    'current_belt' => $simCurrBelt,
                    'previous_belt' => $simPrevBelt,
                    'belt_change' => (string) $simBeltChange,
                    'belt_progression' => (string) $simBeltChange,
                    'grading_attempts' => (string) $simGradingAttempts,
                    'period_length' => (string) $simPeriodLen,
                    'training_type' => $simTrainingType,
                ];
                $simFeatures = [
                    'attended_sessions' => $simAttended,
                    'eligible_sessions' => $simEligible,
                    'attendance_rate' => $simAttendanceRate,
                    'recent_30d_attendance_rate' => $simRecent30d,
                    'max_consecutive_absences' => $simMaxAbs,
                    'competition_count' => $simCompCount,
                    'competition_wins' => $simCompWins,
                    'competition_losses' => $simCompLosses,
                    'competition_win_rate' => $simCompWinRate,
                    'competition_outcome' => $simCompOutcome,
                    'competition_result_score' => $simMedalScore,
                    'achievement_count' => $simAchCount,
                    'achievement_type_code' => $simAchType,
                    'gold_count' => $simGold,
                    'silver_count' => $simSilver,
                    'bronze_count' => $simBronze,
                    'general_achievement_count' => $simGeneralAch,
                    'current_belt' => $simCurrBelt,
                    'previous_belt' => $simPrevBelt,
                    'current_belt_rank' => $simCurrRank,
                    'previous_belt_rank' => $simPrevRank,
                    'belt_change' => $simBeltChange,
                    'belt_progression' => $simBeltChange,
                    'grading_attempts' => $simGradingAttempts,
                    'grading_pass_rate' => $simGradingPassRate,
                    'period_length' => $simPeriodLen,
                    'training_type' => $simTrainingType,
                ];
                $savedModel = rf_load_saved_model();
                if ($modelReady) {
                    $activeModel = ($savedModel && (int) ($savedModel['training_samples'] ?? 0) === $assessmentTotal)
                        ? $savedModel
                        : train_performance_forest_with_metrics($assessmentRows);
                    $performanceMetrics = $activeModel;
                    $simulationResult = predict_performance($activeModel, $simFeatures);
                    $simulationResult['mode'] = 'stacked_random_forest';
                } elseif ($savedModel) {
                    $performanceMetrics = $savedModel;
                    $simulationResult = predict_performance($savedModel, $simFeatures);
                    $simulationResult['mode'] = 'stacked_random_forest';
                } else {
                    throw new InvalidArgumentException('Train the Stacked Random Forest model first (at least ' . MIN_TRAINING_SAMPLES . ' labeled assessments with ' . MIN_SAMPLES_PER_LEVEL . ' per class).');
                }
                $activePredictionTab = 'simulator';
            } elseif ($predictionAction === 'update_assessment') {
                $assessmentId = filter_var($_POST['assessment_id'] ?? null, FILTER_VALIDATE_INT);
                $actualLevel = (string) ($_POST['actual_level'] ?? '');
                if (!$assessmentId || !in_array($actualLevel, PREDICTION_LEVELS, true)) {
                    throw new InvalidArgumentException('Select a valid assessment and performance level.');
                }
                $upd = $pdo->prepare('UPDATE performance_assessments SET actual_level = ? WHERE id = ?');
                $upd->execute([$actualLevel, $assessmentId]);
                $activePredictionTab = 'assessments';
                $message = 'Coach assessment updated.';
            } elseif ($predictionAction === 'delete_assessment') {
                $assessmentId = filter_var($_POST['assessment_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$assessmentId) {
                    throw new InvalidArgumentException('Select a valid assessment to delete.');
                }
                $del = $pdo->prepare('DELETE FROM performance_assessments WHERE id = ?');
                $del->execute([$assessmentId]);
                $activePredictionTab = 'assessments';
                $message = $del->rowCount() > 0 ? 'Coach assessment removed.' : 'The selected assessment no longer exists.';
            } else {
                $studentId = active_module_student_id($pdo, $_POST['student_id'] ?? null);
                $assessedOn = trim((string) ($_POST['assessed_on'] ?? ''));
                $actualLevel = (string) ($_POST['actual_level'] ?? '');
                $periodDaysInput = filter_var($_POST['period_days'] ?? DEFAULT_PERIOD_DAYS, FILTER_VALIDATE_INT);
                $selectedPeriodDays = ($periodDaysInput !== false && $periodDaysInput >= 0 && $periodDaysInput <= 3650)
                    ? (int) $periodDaysInput
                    : DEFAULT_PERIOD_DAYS;
                if (!module_valid_date($assessedOn)) {
                    throw new InvalidArgumentException('Select a student and enter a valid assessment date.');
                }
                if ($assessedOn > (new DateTimeImmutable('today'))->format('Y-m-d')) {
                    throw new InvalidArgumentException('The assessment date cannot be in the future.');
                }
                if (!in_array($actualLevel, PREDICTION_LEVELS, true)) {
                    throw new InvalidArgumentException('Select a valid performance level.');
                }
                $features = performance_features($pdo, $studentId, $assessedOn, $selectedPeriodDays);
                $stmt = $pdo->prepare(
                    'INSERT INTO performance_assessments (
                         student_id, assessed_on, period_length, training_type,
                         attended_sessions, eligible_sessions, attendance_rate,
                         recent_30d_attendance_rate, max_consecutive_absences,
                         competition_count, competition_wins, competition_losses, competition_win_rate,
                         competition_outcome, competition_result_score,
                         achievement_count, achievement_type_code, gold_count, silver_count, bronze_count, general_achievement_count,
                         current_belt, previous_belt, current_belt_rank, previous_belt_rank, belt_change,
                         belt_progression, grading_attempts, grading_pass_rate, actual_level
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([
                    $studentId,
                    $assessedOn,
                    $features['period_length'],
                    $features['training_type'],
                    $features['attended_sessions'],
                    $features['eligible_sessions'],
                    $features['attendance_rate'],
                    $features['recent_30d_attendance_rate'],
                    $features['max_consecutive_absences'],
                    $features['competition_count'],
                    $features['competition_wins'],
                    $features['competition_losses'],
                    $features['competition_win_rate'],
                    $features['competition_outcome'],
                    $features['competition_result_score'],
                    $features['achievement_count'],
                    $features['achievement_type_code'],
                    $features['gold_count'],
                    $features['silver_count'],
                    $features['bronze_count'],
                    $features['general_achievement_count'],
                    $features['current_belt'],
                    $features['previous_belt'],
                    $features['current_belt_rank'],
                    $features['previous_belt_rank'],
                    $features['belt_change'],
                    $features['belt_progression'],
                    $features['grading_attempts'],
                    $features['grading_pass_rate'],
                    $actualLevel,
                ]);
                $activePredictionTab = 'assessments';
                $message = 'Coach assessment and 4-domain Taekwondo feature snapshot saved.';
            }
        } else {
            if ($action === 'delete_report') {
                $reportId = filter_var($_POST['report_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$reportId) {
                    throw new InvalidArgumentException('Select a valid report entry to delete.');
                }
                $del = $pdo->prepare('DELETE FROM reports WHERE id = ?');
                $del->execute([$reportId]);
                $message = $del->rowCount() > 0 ? 'Report log entry deleted.' : 'The selected report entry no longer exists.';
            } else {
                $reportName = trim((string) ($_POST['name'] ?? ''));
                $reportDate = trim((string) ($_POST['record_date'] ?? ''));
                if ($reportName === '' || module_text_length($reportName) > 150) {
                    throw new InvalidArgumentException('Enter a report name using no more than 150 characters.');
                }
                if ($reportDate !== '' && !module_valid_date($reportDate)) {
                    throw new InvalidArgumentException('Enter a valid report date.');
                }
                $stmt = $pdo->prepare('INSERT INTO reports (name, report_date) VALUES (?, ?)');
                $stmt->execute([$reportName, $reportDate ?: null]);
                $message = 'Report entry saved to history.';
            }
        }
        if (!in_array($type, ['attendance', 'prediction', 'reports'], true) && $message === '') {
            $message = 'Record saved successfully.';
        }
    }

    if (!$isStaff && $type === 'achievements') {
        $studentId = (int) ($_SESSION['user']['student_id'] ?? 0);
        $stmt = $pdo->prepare(
            'SELECT a.id, a.title, a.achievement_type, a.achieved_on AS record_date,
                    CONCAT(s.full_name, " - ", a.title, " (", a.achievement_type, ")") AS label
             FROM achievements a JOIN students s ON s.id = a.student_id
             WHERE a.student_id = ? ORDER BY a.created_at DESC'
        );
        $stmt->execute([$studentId]);
        $rows = $stmt->fetchAll();
    } elseif ($type === 'attendance') {
        $liveWhere = ['a.attended_on BETWEEN ? AND ?'];
        $liveParams = [ATTENDANCE_START_DATE, $attendanceEndDate];
        if ($filterDate !== '' && module_valid_date($filterDate)) {
            $liveWhere[] = 'a.attended_on = ?';
            $liveParams[] = $filterDate;
        }
        if (in_array($filterActivity, ['Training', 'Competition', 'Belt Grading'], true)) {
            $liveWhere[] = 'a.activity = ?';
            $liveParams[] = $filterActivity;
        }
        if ($filterStudentId > 0) {
            $liveWhere[] = 'a.student_id = ?';
            $liveParams[] = $filterStudentId;
        }
        $historyWhere = [
            'h.session_date BETWEEN ? AND ?',
            "h.status IN ('Present', 'Absent')",
        ];
        $historyParams = [ATTENDANCE_START_DATE, $attendanceEndDate];
        if ($filterDate !== '' && module_valid_date($filterDate)) {
            $historyWhere[] = 'h.session_date = ?';
            $historyParams[] = $filterDate;
        }
        if ($filterActivity !== '' && $filterActivity !== 'Training') {
            $historyWhere[] = '1 = 0';
        }
        if ($filterStudentId > 0) {
            $historyWhere[] = 'h.student_id = ?';
            $historyParams[] = $filterStudentId;
        }
        $stmt = $pdo->prepare(
            'SELECT combined.id, combined.record_date, combined.label, combined.source, combined.created_at
             FROM (
                 SELECT a.id, a.attended_on AS record_date,
                        CONCAT(s.full_name, " (", s.student_code, ") - ", a.activity, " · Present") AS label,
                        "live" AS source, a.created_at
                 FROM attendance a
                 JOIN students s ON s.id = a.student_id
                 WHERE ' . implode(' AND ', $liveWhere) . '
                 UNION ALL
                 SELECT NULL AS id, h.session_date AS record_date,
                        CONCAT(s.full_name, " (", s.student_code, ") - Training · ", h.status) AS label,
                        "history" AS source, h.created_at
                 FROM attendance_history h
                 JOIN students s ON s.id = h.student_id
                 WHERE ' . implode(' AND ', $historyWhere) . '
                   AND NOT EXISTS (
                       SELECT 1 FROM attendance a
                       WHERE a.student_id = h.student_id
                         AND a.activity = "Training"
                         AND a.attended_on = h.session_date
                   )
             ) combined
             ORDER BY combined.record_date DESC, combined.created_at DESC
             LIMIT 100'
        );
        $stmt->execute(array_merge($liveParams, $historyParams));
        $rows = $stmt->fetchAll();
    } elseif (!$isStaff && $type === 'grading') {
        $studentId = (int) ($_SESSION['user']['student_id'] ?? 0);
        $stmt = $pdo->prepare(
            'SELECT g.id, g.belt_level, g.result, g.grading_date AS record_date,
                    CONCAT(s.full_name, " - ", g.belt_level, " (", COALESCE(g.result, "Pending"), ")") AS label
             FROM belt_gradings g JOIN students s ON s.id = g.student_id
             WHERE g.student_id = ? ORDER BY g.created_at DESC'
        );
        $stmt->execute([$studentId]);
        $rows = $stmt->fetchAll();
    } elseif ($type === 'competitions') {
        $rows = $pdo->query(
            'SELECT id, name, location, event_date AS record_date, end_date, CONCAT(name, " - ", COALESCE(location, "No location")) AS label
             FROM competitions ORDER BY event_date IS NULL, event_date DESC, created_at DESC'
        )->fetchAll();
        try {
            $crRows = $pdo->query(
                'SELECT cr.competition_id, cr.competition_day, cr.event_date, cr.age_group,
                        cr.belt_grade, cr.event_format, cr.discipline, cr.medal, cr.outcome,
                        s.full_name, s.student_code
                 FROM competition_records cr
                 JOIN students s ON s.id = cr.student_id
                 WHERE cr.competition_id IS NOT NULL
                 ORDER BY cr.event_date ASC, FIELD(cr.medal, "Gold", "Silver", "Bronze", "None"), s.full_name ASC'
            )->fetchAll();
            foreach ($crRows as $cr) {
                $cid = (int) $cr['competition_id'];
                if (!isset($competitionResultsByComp[$cid])) {
                    $competitionResultsByComp[$cid] = [
                        'total' => 0,
                        'wins' => 0,
                        'losses' => 0,
                        'Gold' => 0,
                        'Silver' => 0,
                        'Bronze' => 0,
                        'items' => [],
                    ];
                }
                $competitionResultsByComp[$cid]['total']++;
                if ($cr['outcome'] === 'Win') {
                    $competitionResultsByComp[$cid]['wins']++;
                } else {
                    $competitionResultsByComp[$cid]['losses']++;
                }
                if (isset($competitionResultsByComp[$cid][$cr['medal']])) {
                    $competitionResultsByComp[$cid][$cr['medal']]++;
                }
                $competitionResultsByComp[$cid]['items'][] = $cr;
            }
        } catch (Throwable $ignored) {
            $competitionResultsByComp = [];
        }
    } elseif ($type === 'achievements') {
        $rows = $pdo->query(
            'SELECT a.id, a.title, a.achievement_type, a.achieved_on AS record_date,
                    CONCAT(s.full_name, " (", s.student_code, ") - ", a.title, " (", a.achievement_type, ")") AS label
             FROM achievements a JOIN students s ON s.id = a.student_id
             ORDER BY a.achieved_on DESC, a.created_at DESC LIMIT 100'
        )->fetchAll();
    } elseif ($type === 'grading') {
        $rows = $pdo->query(
            'SELECT g.id, g.previous_belt, g.belt_level, g.result, g.grading_date AS record_date,
                    CONCAT(s.full_name, " (", s.student_code, ") - ",
                           IF(g.previous_belt IS NOT NULL AND g.previous_belt <> "", CONCAT(g.previous_belt, " -> "), ""),
                           g.belt_level, " (", COALESCE(g.result, "Pending"), ")") AS label
             FROM belt_gradings g JOIN students s ON s.id = g.student_id
             ORDER BY g.grading_date DESC, g.created_at DESC LIMIT 100'
        )->fetchAll();
    } elseif ($type === 'prediction') {
        $predCols = 'p.student_id, s.full_name, s.student_code, p.generated_at,
                     p.period_length, p.training_type,
                     p.attended_sessions, p.eligible_sessions, p.attendance_rate,
                     p.recent_30d_attendance_rate, p.max_consecutive_absences,
                     p.competition_count, p.competition_wins, p.competition_losses, p.competition_win_rate,
                     p.competition_outcome, p.competition_result_score,
                     p.achievement_count, p.achievement_type_code, p.gold_count, p.silver_count, p.bronze_count, p.general_achievement_count,
                     p.current_belt, p.previous_belt, p.current_belt_rank, p.previous_belt_rank, p.belt_change, p.belt_progression,
                     p.grading_attempts, p.grading_pass_rate,
                     p.attendance_dt_level, p.competition_dt_level, p.achievement_dt_level, p.belt_dt_level,
                     p.predicted_level, p.vote_share,
                     p.vote_high_pct, p.vote_medium_pct, p.vote_low_pct,
                     p.performance_score, p.attendance_score, p.competition_score, p.achievement_score, p.belt_score,
                     p.risk_level, p.grading_readiness, p.competition_readiness, p.analysis_summary,
                     p.training_sample_count';
        $predictionQuery = $showAllPredictionHistory
            ? "SELECT {$predCols}
               FROM model_predictions p JOIN students s ON s.id = p.student_id
               ORDER BY p.generated_at DESC, s.full_name"
            : "SELECT {$predCols}
               FROM model_predictions p
               JOIN (SELECT student_id, MAX(id) AS latest_id FROM model_predictions GROUP BY student_id) latest ON latest.latest_id = p.id
               JOIN students s ON s.id = p.student_id
               ORDER BY s.full_name";
        $rows = $pdo->query($predictionQuery)->fetchAll();
        $cohortBenchmarks = rf_compute_cohort_benchmarks($rows);
        foreach ($rows as $r) {
            if (isset($predictionSummaryCounts[$r['predicted_level']])) {
                $predictionSummaryCounts[$r['predicted_level']]++;
            }
        }
    } else {
        $rows = $pdo->query('SELECT id, report_date AS record_date, name AS label FROM reports ORDER BY created_at DESC LIMIT 50')->fetchAll();
        $reportPreview = build_report_data($pdo, $reportType, $reportFrom, $reportTo, $reportStudentId);
        if ($reportStudentLabel !== '') {
            $reportPreview['period'] .= ' · Student: ' . $reportStudentLabel;
        }
        if ($reportType === 'performance_predictions') {
            $reportModelSummary = rf_load_saved_model();
            if ($reportModelSummary === null) {
                $repAssessments = $pdo->query(
                    'SELECT period_length, training_type, attended_sessions, eligible_sessions, attendance_rate,
                            recent_30d_attendance_rate, max_consecutive_absences,
                            competition_count, competition_wins, competition_losses, competition_win_rate,
                            competition_outcome, competition_result_score,
                            achievement_count, achievement_type_code, gold_count, silver_count, bronze_count, general_achievement_count,
                            current_belt, previous_belt, current_belt_rank, previous_belt_rank, belt_change, belt_progression,
                            grading_attempts, grading_pass_rate,
                            actual_level AS label
                     FROM performance_assessments ORDER BY id'
                )->fetchAll();
                if (count($repAssessments) >= MIN_TRAINING_SAMPLES) {
                    $repCounts = array_fill_keys(PREDICTION_LEVELS, 0);
                    foreach ($repAssessments as $ra) {
                        if (isset($repCounts[$ra['label']])) {
                            $repCounts[$ra['label']]++;
                        }
                    }
                    if (min($repCounts) >= MIN_SAMPLES_PER_LEVEL) {
                        $reportModelSummary = train_performance_forest_with_metrics($repAssessments);
                        rf_save_model($reportModelSummary);
                    }
                }
            }
        }
    }

    if ($type === 'prediction') {
        $attendanceHistoryCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM (' . combined_training_attendance_sql() . ') combined'
        )->fetchColumn();
        $assessmentRows = $pdo->query(
            'SELECT period_length, training_type, attended_sessions, eligible_sessions, attendance_rate,
                    recent_30d_attendance_rate, max_consecutive_absences,
                    competition_count, competition_wins, competition_losses, competition_win_rate,
                    competition_outcome, competition_result_score,
                    achievement_count, achievement_type_code, gold_count, silver_count, bronze_count, general_achievement_count,
                    current_belt, previous_belt, current_belt_rank, previous_belt_rank, belt_change, belt_progression,
                    grading_attempts, grading_pass_rate,
                    actual_level AS label
             FROM performance_assessments ORDER BY id'
        )->fetchAll();
        $assessmentRecords = $pdo->query(
            'SELECT pa.id, s.full_name, s.student_code, pa.assessed_on,
                    pa.period_length, pa.training_type,
                    pa.attended_sessions, pa.eligible_sessions, pa.attendance_rate,
                    pa.recent_30d_attendance_rate, pa.max_consecutive_absences,
                    pa.competition_count, pa.competition_wins, pa.competition_losses,
                    pa.competition_outcome, pa.competition_result_score,
                    pa.achievement_count, pa.achievement_type_code,
                    pa.current_belt, pa.previous_belt, pa.current_belt_rank, pa.belt_change, pa.belt_progression,
                    pa.grading_attempts, pa.grading_pass_rate,
                    pa.actual_level
             FROM performance_assessments pa
             JOIN students s ON s.id = pa.student_id
             ORDER BY pa.assessed_on DESC, pa.id DESC
             LIMIT 60'
        )->fetchAll();
        $assessmentTotal = count($assessmentRows);
        $assessmentCounts = array_fill_keys(PREDICTION_LEVELS, 0);
        foreach ($assessmentRows as $assessment) {
            $assessmentCounts[$assessment['label']]++;
        }
        $modelReady = ($trainingSessionCount > 0 || $assessmentTotal > 0) && $assessmentTotal >= MIN_TRAINING_SAMPLES;
        foreach ($assessmentCounts as $count) {
            $modelReady = $modelReady && $count >= MIN_SAMPLES_PER_LEVEL;
        }
        if ($modelReady && $performanceMetrics === null) {
            $savedModel = rf_load_saved_model();
            if ($savedModel && (int) ($savedModel['training_samples'] ?? 0) === $assessmentTotal) {
                $performanceMetrics = $savedModel;
            } else {
                $performanceMetrics = train_performance_forest_with_metrics($assessmentRows);
                rf_save_model($performanceMetrics);
            }
        }
        $latestAttendanceForecast = $pdo->query(
            'SELECT forecast_date, training_sample_count, validation_sample_count,
                    validation_accuracy, baseline_accuracy
             FROM attendance_predictions ORDER BY generated_at DESC LIMIT 1'
        )->fetch();
        if ($latestAttendanceForecast) {
            $latestAttendanceForecastDate = (string) $latestAttendanceForecast['forecast_date'];
            $attendanceForecastTrainingCount = (int) $latestAttendanceForecast['training_sample_count'];
            $attendanceForecastValidationCount = (int) $latestAttendanceForecast['validation_sample_count'];
            $attendanceForecastAccuracy = (float) $latestAttendanceForecast['validation_accuracy'];
            $attendanceForecastBaseline = (float) $latestAttendanceForecast['baseline_accuracy'];
            $forecastStmt = $pdo->prepare(
                'SELECT s.full_name, s.student_code, p.predicted_status, p.vote_share
                 FROM attendance_predictions p
                 JOIN students s ON s.id = p.student_id
                 WHERE p.forecast_date = ?
                 ORDER BY s.full_name'
            );
            $forecastStmt->execute([$latestAttendanceForecastDate]);
            $attendanceForecastRows = $forecastStmt->fetchAll();
        }
    }
} catch (InvalidArgumentException | PDOException $exception) {
    $error = $exception instanceof PDOException && (int) ($exception->errorInfo[1] ?? 0) === 1062
        ? 'A record with the same student and date already exists.'
        : $exception->getMessage();
} catch (Throwable $exception) {
    $error = 'The request could not be completed: ' . $exception->getMessage();
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?= e($module['title']) ?> | Taekwondo Student Management</title>
  <link rel="stylesheet" href="styles.css">
</head>
<body class="page-module" data-page="<?= e($pageKey) ?>">
  <div class="app">
    <?php render_sidebar($pageKey); ?>
    <main class="main">
      <header class="topbar">
        <div class="topbar-title"><div class="eyebrow">ACADEMY PORTAL</div><h1><?= e($module['title']) ?></h1></div>
        <div class="user"><?= e(ucfirst((string) $_SESSION['user']['role'])) ?></div>
      </header>
      <section class="content">
        <div class="container">
          <div class="page-intro">
            <div>
              <h2><?= e($module['heading']) ?></h2>
              <p class="muted"><?= e($module['description']) ?></p>
            </div>
            <?php if ($isStaff && $type === 'attendance'): ?>
              <div class="inline-actions">
                <a class="btn btn-primary btn-small" href="qr-attendance.php">Open QR Attendance Station</a>
                <a class="btn btn-secondary btn-small" href="qr-attendance.php#class-qr-card">Show Training Class QR</a>
              </div>
            <?php endif; ?>
          </div>
          <?php if ($message): ?><div class="notice notice-green section-gap"><?= e($message) ?></div><?php endif; ?>
          <?php if ($error): ?><div class="notice notice-yellow section-gap" role="alert"><?= e($error) ?></div><?php endif; ?>

          <?php if ($type === 'attendance'): ?>
            <div class="grid grid-2 section-gap">
              <div class="card">
                <div class="card-title">Weekly training schedule</div>
                <p class="muted">Three regular training days each week, from 1 January 2021 through today.</p>
                <div class="student-list">
                  <div class="student-row"><strong>Thursday</strong><small>7:30 pm–9:00 pm</small></div>
                  <div class="student-row"><strong>Saturday</strong><small>11:00 am–1:30 pm</small></div>
                  <div class="student-row"><strong>Sunday</strong><small>11:30 am–1:00 pm</small></div>
                </div>
                <p class="muted section-gap"><?= number_format($trainingSessionCount) ?> scheduled training dates. Scheduled dates do not mark any student present.</p>
                <hr style="margin:16px 0;border:0;border-top:1px solid var(--border)">
                <div class="card-title" style="font-size:14px">Register extra training session</div>
                <p class="muted" style="font-size:12px">Add a special or make-up training date outside the regular weekly schedule.</p>
                <form method="post" class="inline-actions" style="align-items:flex-end">
                  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                  <input type="hidden" name="action" value="create_session">
                  <div class="field" style="margin:0;flex:1">
                    <label for="session_date">Session date</label>
                    <input id="session_date" name="record_date" type="date" min="<?= e(ATTENDANCE_START_DATE) ?>" max="<?= e($attendanceEndDate) ?>" value="<?= e($attendanceEndDate) ?>" required>
                  </div>
                  <div class="field" style="margin:0;min-width:140px">
                    <label for="training_type">Training type</label>
                    <select id="training_type" name="training_type">
                      <?php foreach (TRAINING_TYPES as $tType): ?>
                        <option value="<?= e($tType) ?>"><?= e($tType) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <button class="btn btn-secondary" type="submit">Register session</button>
                </form>
              </div>
              <div class="card">
                <div class="card-title">Record manual attendance</div>
                <p class="muted">Training attendance is counted against scheduled sessions. Only record a student as attended when they were present.</p>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                  <input type="hidden" name="action" value="save_attendance">
                  <div class="field"><label for="student_id">Student</label><select id="student_id" name="student_id" required><option value="">Select student</option><?php foreach ($students as $student): ?><option value="<?= (int) $student['id'] ?>"><?= e($student['full_name'] . ' (' . $student['student_code'] . ')') ?></option><?php endforeach; ?></select></div>
                  <div class="field"><label for="activity">Activity</label><select id="activity" name="activity" required><option value="Training">Training</option><option value="Competition">Competition</option><option value="Belt Grading">Belt Grading</option></select></div>
                  <div class="field"><label for="record_date">Date</label><input id="record_date" name="record_date" type="date" min="<?= e(ATTENDANCE_START_DATE) ?>" max="<?= e($attendanceEndDate) ?>" value="<?= e($attendanceEndDate) ?>" required></div>
                  <button class="btn btn-primary" type="submit">Save attendance</button>
                </form>
              </div>
            </div>
            <div class="card section-gap">
              <div class="section-head">
                <div><div class="card-title">Saved attendance (1 Jan 2021–<?= e($attendanceEndDate) ?>)</div><p class="muted">Showing up to 100 latest matching records.</p></div>
                <span class="student-count"><?= count($rows) ?> shown</span>
              </div>
              <form method="get" class="filter-bar" data-live-form>
                <input type="hidden" name="type" value="attendance">
                <div class="field"><label for="filter_date">Filter by date</label><input id="filter_date" name="filter_date" type="date" value="<?= e($filterDate) ?>"></div>
                <div class="field">
                  <label for="filter_activity">Activity</label>
                  <select id="filter_activity" name="filter_activity">
                    <option value="">All activities</option>
                    <option value="Training"<?= $filterActivity === 'Training' ? ' selected' : '' ?>>Training</option>
                    <option value="Competition"<?= $filterActivity === 'Competition' ? ' selected' : '' ?>>Competition</option>
                    <option value="Belt Grading"<?= $filterActivity === 'Belt Grading' ? ' selected' : '' ?>>Belt Grading</option>
                  </select>
                </div>
                <div class="field">
                  <label for="filter_student_id">Student</label>
                  <select id="filter_student_id" name="filter_student_id">
                    <option value="">All students</option>
                    <?php foreach ($students as $student): ?>
                      <option value="<?= (int) $student['id'] ?>"<?= $filterStudentId === (int) $student['id'] ? ' selected' : '' ?>><?= e($student['full_name'] . ' (' . $student['student_code'] . ')') ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <button class="btn btn-primary" type="submit">Filter</button>
                <?php if ($filterDate !== '' || $filterActivity !== '' || $filterStudentId > 0): ?>
                  <a class="btn btn-secondary" href="module.php?type=attendance">Reset</a>
                <?php endif; ?>
              </form>
              <?php if (!$rows): ?>
                <div class="empty-state large"><strong>No attendance records match</strong><span>Scheduled training dates are ready; attendance is added when a student checks in or is recorded manually.</span></div>
              <?php else: ?>
                <div class="student-list">
                  <?php foreach ($rows as $row): ?>
                    <div class="student-row">
                      <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
                        <div>
                          <strong><?= e((string) $row['label']) ?></strong><br>
                          <small><?= e((string) ($row['record_date'] ?? '')) ?><?= $row['source'] === 'history' ? ' · Imported history' : '' ?></small>
                        </div>
                        <?php if ($row['source'] === 'live'): ?>
                          <form method="post" onsubmit="return confirm('Delete this attendance record?');">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="action" value="delete_attendance">
                            <input type="hidden" name="record_id" value="<?= (int) $row['id'] ?>">
                            <button class="btn btn-danger btn-small" type="submit">Delete</button>
                          </form>
                        <?php endif; ?>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>

          <?php elseif ($type === 'prediction'): ?>
            <?php
              $resolvedTab = $activePredictionTab !== ''
                  ? $activePredictionTab
                  : ($rows ? 'results' : 'overview');
              $cTotal = $cohortBenchmarks && $cohortBenchmarks['count'] > 0 ? (int) $cohortBenchmarks['count'] : 0;
              $highPct = $cTotal > 0 ? round(($cohortBenchmarks['high_count'] / $cTotal) * 100, 1) : 0.0;
              $medPct = $cTotal > 0 ? round(($cohortBenchmarks['medium_count'] / $cTotal) * 100, 1) : 0.0;
              $lowPct = $cTotal > 0 ? round(($cohortBenchmarks['low_count'] / $cTotal) * 100, 1) : 0.0;
              $atRiskTotal = $cTotal > 0 ? ((int) $cohortBenchmarks['high_risk_count'] + (int) $cohortBenchmarks['moderate_risk_count']) : 0;
              $attPresentCount = 0;
              $attAbsentCount = 0;
              foreach ($attendanceForecastRows as $afr) {
                  if (($afr['predicted_status'] ?? '') === 'Present') {
                      $attPresentCount++;
                  } else {
                      $attAbsentCount++;
                  }
              }
            ?>

            <!-- Executive Prediction Control Banner -->
            <div class="rf-hero card section-gap">
              <div class="rf-hero-main">
                <div class="rf-hero-badges">
                  <span class="eyebrow">STACKED ENSEMBLE ANALYTICS</span>
                  <span class="status-pill <?= $modelReady ? 'status-active' : 'status-inactive' ?>">
                    <?= $modelReady ? 'Model Ready · 4 DTs + 101 RF Trees' : $assessmentTotal . ' / ' . MIN_TRAINING_SAMPLES . ' Assessments' ?>
                  </span>
                </div>
                <h3>Taekwondo Performance &amp; Attendance Intelligence</h3>
                <p class="muted">
                  Combines 4 Specialist Decision Trees (Attendance, Competition W/L, Achievements, Belt Progression) into a 101-tree Random Forest with 0–100 scoring, readiness status, and coaching plans.
                </p>
              </div>
              <div class="rf-hero-actions">
                <?php if ($modelReady): ?>
                  <form method="post" class="rf-hero-run-form">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="generate_predictions">
                    <label class="sr-only" for="gen_period_days">Observation period</label>
                    <select id="gen_period_days" name="period_days" class="compact-select">
                      <option value="30"<?= $selectedPeriodDays === 30 ? ' selected' : '' ?>>Last 30 days</option>
                      <option value="90"<?= $selectedPeriodDays === 90 ? ' selected' : '' ?>>Last 90 days</option>
                      <option value="180"<?= $selectedPeriodDays === 180 ? ' selected' : '' ?>>Last 180 days</option>
                      <option value="365"<?= $selectedPeriodDays === 365 ? ' selected' : '' ?>>Last 365 days (Annual)</option>
                      <option value="0"<?= $selectedPeriodDays === 0 ? ' selected' : '' ?>>Full history</option>
                    </select>
                    <button class="btn btn-primary" type="submit">Train &amp; Predict All</button>
                  </form>
                <?php else: ?>
                  <form method="post" class="rf-hero-run-form" onsubmit="return confirm('Sync starter rubric assessments across all active students so the model can train?');">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="bootstrap_rubric_assessments">
                    <input type="hidden" name="period_days" value="<?= (int) $selectedPeriodDays ?>">
                    <button class="btn btn-primary" type="submit">Sync Starter Assessments</button>
                  </form>
                <?php endif; ?>
                <a class="btn btn-secondary" href="module.php?type=reports&amp;report_type=performance_predictions">Export Report / PDF</a>
              </div>
            </div>

            <!-- 5-Tab Workspace Navigation -->
            <div class="rf-tabs section-gap" role="tablist" aria-label="Performance prediction workspace">
              <button type="button" role="tab" class="rf-tab<?= $resolvedTab === 'results' ? ' is-active' : '' ?>" data-rf-tab="results" aria-selected="<?= $resolvedTab === 'results' ? 'true' : 'false' ?>">
                Student Results <span class="rf-tab-badge"><?= count($rows) ?></span>
              </button>
              <button type="button" role="tab" class="rf-tab<?= $resolvedTab === 'overview' ? ' is-active' : '' ?>" data-rf-tab="overview" aria-selected="<?= $resolvedTab === 'overview' ? 'true' : 'false' ?>">
                Model &amp; Metrics
              </button>
              <button type="button" role="tab" class="rf-tab<?= $resolvedTab === 'simulator' ? ' is-active' : '' ?>" data-rf-tab="simulator" aria-selected="<?= $resolvedTab === 'simulator' ? 'true' : 'false' ?>">
                Live Predictor
              </button>
              <button type="button" role="tab" class="rf-tab<?= $resolvedTab === 'assessments' ? ' is-active' : '' ?>" data-rf-tab="assessments" aria-selected="<?= $resolvedTab === 'assessments' ? 'true' : 'false' ?>">
                Training Data <span class="rf-tab-badge"><?= $assessmentTotal ?></span>
              </button>
              <button type="button" role="tab" class="rf-tab<?= $resolvedTab === 'attendance' ? ' is-active' : '' ?>" data-rf-tab="attendance" aria-selected="<?= $resolvedTab === 'attendance' ? 'true' : 'false' ?>">
                Attendance Forecast <span class="rf-tab-badge"><?= count($attendanceForecastRows) ?></span>
              </button>
            </div>

            <!-- TAB 1: STUDENT RESULTS (Paginated, Searchable, Sortable) -->
            <section class="rf-tab-panel" data-rf-panel="results"<?= $resolvedTab === 'results' ? '' : ' hidden' ?>>
              <?php if ($rows && $cohortBenchmarks && $cTotal > 0): ?>
                <div class="rf-cohort-panel section-gap">
                  <div class="eval-grid eval-grid-4" style="margin-top:0">
                    <div class="eval-box">
                      <span>Academy Avg Score</span>
                      <strong><?= number_format((float) $cohortBenchmarks['avg_performance_score'], 1) ?> <small style="display:inline;font-weight:700">/ 100</small></strong>
                      <small>Avg Attendance: <?= number_format((float) $cohortBenchmarks['avg_attendance_rate'], 1) ?>%</small>
                    </div>
                    <div class="eval-box">
                      <span>Tier Distribution</span>
                      <strong>H <?= (int) $cohortBenchmarks['high_count'] ?> · M <?= (int) $cohortBenchmarks['medium_count'] ?> · L <?= (int) $cohortBenchmarks['low_count'] ?></strong>
                      <small><?= number_format($highPct, 0) ?>% High · <?= number_format($medPct, 0) ?>% Med · <?= number_format($lowPct, 0) ?>% Low</small>
                    </div>
                    <div class="eval-box">
                      <span>Readiness Milestones</span>
                      <strong><?= (int) $cohortBenchmarks['grading_ready_count'] ?> Grading Ready</strong>
                      <small><?= (int) $cohortBenchmarks['competition_ready_count'] ?> Tournament Ready</small>
                    </div>
                    <div class="eval-box">
                      <span>Coach Follow-Up Queue</span>
                      <strong><?= (int) $cohortBenchmarks['high_risk_count'] ?> High Risk</strong>
                      <small><?= (int) $cohortBenchmarks['moderate_risk_count'] ?> Moderate · <?= (int) $cohortBenchmarks['low_risk_count'] ?> On Track</small>
                    </div>
                  </div>
                  <div class="rf-stacked-bar" aria-label="Academy tier distribution">
                    <?php if ($highPct > 0): ?><span class="rf-bar-high" style="width:<?= $highPct ?>%" title="High: <?= $highPct ?>%"></span><?php endif; ?>
                    <?php if ($medPct > 0): ?><span class="rf-bar-medium" style="width:<?= $medPct ?>%" title="Medium: <?= $medPct ?>%"></span><?php endif; ?>
                    <?php if ($lowPct > 0): ?><span class="rf-bar-low" style="width:<?= $lowPct ?>%" title="Low: <?= $lowPct ?>%"></span><?php endif; ?>
                  </div>
                </div>

                <div class="card section-gap">
                  <div class="section-head">
                    <div>
                      <div class="card-title">Student Performance Evaluations <?= $showAllPredictionHistory ? '(All Runs)' : '(Latest per Student)' ?></div>
                      <p class="muted" id="prediction-page-summary">Showing paginated evaluations with 0–100 score, 4-domain diagnostics, and coaching roadmap.</p>
                    </div>
                    <div class="inline-actions" style="margin-top:0">
                      <?php if ($showAllPredictionHistory): ?>
                        <a class="btn btn-secondary btn-small" href="module.php?type=prediction#results">Latest only</a>
                      <?php else: ?>
                        <a class="btn btn-secondary btn-small" href="module.php?type=prediction&amp;history=all#results">Run history</a>
                      <?php endif; ?>
                    </div>
                  </div>

                  <div class="rf-filter-toolbar">
                    <input id="prediction-search" type="search" placeholder="Search student name, ID, or belt..." aria-label="Search prediction results">
                    <select id="prediction-sort" class="compact-select" aria-label="Sort predictions">
                      <option value="score-desc">Sort: Highest Score</option>
                      <option value="score-asc">Sort: Lowest Score (At-Risk First)</option>
                      <option value="att-desc">Sort: Highest Attendance</option>
                      <option value="name-asc">Sort: Name (A–Z)</option>
                    </select>
                    <div class="rf-level-filters" role="group" aria-label="Filter by predicted level or risk">
                      <button type="button" class="btn btn-secondary btn-small is-active" data-level-filter="all">All (<?= count($rows) ?>)</button>
                      <button type="button" class="btn btn-secondary btn-small" data-level-filter="high">High (<?= $predictionSummaryCounts['High'] ?>)</button>
                      <button type="button" class="btn btn-secondary btn-small" data-level-filter="medium">Med (<?= $predictionSummaryCounts['Medium'] ?>)</button>
                      <button type="button" class="btn btn-secondary btn-small" data-level-filter="low">Low (<?= $predictionSummaryCounts['Low'] ?>)</button>
                      <button type="button" class="btn btn-secondary btn-small" data-level-filter="at-risk">At Risk (<?= $atRiskTotal ?>)</button>
                    </div>
                  </div>

                  <div class="prediction-result-list" id="prediction-result-list">
                    <?php foreach ($rows as $row): ?>
                      <?php
                        $levelClass = strtolower((string) $row['predicted_level']);
                        $eval = rf_build_detailed_evaluation(
                            $row,
                            (string) $row['predicted_level'],
                            (float) $row['vote_share'],
                            rf_extract_row_vote_percentages($row),
                            rf_extract_row_specialists($row),
                            $cohortBenchmarks
                        );
                        $vp = $eval['vote_percentages'];
                        $riskClass = $eval['risk_level'] === 'High Risk' ? 'risk-high' : ($eval['risk_level'] === 'Moderate Risk' ? 'risk-moderate' : 'risk-low');
                        $isAtRisk = $eval['risk_level'] !== 'Low Risk';
                        $gradingPillClass = $eval['grading_readiness'] === 'Ready for Grading' ? 'risk-low' : ($eval['grading_readiness'] === 'Conditional' ? 'risk-moderate' : 'risk-high');
                      ?>
                      <article
                        class="prediction-result"
                        data-level="<?= e($levelClass) ?>"
                        data-risk="<?= $isAtRisk ? 'at-risk' : 'ok' ?>"
                        data-score="<?= number_format((float) $eval['performance_score'], 1, '.', '') ?>"
                        data-att="<?= number_format((float) ($row['attendance_rate'] ?? 0), 1, '.', '') ?>"
                        data-name="<?= e(strtolower((string) $row['full_name'])) ?>"
                        data-search="<?= e(strtolower((string) $row['full_name'] . ' ' . (string) $row['student_code'] . ' ' . (string) ($row['current_belt'] ?? ''))) ?>"
                      >
                        <div class="prediction-result-header">
                          <div class="prediction-student">
                            <div class="rf-student-title-row">
                              <span class="rf-score-ring rf-ring-<?= e($levelClass) ?>" title="Composite Performance Score">
                                <strong><?= number_format((float) $eval['performance_score'], 0) ?></strong>
                              </span>
                              <div>
                                <strong><?= e((string) $row['full_name']) ?></strong>
                                <small>
                                  <?= e((string) $row['student_code']) ?>
                                  <?= !empty($row['current_belt']) ? ' · ' . e((string) $row['current_belt']) : '' ?>
                                  · <?= e((string) $row['generated_at']) ?>
                                </small>
                              </div>
                            </div>
                          </div>
                          <div class="prediction-outcome">
                            <span class="prediction-level prediction-level-<?= e($levelClass) ?>"><?= e((string) $eval['predicted_level']) ?> · <?= e((string) $eval['performance_band']) ?></span>
                            <span class="prediction-vote">
                              <strong><?= number_format((float) $eval['vote_share'], 1) ?>%</strong>
                              <small><?= e((string) $eval['certainty_label']) ?></small>
                            </span>
                          </div>
                        </div>

                        <div class="rf-readiness-strip">
                          <span class="rf-meta-pill <?= e($riskClass) ?>"><?= e((string) $eval['risk_level']) ?></span>
                          <span class="rf-meta-pill <?= e($gradingPillClass) ?>">Grading: <?= e((string) $eval['grading_readiness']) ?></span>
                          <span class="rf-meta-pill rf-pill-neutral">Comp: <?= e((string) $eval['competition_readiness']) ?></span>
                          <span class="rf-meta-pill rf-pill-neutral"><?= e((string) $eval['momentum']) ?></span>
                        </div>

                        <div class="rf-prob-strip">
                          <div class="rf-prob-labels">
                            <span>101-Tree Vote Split</span>
                            <span>
                              <strong class="txt-high">High <?= number_format((float) $vp['High'], 1) ?>%</strong> ·
                              <strong class="txt-med">Med <?= number_format((float) $vp['Medium'], 1) ?>%</strong> ·
                              <strong class="txt-low">Low <?= number_format((float) $vp['Low'], 1) ?>%</strong>
                            </span>
                          </div>
                          <div class="rf-stacked-bar">
                            <?php if ((float) $vp['High'] > 0): ?><span class="rf-bar-high" style="width:<?= (float) $vp['High'] ?>%"></span><?php endif; ?>
                            <?php if ((float) $vp['Medium'] > 0): ?><span class="rf-bar-medium" style="width:<?= (float) $vp['Medium'] ?>%"></span><?php endif; ?>
                            <?php if ((float) $vp['Low'] > 0): ?><span class="rf-bar-low" style="width:<?= (float) $vp['Low'] ?>%"></span><?php endif; ?>
                          </div>
                        </div>

                        <div class="rf-domain-grid">
                          <?php foreach ($eval['domains'] as $dInfo): ?>
                            <div class="rf-domain-card">
                              <div class="rf-domain-head">
                                <span><?= e((string) $dInfo['label']) ?></span>
                                <strong><?= number_format((float) $dInfo['score'], 0) ?>/100</strong>
                              </div>
                              <div class="importance-bar" style="height:6px;margin:5px 0">
                                <span class="rf-bar-<?= $dInfo['status'] === 'Strong' ? 'high' : ($dInfo['status'] === 'Moderate' ? 'medium' : 'low') ?>" style="width:<?= min(100, max(0, (float) $dInfo['score'])) ?>%"></span>
                              </div>
                              <div class="rf-domain-metric">
                                <?= e((string) $dInfo['primary_metric']) ?> · DT: <strong><?= e((string) $dInfo['dt_level']) ?></strong>
                              </div>
                              <small class="muted"><?= e((string) $dInfo['secondary_detail']) ?></small>
                              <?php if (!empty($dInfo['cohort_delta'])): ?>
                                <small class="rf-cohort-delta"><?= e((string) $dInfo['cohort_delta']) ?></small>
                              <?php endif; ?>
                            </div>
                          <?php endforeach; ?>
                        </div>

                        <details class="rf-detail-drawer">
                          <summary>View Full Explanation, Strengths, Gaps &amp; Coaching Plan</summary>
                          <div class="rf-detail-body">
                            <div class="rf-explain-box">
                              <strong>Explainable AI Decision Summary:</strong>
                              <p><?= e((string) $eval['decision_explanation']) ?></p>
                            </div>
                            <div class="rf-readiness-notes">
                              <div><strong>Risk Assessment:</strong> <?= e((string) $eval['risk_reason']) ?></div>
                              <div><strong>Grading Readiness:</strong> <?= e((string) $eval['grading_reason']) ?></div>
                              <div><strong>Competition Readiness:</strong> <?= e((string) $eval['competition_reason']) ?></div>
                            </div>
                            <div class="rf-sw-grid">
                              <div class="rf-sw-col rf-sw-strengths">
                                <strong>Key Strengths</strong>
                                <ul><?php foreach ($eval['strengths'] as $st): ?><li><?= e($st) ?></li><?php endforeach; ?></ul>
                              </div>
                              <div class="rf-sw-col rf-sw-gaps">
                                <strong>Areas to Improve</strong>
                                <ul><?php foreach ($eval['weaknesses'] as $wk): ?><li><?= e($wk) ?></li><?php endforeach; ?></ul>
                              </div>
                            </div>
                            <div class="rf-sw-grid">
                              <div class="rf-targets-box">
                                <strong>Measurable Targets (<?= e((string) $eval['next_level_goal']) ?>)</strong>
                                <ol><?php foreach ($eval['improvement_targets'] as $tgt): ?><li><?= e($tgt) ?></li><?php endforeach; ?></ol>
                              </div>
                              <div class="rf-coach-box">
                                <strong>Recommended Coach Actions</strong>
                                <ul class="rf-tips"><?php foreach ($eval['recommendations'] as $tip): ?><li><?= e($tip) ?></li><?php endforeach; ?></ul>
                              </div>
                            </div>
                          </div>
                        </details>

                        <div class="prediction-result-foot">
                          <span>Score <?= number_format((float) $eval['performance_score'], 1) ?>/100 · Trained on <?= (int) $row['training_sample_count'] ?> assessments<?= !empty($row['period_length']) ? ' · ' . (int) $row['period_length'] . 'd' : '' ?></span>
                          <span class="rf-foot-links">
                            <a href="students.php?id=<?= (int) $row['student_id'] ?>">Profile</a>
                            &middot;
                            <a href="module.php?type=reports&amp;report_type=performance_predictions&amp;student_id=<?= (int) $row['student_id'] ?>">Full Report</a>
                            &middot;
                            <a href="module.php?type=reports&amp;report_type=performance_predictions&amp;student_id=<?= (int) $row['student_id'] ?>&amp;export=pdf">Download PDF</a>
                          </span>
                        </div>
                      </article>
                    <?php endforeach; ?>
                  </div>

                  <div class="rf-pagination" id="prediction-pagination" hidden>
                    <button type="button" class="btn btn-secondary btn-small" id="pred-prev">&larr; Previous</button>
                    <span class="muted" id="pred-page-info">Page 1 of 1</span>
                    <button type="button" class="btn btn-secondary btn-small" id="pred-next">Next &rarr;</button>
                  </div>
                </div>
              <?php else: ?>
                <div class="card section-gap">
                  <div class="empty-state large">
                    <strong>No student performance evaluations generated yet</strong>
                    <span>Click <strong>Train &amp; Predict All</strong> in the header above (or switch to <strong>Training Data</strong> to sync starter assessments first).</span>
                  </div>
                </div>
              <?php endif; ?>
            </section>

            <!-- TAB 2: MODEL ARCHITECTURE & VALIDATION METRICS -->
            <section class="rf-tab-panel" data-rf-panel="overview"<?= $resolvedTab === 'overview' ? '' : ' hidden' ?>>
              <div class="card section-gap">
                <div class="eyebrow">ENSEMBLE PIPELINE</div>
                <div class="card-title">How the Stacked Taekwondo Random Forest Works</div>
                <div class="rf-pipeline-flow section-gap">
                  <div class="rf-pipeline-step">
                    <span class="rf-step-num">STAGE 1</span>
                    <strong>4 Domain Decision Trees</strong>
                    <small>Specialist CART trees independently score Attendance, Competition W/L, Achievements, and Belt Progression using stratified out-of-fold validation.</small>
                  </div>
                  <div class="rf-pipeline-arrow" aria-hidden="true">&rarr;</div>
                  <div class="rf-pipeline-step">
                    <span class="rf-step-num">STAGE 2</span>
                    <strong>101-Tree Random Forest</strong>
                    <small>Combines the 4 specialist outputs via bootstrap aggregation and random split selection to produce leak-free Out-of-Bag predictions.</small>
                  </div>
                  <div class="rf-pipeline-arrow" aria-hidden="true">&rarr;</div>
                  <div class="rf-pipeline-step">
                    <span class="rf-step-num">STAGE 3</span>
                    <strong>Explainable Analytics</strong>
                    <small>Generates a 0–100 Performance Index, H/M/L vote split, Risk &amp; Readiness badges, Cohort deltas, and personalized coaching targets.</small>
                  </div>
                </div>
              </div>

              <?php if ($modelReady && $performanceMetrics): ?>
                <div class="card section-gap">
                  <div class="section-head">
                    <div>
                      <div class="eyebrow">MODEL VALIDATION</div>
                      <div class="card-title">Random Forest Accuracy, Specialist Trees &amp; Confusion Matrix</div>
                    </div>
                    <span class="status-pill status-active"><?= e((string) ($performanceMetrics['engine'] ?? 'stacked-rf')) ?></span>
                  </div>

                  <div class="eval-grid eval-grid-4">
                    <div class="eval-box">
                      <span>Random Forest OOB Accuracy</span>
                      <strong><?= $performanceMetrics['oob_accuracy'] !== null ? number_format((float) $performanceMetrics['oob_accuracy'], 1) . '%' : '—' ?></strong>
                      <small><?= (int) ($performanceMetrics['oob_evaluated'] ?? 0) ?> OOB samples</small>
                    </div>
                    <div class="eval-box">
                      <span>Macro F1-Score</span>
                      <strong><?= isset($performanceMetrics['macro_f1']) && $performanceMetrics['macro_f1'] !== null ? number_format((float) $performanceMetrics['macro_f1'], 1) . '%' : '—' ?></strong>
                      <small>Balanced Low / Med / High</small>
                    </div>
                    <div class="eval-box">
                      <span>Ensemble Structure</span>
                      <strong>4 DTs + <?= (int) ($performanceMetrics['n_estimators'] ?? RF_N_ESTIMATORS) ?> RF</strong>
                      <small>DT depth <?= (int) ($performanceMetrics['specialist_max_depth'] ?? RF_SPECIALIST_MAX_DEPTH) ?> · RF depth <?= (int) ($performanceMetrics['max_depth'] ?? RF_MAX_DEPTH) ?></small>
                    </div>
                    <div class="eval-box">
                      <span>Training Samples</span>
                      <strong><?= $assessmentTotal ?> Labeled</strong>
                      <small>Low <?= $assessmentCounts['Low'] ?> · Med <?= $assessmentCounts['Medium'] ?> · High <?= $assessmentCounts['High'] ?></small>
                    </div>
                  </div>

                  <?php if (!empty($performanceMetrics['cv_accuracy']) || !empty($performanceMetrics['test_accuracy'])): ?>
                    <div class="notice notice-green" style="margin:12px 0">
                      Python scikit-learn cross-validation metrics:
                      <?php if (!empty($performanceMetrics['cv_accuracy'])): ?>
                        <strong>5-Fold CV Accuracy: <?= number_format((float) $performanceMetrics['cv_accuracy'], 1) ?>%</strong>
                      <?php endif; ?>
                      <?php if (!empty($performanceMetrics['test_accuracy'])): ?>
                        · <strong>80/20 Holdout Test Accuracy: <?= number_format((float) $performanceMetrics['test_accuracy'], 1) ?>%</strong>
                      <?php endif; ?>
                    </div>
                  <?php endif; ?>

                  <?php if (!empty($performanceMetrics['specialists']) && is_array($performanceMetrics['specialists'])): ?>
                    <div class="rf-subpanel section-gap">
                      <div class="rf-subpanel-title">Stage 1: Four Domain Specialist Decision Trees (Stratified OOF)</div>
                      <div class="eval-grid eval-grid-4" style="margin-bottom:0">
                        <?php foreach (RF_SPECIALIST_DOMAINS as $dKey => $dSpec): ?>
                          <?php
                            $sInfo = $performanceMetrics['specialists'][$dKey] ?? [];
                            $sAcc = isset($sInfo['oof_accuracy']) && $sInfo['oof_accuracy'] !== null ? (float) $sInfo['oof_accuracy'] : 0.0;
                          ?>
                          <div class="eval-box">
                            <span><?= e(str_replace(' Decision Tree', '', $dSpec['label'])) ?> DT</span>
                            <strong><?= $sAcc > 0 ? number_format($sAcc, 1) . '%' : '—' ?></strong>
                            <div class="importance-bar" style="height:6px;margin:6px 0"><span style="width:<?= min(100, max(0, $sAcc)) ?>%"></span></div>
                            <small>Macro F1: <?= isset($sInfo['oof_macro_f1']) && $sInfo['oof_macro_f1'] !== null ? number_format((float) $sInfo['oof_macro_f1'], 1) . '%' : '—' ?></small>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    </div>
                  <?php endif; ?>

                  <div class="grid grid-2 section-gap">
                    <div class="rf-subpanel">
                      <div class="rf-subpanel-title">Stage 2 Random Forest Feature Importance</div>
                      <?php foreach ($performanceMetrics['feature_importance'] as $featKey => $pct): ?>
                        <div class="importance-row">
                          <span><?= e(RF_FEATURE_LABELS[$featKey] ?? $featKey) ?></span>
                          <div class="importance-bar"><span style="width:<?= min(100, max(0, (float) $pct)) ?>%"></span></div>
                          <strong><?= number_format((float) $pct, 1) ?>%</strong>
                        </div>
                      <?php endforeach; ?>
                    </div>

                    <div class="rf-subpanel">
                      <div class="rf-subpanel-title">Out-of-Bag Confusion Matrix &amp; Class F1</div>
                      <div class="student-table-wrap">
                        <table class="student-table rf-matrix-table">
                          <thead>
                            <tr><th>Actual \ Pred</th><th>Low</th><th>Medium</th><th>High</th><th>F1</th></tr>
                          </thead>
                          <tbody>
                            <?php foreach (PREDICTION_LEVELS as $actualCls): ?>
                              <tr>
                                <td><strong><?= e($actualCls) ?></strong></td>
                                <?php foreach (PREDICTION_LEVELS as $predCls): ?>
                                  <?php $cellVal = (int) ($performanceMetrics['confusion'][$actualCls][$predCls] ?? 0); ?>
                                  <td class="<?= $actualCls === $predCls ? 'rf-diag-cell' : '' ?>"><?= $cellVal ?></td>
                                <?php endforeach; ?>
                                <td><strong><?= number_format((float) ($performanceMetrics['per_class'][$actualCls]['f1'] ?? 0), 1) ?>%</strong></td>
                              </tr>
                            <?php endforeach; ?>
                          </tbody>
                        </table>
                      </div>
                    </div>
                  </div>
                </div>
              <?php else: ?>
                <div class="card section-gap">
                  <?php $progressPct = min(100, (int) round(($assessmentTotal / max(1, MIN_TRAINING_SAMPLES)) * 100)); ?>
                  <div class="card-title">Model Training Readiness</div>
                  <div class="rf-progress-wrap">
                    <div class="rf-progress-head">
                      <span>Total labeled assessments: <strong><?= $assessmentTotal ?> / <?= MIN_TRAINING_SAMPLES ?></strong></span>
                      <span>Low: <strong><?= $assessmentCounts['Low'] ?>/<?= MIN_SAMPLES_PER_LEVEL ?></strong> · Medium: <strong><?= $assessmentCounts['Medium'] ?>/<?= MIN_SAMPLES_PER_LEVEL ?></strong> · High: <strong><?= $assessmentCounts['High'] ?>/<?= MIN_SAMPLES_PER_LEVEL ?></strong></span>
                    </div>
                    <div class="importance-bar" style="height:12px"><span style="width:<?= $progressPct ?>%"></span></div>
                  </div>
                  <div class="notice notice-yellow section-gap">
                    At least <?= MIN_TRAINING_SAMPLES ?> labeled assessments with <?= MIN_SAMPLES_PER_LEVEL ?> examples in each tier (Low, Medium, High) are required before training.
                  </div>
                  <form method="post" class="inline-actions" onsubmit="return confirm('Sync starter rubric assessments across all active students?');">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="bootstrap_rubric_assessments">
                    <input type="hidden" name="period_days" value="<?= (int) $selectedPeriodDays ?>">
                    <button class="btn btn-primary" type="submit">Sync Starter Assessments (Coach Rubric)</button>
                  </form>
                </div>
              <?php endif; ?>
            </section>

            <!-- TAB 3: LIVE WHAT-IF PREDICTOR -->
            <section class="rf-tab-panel" data-rf-panel="simulator"<?= $resolvedTab === 'simulator' ? '' : ' hidden' ?>>
              <div class="grid grid-2 section-gap">
                <div class="card">
                  <div class="section-head" style="margin-bottom:10px">
                    <div>
                      <div class="eyebrow">WHAT-IF SIMULATOR</div>
                      <div class="card-title">Test Student Scenarios Live</div>
                    </div>
                  </div>
                  <div class="rf-preset-bar">
                    <span class="muted" style="font-size:12px;font-weight:700">Quick Presets:</span>
                    <button type="button" class="btn btn-secondary btn-small" data-sim-preset="high">Elite Competitor</button>
                    <button type="button" class="btn btn-secondary btn-small" data-sim-preset="medium">Steady Student</button>
                    <button type="button" class="btn btn-secondary btn-small" data-sim-preset="low">At-Risk Student</button>
                  </div>

                  <form method="post" id="rf-sim-form">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="simulate_prediction">

                    <div class="rf-sim-group">
                      <div class="rf-sim-group-title">1. Attendance &amp; Consistency <span class="muted">(Rate: <strong id="sim-calc-rate"><?= e($simulationInputs['attendance_rate']) ?>%</strong>)</span></div>
                      <div class="form-grid-2">
                        <div class="field"><label for="sim_attended_sessions">Attended sessions</label><input id="sim_attended_sessions" name="sim_attended_sessions" type="number" min="0" max="1000" value="<?= e($simulationInputs['attended_sessions']) ?>" required></div>
                        <div class="field"><label for="sim_eligible_sessions">Eligible sessions</label><input id="sim_eligible_sessions" name="sim_eligible_sessions" type="number" min="1" max="1000" value="<?= e($simulationInputs['eligible_sessions']) ?>" required></div>
                        <div class="field"><label for="sim_recent_30d_attendance_rate">Recent 30d rate (%)</label><input id="sim_recent_30d_attendance_rate" name="sim_recent_30d_attendance_rate" type="number" step="0.1" min="0" max="100" value="<?= e($simulationInputs['recent_30d_attendance_rate']) ?>" required></div>
                        <div class="field"><label for="sim_max_consecutive_absences">Max consecutive absences</label><input id="sim_max_consecutive_absences" name="sim_max_consecutive_absences" type="number" min="0" max="100" value="<?= e($simulationInputs['max_consecutive_absences']) ?>" required></div>
                      </div>
                    </div>

                    <div class="rf-sim-group">
                      <div class="rf-sim-group-title">2. Competition &amp; 3. Achievements</div>
                      <div class="form-grid-2">
                        <div class="field"><label for="sim_competition_wins">Competition wins (medals)</label><input id="sim_competition_wins" name="sim_competition_wins" type="number" min="0" max="100" value="<?= e($simulationInputs['competition_wins']) ?>" required></div>
                        <div class="field"><label for="sim_competition_losses">Competition losses (no medal)</label><input id="sim_competition_losses" name="sim_competition_losses" type="number" min="0" max="100" value="<?= e($simulationInputs['competition_losses']) ?>" required></div>
                        <div class="field">
                          <label for="sim_competition_outcome">Best competition finish</label>
                          <select id="sim_competition_outcome" name="sim_competition_outcome">
                            <?php foreach (COMPETITION_OUTCOME_LABELS as $outCode => $outLabel): ?>
                              <option value="<?= (int) $outCode ?>"<?= (string) $outCode === (string) $simulationInputs['competition_outcome'] ? ' selected' : '' ?>><?= (int) $outCode ?> · <?= e($outLabel) ?></option>
                            <?php endforeach; ?>
                          </select>
                        </div>
                        <div class="field"><label for="sim_achievement_count">Earned achievements</label><input id="sim_achievement_count" name="sim_achievement_count" type="number" min="0" max="100" value="<?= e($simulationInputs['achievement_count']) ?>" required></div>
                        <div class="field">
                          <label for="sim_achievement_type_code">Highest award tier</label>
                          <select id="sim_achievement_type_code" name="sim_achievement_type_code">
                            <?php foreach (ACHIEVEMENT_TYPE_LABELS as $achCode => $achLabel): ?>
                              <option value="<?= (int) $achCode ?>"<?= (string) $achCode === (string) $simulationInputs['achievement_type_code'] ? ' selected' : '' ?>><?= (int) $achCode ?> · <?= e($achLabel) ?></option>
                            <?php endforeach; ?>
                          </select>
                        </div>
                        <div class="field"><label for="sim_grading_attempts">Belt grading attempts</label><input id="sim_grading_attempts" name="sim_grading_attempts" type="number" min="0" max="30" value="<?= e($simulationInputs['grading_attempts']) ?>" required></div>
                      </div>
                    </div>

                    <div class="rf-sim-group">
                      <div class="rf-sim-group-title">4. ITF Belt Progression &amp; Context</div>
                      <div class="form-grid-2">
                        <div class="field">
                          <label for="sim_previous_belt">Previous belt</label>
                          <select id="sim_previous_belt" name="sim_previous_belt">
                            <option value="">Unassigned (Rank 0)</option>
                            <?php foreach (BELT_LEVELS as $bIdx => $bOpt): ?>
                              <option value="<?= e($bOpt) ?>"<?= $simulationInputs['previous_belt'] === $bOpt ? ' selected' : '' ?>><?= ($bIdx + 1) ?> · <?= e($bOpt) ?></option>
                            <?php endforeach; ?>
                          </select>
                        </div>
                        <div class="field">
                          <label for="sim_current_belt">Current belt</label>
                          <select id="sim_current_belt" name="sim_current_belt">
                            <option value="">Unassigned (Rank 0)</option>
                            <?php foreach (BELT_LEVELS as $bIdx => $bOpt): ?>
                              <option value="<?= e($bOpt) ?>"<?= $simulationInputs['current_belt'] === $bOpt ? ' selected' : '' ?>><?= ($bIdx + 1) ?> · <?= e($bOpt) ?></option>
                            <?php endforeach; ?>
                          </select>
                        </div>
                        <div class="field"><label for="sim_period_length">Period length (days)</label><input id="sim_period_length" name="sim_period_length" type="number" min="1" max="3650" value="<?= e($simulationInputs['period_length']) ?>"></div>
                        <div class="field">
                          <label for="sim_training_type">Training type</label>
                          <select id="sim_training_type" name="sim_training_type">
                            <?php foreach (TRAINING_TYPES as $tOpt): ?>
                              <option value="<?= e($tOpt) ?>"<?= $simulationInputs['training_type'] === $tOpt ? ' selected' : '' ?>><?= e($tOpt) ?></option>
                            <?php endforeach; ?>
                          </select>
                        </div>
                      </div>
                    </div>

                    <button class="btn btn-primary" style="width:100%" type="submit"<?= $modelReady ? '' : ' disabled' ?>>Run 4 Decision Trees + 101-Tree Random Forest</button>
                  </form>
                </div>

                <div class="card">
                  <div class="eyebrow">SIMULATION OUTPUT</div>
                  <div class="card-title">Instant Explainable Evaluation</div>
                  <?php if ($simulationResult): ?>
                    <?php
                      $simClass = strtolower((string) $simulationResult['predicted_level']);
                      $simDet = $simulationResult['details'] ?? rf_build_detailed_evaluation(
                          $simulationResult['normalized_features'] ?? [],
                          (string) $simulationResult['predicted_level'],
                          (float) $simulationResult['vote_share'],
                          $simulationResult['vote_percentages'] ?? [],
                          $simulationResult['specialists'] ?? [],
                          $cohortBenchmarks
                      );
                      $simRiskClass = $simDet['risk_level'] === 'High Risk' ? 'risk-high' : ($simDet['risk_level'] === 'Moderate Risk' ? 'risk-moderate' : 'risk-low');
                    ?>
                    <div class="rf-sim-output section-gap">
                      <div class="prediction-result-header">
                        <div class="rf-student-title-row">
                          <span class="rf-score-ring rf-ring-<?= e($simClass) ?>"><strong><?= number_format((float) $simDet['performance_score'], 0) ?></strong></span>
                          <div>
                            <span class="prediction-level prediction-level-<?= e($simClass) ?>"><?= e((string) $simDet['predicted_level']) ?> · <?= e((string) $simDet['performance_band']) ?></span>
                            <small style="display:block;margin-top:4px" class="muted">Score: <?= number_format((float) $simDet['performance_score'], 1) ?> / 100</small>
                          </div>
                        </div>
                        <div class="prediction-vote">
                          <strong><?= number_format((float) $simDet['vote_share'], 1) ?>%</strong>
                          <small><?= e((string) $simDet['certainty_label']) ?></small>
                        </div>
                      </div>

                      <div class="rf-readiness-strip">
                        <span class="rf-meta-pill <?= e($simRiskClass) ?>"><?= e((string) $simDet['risk_level']) ?></span>
                        <span class="rf-meta-pill rf-pill-neutral">Grading: <?= e((string) $simDet['grading_readiness']) ?></span>
                        <span class="rf-meta-pill rf-pill-neutral">Comp: <?= e((string) $simDet['competition_readiness']) ?></span>
                      </div>

                      <div class="rf-vote-breakdown">
                        <?php foreach (['High', 'Medium', 'Low'] as $lvl): ?>
                          <?php $vPct = (float) ($simDet['vote_percentages'][$lvl] ?? 0); ?>
                          <div class="rf-vote-row">
                            <span><?= e($lvl) ?></span>
                            <div class="importance-bar"><span class="rf-bar-<?= strtolower($lvl) ?>" style="width:<?= min(100, max(0, $vPct)) ?>%"></span></div>
                            <strong><?= number_format($vPct, 1) ?>%</strong>
                          </div>
                        <?php endforeach; ?>
                      </div>

                      <div class="rf-domain-grid rf-domain-grid-2">
                        <?php foreach ($simDet['domains'] as $dInfo): ?>
                          <div class="rf-domain-card">
                            <div class="rf-domain-head"><span><?= e((string) $dInfo['label']) ?></span><strong><?= number_format((float) $dInfo['score'], 0) ?>/100</strong></div>
                            <div class="importance-bar" style="height:6px;margin:4px 0"><span class="rf-bar-<?= $dInfo['status'] === 'Strong' ? 'high' : ($dInfo['status'] === 'Moderate' ? 'medium' : 'low') ?>" style="width:<?= min(100, max(0, (float) $dInfo['score'])) ?>%"></span></div>
                            <div class="rf-domain-metric"><?= e((string) $dInfo['primary_metric']) ?> · DT: <strong><?= e((string) $dInfo['dt_level']) ?></strong></div>
                            <small class="muted"><?= e((string) $dInfo['secondary_detail']) ?></small>
                          </div>
                        <?php endforeach; ?>
                      </div>

                      <div class="rf-explain-box" style="margin-top:10px">
                        <strong>Explainable AI Decision Summary:</strong>
                        <p><?= e((string) $simDet['decision_explanation']) ?></p>
                      </div>

                      <div class="rf-sw-grid" style="margin-top:10px">
                        <div class="rf-sw-col rf-sw-strengths">
                          <strong>Strengths</strong>
                          <ul><?php foreach ($simDet['strengths'] as $st): ?><li><?= e($st) ?></li><?php endforeach; ?></ul>
                        </div>
                        <div class="rf-sw-col rf-sw-gaps">
                          <strong>Areas to Improve</strong>
                          <ul><?php foreach ($simDet['weaknesses'] as $wk): ?><li><?= e($wk) ?></li><?php endforeach; ?></ul>
                        </div>
                      </div>

                      <div class="rf-targets-box" style="margin-top:10px">
                        <strong>Measurable Targets (<?= e((string) $simDet['next_level_goal']) ?>)</strong>
                        <ol><?php foreach ($simDet['improvement_targets'] as $tgt): ?><li><?= e($tgt) ?></li><?php endforeach; ?></ol>
                      </div>
                    </div>
                  <?php else: ?>
                    <div class="empty-state large section-gap">
                      <div class="empty-icon">&#8981;</div>
                      <strong>Ready to test a student profile</strong>
                      <span>Pick a quick preset (Elite / Steady / At-Risk) or enter custom metrics on the left, then click <strong>Run 4 Decision Trees + 101-Tree Random Forest</strong>.</span>
                    </div>
                  <?php endif; ?>
                </div>
              </div>
            </section>

            <!-- TAB 4: TRAINING DATA & COACH ASSESSMENTS -->
            <section class="rf-tab-panel" data-rf-panel="assessments"<?= $resolvedTab === 'assessments' ? '' : ' hidden' ?>>
              <div class="grid grid-2 section-gap">
                <div class="card">
                  <div class="eyebrow">COACH GROUND TRUTH</div>
                  <div class="card-title">Record Coach Assessment</div>
                  <p class="muted">Save a verified coach label (Low, Medium, or High). The system automatically snapshots all 4 domains over the chosen observation period.</p>
                  <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="save_assessment">
                    <div class="field"><label for="student_id">Student</label><select id="student_id" name="student_id" required><option value="">Select student</option><?php foreach ($students as $student): ?><option value="<?= (int) $student['id'] ?>"><?= e($student['full_name'] . ' (' . $student['student_code'] . ')') ?></option><?php endforeach; ?></select></div>
                    <div class="form-grid-2">
                      <div class="field"><label for="assessed_on">Assessment date</label><input id="assessed_on" name="assessed_on" type="date" value="<?= e(date('Y-m-d')) ?>" required></div>
                      <div class="field">
                        <label for="assess_period_days">Observation period</label>
                        <select id="assess_period_days" name="period_days">
                          <option value="30">Last 30 days</option>
                          <option value="90">Last 90 days</option>
                          <option value="180">Last 180 days</option>
                          <option value="365" selected>Last 365 days (Annual)</option>
                          <option value="0">Full enrollment history</option>
                        </select>
                      </div>
                    </div>
                    <div class="field"><label for="actual_level">Coach-assessed level</label><select id="actual_level" name="actual_level" required><option value="">Select outcome</option><?php foreach (PREDICTION_LEVELS as $level): ?><option value="<?= e($level) ?>"><?= e($level) ?></option><?php endforeach; ?></select></div>
                    <button class="btn btn-primary" type="submit">Save Coach Assessment</button>
                  </form>
                </div>

                <div class="card">
                  <div class="eyebrow">TRAINING BALANCE</div>
                  <div class="card-title">Class Distribution &amp; Rubric Sync</div>
                  <p class="muted">A balanced dataset (at least <?= MIN_SAMPLES_PER_LEVEL ?> examples each of Low, Medium, High) keeps the 4 Decision Trees + 101-tree Random Forest unbiased.</p>
                  <?php
                    $aDenom = max(1, $assessmentTotal);
                    $aHighPct = round(($assessmentCounts['High'] / $aDenom) * 100, 1);
                    $aMedPct = round(($assessmentCounts['Medium'] / $aDenom) * 100, 1);
                    $aLowPct = round(($assessmentCounts['Low'] / $aDenom) * 100, 1);
                  ?>
                  <div class="rf-vote-breakdown">
                    <div class="rf-vote-row"><span>High</span><div class="importance-bar"><span class="rf-bar-high" style="width:<?= $aHighPct ?>%"></span></div><strong><?= $assessmentCounts['High'] ?></strong></div>
                    <div class="rf-vote-row"><span>Medium</span><div class="importance-bar"><span class="rf-bar-medium" style="width:<?= $aMedPct ?>%"></span></div><strong><?= $assessmentCounts['Medium'] ?></strong></div>
                    <div class="rf-vote-row"><span>Low</span><div class="importance-bar"><span class="rf-bar-low" style="width:<?= $aLowPct ?>%"></span></div><strong><?= $assessmentCounts['Low'] ?></strong></div>
                  </div>
                  <hr style="margin:14px 0;border:0;border-top:1px solid var(--border)">
                  <form method="post" onsubmit="return confirm('Recalculate and upsert starter rubric assessments for all active students using the selected period?');">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="bootstrap_rubric_assessments">
                    <div class="field">
                      <label for="sync_period_days">Rubric sync window</label>
                      <select id="sync_period_days" name="period_days">
                        <option value="365"<?= $selectedPeriodDays === 365 ? ' selected' : '' ?>>Last 365 days (Annual — includes PITC 2026)</option>
                        <option value="180"<?= $selectedPeriodDays === 180 ? ' selected' : '' ?>>Last 180 days</option>
                        <option value="90"<?= $selectedPeriodDays === 90 ? ' selected' : '' ?>>Last 90 days</option>
                        <option value="0"<?= $selectedPeriodDays === 0 ? ' selected' : '' ?>>Full enrollment history</option>
                      </select>
                    </div>
                    <button class="btn btn-secondary" type="submit">Sync / Refresh All Starter Assessments</button>
                  </form>
                </div>
              </div>

              <?php if ($assessmentRecords): ?>
                <div class="card section-gap">
                  <div class="section-head">
                    <div>
                      <div class="card-title">Recent Coach-Labeled Training Assessments</div>
                      <p class="muted">Showing up to 60 latest rows (<?= $assessmentTotal ?> total in training table). Update or remove any row below.</p>
                    </div>
                    <span class="student-count"><?= $assessmentTotal ?> total</span>
                  </div>
                  <div class="student-table-wrap">
                    <table class="student-table">
                      <thead>
                        <tr><th>Student</th><th>Assessed On</th><th>Attendance</th><th>Comp. W/L</th><th>Achiev.</th><th>Belt</th><th>Label</th><th>Actions</th></tr>
                      </thead>
                      <tbody>
                        <?php foreach ($assessmentRecords as $ar): ?>
                          <?php
                            $arElig = (int) ($ar['eligible_sessions'] ?? 0);
                            $arAtt = (int) ($ar['attended_sessions'] ?? 0);
                            $arOut = [0 => 'None', 1 => 'Lost', 2 => 'Bronze', 3 => 'Silver', 4 => 'Gold'][(int) ($ar['competition_outcome'] ?? 0)] ?? 'None';
                            $arWins = (int) ($ar['competition_wins'] ?? 0);
                            $arLosses = (int) ($ar['competition_losses'] ?? 0);
                            $arAch = ACHIEVEMENT_TYPE_LABELS[(int) ($ar['achievement_type_code'] ?? 0)] ?? 'None';
                          ?>
                          <tr>
                            <td><strong><?= e((string) $ar['full_name']) ?></strong><br><small class="muted"><?= e((string) $ar['student_code']) ?></small></td>
                            <td><?= e((string) $ar['assessed_on']) ?></td>
                            <td><?= number_format((float) $ar['attendance_rate'], 1) ?>%<?= $arElig > 0 ? " ({$arAtt}/{$arElig})" : '' ?></td>
                            <td><?= (int) $ar['competition_count'] > 0 ? "{$arWins}W/{$arLosses}L · {$arOut}" : '0' ?></td>
                            <td><?= (int) $ar['achievement_count'] ?> · <?= e($arAch) ?></td>
                            <td>R<?= (int) ($ar['current_belt_rank'] ?? 0) ?> (+<?= (int) ($ar['belt_change'] ?? 0) ?>)</td>
                            <td>
                              <form method="post" class="inline-actions" style="margin-top:0">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="action" value="update_assessment">
                                <input type="hidden" name="assessment_id" value="<?= (int) $ar['id'] ?>">
                                <select name="actual_level" aria-label="Performance label" class="compact-select">
                                  <?php foreach (PREDICTION_LEVELS as $lvl): ?>
                                    <option value="<?= e($lvl) ?>"<?= $ar['actual_level'] === $lvl ? ' selected' : '' ?>><?= e($lvl) ?></option>
                                  <?php endforeach; ?>
                                </select>
                                <button class="btn btn-secondary btn-small" type="submit">Save</button>
                              </form>
                            </td>
                            <td>
                              <form method="post" onsubmit="return confirm('Delete this coach assessment?');">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="action" value="delete_assessment">
                                <input type="hidden" name="assessment_id" value="<?= (int) $ar['id'] ?>">
                                <button class="btn btn-danger btn-small" type="submit">Delete</button>
                              </form>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                </div>
              <?php endif; ?>
            </section>

            <!-- TAB 5: NEXT-SESSION ATTENDANCE FORECAST -->
            <section class="rf-tab-panel" data-rf-panel="attendance"<?= $resolvedTab === 'attendance' ? '' : ' hidden' ?>>
              <div class="grid grid-2 section-gap">
                <div class="card">
                  <div class="eyebrow">ATTENDANCE RANDOM FOREST (61 TREES)</div>
                  <div class="card-title">Forecast Next Training Session</div>
                  <p class="muted">Predicts Present or Absent for a future Thursday, Saturday, or Sunday session using prior attendance rate, 8-session trend, absence streak, and weekday.</p>
                  <p><strong><?= number_format($attendanceHistoryCount) ?></strong> combined historical training records available.</p>
                  <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="generate_attendance_forecast">
                    <div class="field"><label for="forecast_date">Future training date (Thu / Sat / Sun)</label><input id="forecast_date" name="forecast_date" type="date" min="<?= e(next_training_date($attendanceEndDate)) ?>" value="<?= e($attendanceForecastDate) ?>" required></div>
                    <button class="btn btn-primary" type="submit">Generate Attendance Forecast</button>
                  </form>
                </div>

                <div class="card">
                  <div class="eyebrow">CHRONOLOGICAL VALIDATION</div>
                  <div class="card-title">Attendance Forecast Evaluation</div>
                  <?php if ($attendanceForecastAccuracy !== null && $attendanceForecastBaseline !== null): ?>
                    <div class="eval-grid">
                      <div class="eval-box"><span>Validation Accuracy</span><strong><?= number_format($attendanceForecastAccuracy, 1) ?>%</strong></div>
                      <div class="eval-box"><span>Majority Baseline</span><strong><?= number_format($attendanceForecastBaseline, 1) ?>%</strong></div>
                      <div class="eval-box"><span>Expected Turnout</span><strong><?= $attPresentCount ?> / <?= count($attendanceForecastRows) ?></strong></div>
                    </div>
                    <div class="rf-vote-breakdown">
                      <div class="rf-vote-row"><span>Model</span><div class="importance-bar"><span class="rf-bar-high" style="width:<?= min(100, max(0, $attendanceForecastAccuracy)) ?>%"></span></div><strong><?= number_format($attendanceForecastAccuracy, 1) ?>%</strong></div>
                      <div class="rf-vote-row"><span>Baseline</span><div class="importance-bar"><span class="rf-bar-medium" style="width:<?= min(100, max(0, $attendanceForecastBaseline)) ?>%"></span></div><strong><?= number_format($attendanceForecastBaseline, 1) ?>%</strong></div>
                    </div>
                    <p class="muted" style="font-size:12px">Latest forecast date: <strong><?= e((string) $latestAttendanceForecastDate) ?></strong> (<?= number_format($attendanceForecastValidationCount) ?> chronological validation rows).</p>
                  <?php else: ?>
                    <p class="muted">Generate a forecast on the left to view chronological 80/20 validation accuracy vs. majority baseline.</p>
                  <?php endif; ?>
                </div>
              </div>

              <?php if ($attendanceForecastRows): ?>
                <div class="card section-gap">
                  <div class="section-head">
                    <div>
                      <div class="card-title">Attendance Forecast Roster — <?= e((string) $latestAttendanceForecastDate) ?></div>
                      <p class="muted">Predicted Present: <strong><?= $attPresentCount ?></strong> · Predicted Absent: <strong><?= $attAbsentCount ?></strong></p>
                    </div>
                  </div>
                  <div class="rf-filter-toolbar">
                    <input id="att-forecast-search" type="search" placeholder="Search student name or ID..." aria-label="Search attendance forecast">
                    <div class="rf-level-filters" role="group">
                      <button type="button" class="btn btn-secondary btn-small is-active" data-att-filter="all">All (<?= count($attendanceForecastRows) ?>)</button>
                      <button type="button" class="btn btn-secondary btn-small" data-att-filter="present">Present (<?= $attPresentCount ?>)</button>
                      <button type="button" class="btn btn-secondary btn-small" data-att-filter="absent">Absent (<?= $attAbsentCount ?>)</button>
                    </div>
                  </div>
                  <div class="student-table-wrap">
                    <table class="student-table" id="att-forecast-table">
                      <thead>
                        <tr><th>Student Name</th><th>Student ID</th><th>Predicted Status</th><th>Forest Vote Support</th></tr>
                      </thead>
                      <tbody>
                        <?php foreach ($attendanceForecastRows as $forecastRow): ?>
                          <?php $isPres = ($forecastRow['predicted_status'] ?? '') === 'Present'; ?>
                          <tr data-att-status="<?= $isPres ? 'present' : 'absent' ?>" data-att-search="<?= e(strtolower((string) $forecastRow['full_name'] . ' ' . (string) $forecastRow['student_code'])) ?>">
                            <td><strong><?= e((string) $forecastRow['full_name']) ?></strong></td>
                            <td><?= e((string) $forecastRow['student_code']) ?></td>
                            <td><span class="status-pill <?= $isPres ? 'status-active' : 'status-inactive' ?>"><?= e((string) $forecastRow['predicted_status']) ?></span></td>
                            <td><?= number_format((float) $forecastRow['vote_share'], 1) ?>%</td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                  <div class="rf-pagination" id="att-pagination" hidden>
                    <button type="button" class="btn btn-secondary btn-small" id="att-prev">&larr; Previous</button>
                    <span class="muted" id="att-page-info">Page 1 of 1</span>
                    <button type="button" class="btn btn-secondary btn-small" id="att-next">Next &rarr;</button>
                  </div>
                </div>
              <?php endif; ?>
            </section>

            <script>
              document.addEventListener('DOMContentLoaded', () => {
                /* 1. Tab switching with hash sync */
                const tabs = Array.from(document.querySelectorAll('[data-rf-tab]'));
                const panels = Array.from(document.querySelectorAll('[data-rf-panel]'));
                const activateTab = tabName => {
                  if (!panels.some(p => p.dataset.rfPanel === tabName)) return;
                  tabs.forEach(t => {
                    const active = t.dataset.rfTab === tabName;
                    t.classList.toggle('is-active', active);
                    t.setAttribute('aria-selected', String(active));
                  });
                  panels.forEach(p => {
                    p.hidden = p.dataset.rfPanel !== tabName;
                  });
                };
                tabs.forEach(t => {
                  t.addEventListener('click', () => {
                    activateTab(t.dataset.rfTab);
                    if (window.history && window.history.replaceState) {
                      window.history.replaceState(null, '', '#' + t.dataset.rfTab);
                    }
                  });
                });
                const initialHash = window.location.hash.replace('#', '');
                if (initialHash && ['results', 'overview', 'simulator', 'assessments', 'attendance'].includes(initialHash)) {
                  activateTab(initialHash);
                }

                /* 2. Student Results Search, Filter, Sort & Pagination (12 per page) */
                const listEl = document.getElementById('prediction-result-list');
                const searchInput = document.getElementById('prediction-search');
                const sortSelect = document.getElementById('prediction-sort');
                const filterButtons = document.querySelectorAll('[data-level-filter]');
                const pageSummary = document.getElementById('prediction-page-summary');
                const pager = document.getElementById('prediction-pagination');
                const prevBtn = document.getElementById('pred-prev');
                const nextBtn = document.getElementById('pred-next');
                const pageInfo = document.getElementById('pred-page-info');
                const PAGE_SIZE = 12;
                let activeLevel = 'all';
                let currentPage = 1;

                if (listEl) {
                  const allCards = Array.from(listEl.querySelectorAll('.prediction-result'));
                  const renderResults = () => {
                    const query = (searchInput ? searchInput.value : '').trim().toLowerCase();
                    const sortVal = sortSelect ? sortSelect.value : 'score-desc';
                    const matched = allCards.filter(card => {
                      const matchesLevel = activeLevel === 'all'
                        || (activeLevel === 'at-risk' ? card.dataset.risk === 'at-risk' : card.dataset.level === activeLevel);
                      const matchesText = !query || (card.dataset.search || '').includes(query);
                      return matchesLevel && matchesText;
                    });
                    matched.sort((a, b) => {
                      if (sortVal === 'score-desc') return parseFloat(b.dataset.score) - parseFloat(a.dataset.score);
                      if (sortVal === 'score-asc') return parseFloat(a.dataset.score) - parseFloat(b.dataset.score);
                      if (sortVal === 'att-desc') return parseFloat(b.dataset.att) - parseFloat(a.dataset.att);
                      return (a.dataset.name || '').localeCompare(b.dataset.name || '');
                    });
                    const totalPages = Math.max(1, Math.ceil(matched.length / PAGE_SIZE));
                    currentPage = Math.max(1, Math.min(currentPage, totalPages));
                    const start = (currentPage - 1) * PAGE_SIZE;
                    const pageSlice = new Set(matched.slice(start, start + PAGE_SIZE));

                    matched.forEach(card => listEl.appendChild(card));
                    allCards.forEach(card => { card.hidden = !pageSlice.has(card); });

                    if (pageSummary) {
                      pageSummary.textContent = matched.length === 0
                        ? 'No students match your current filter.'
                        : `Showing ${start + 1}–${Math.min(start + PAGE_SIZE, matched.length)} of ${matched.length} matching students.`;
                    }
                    if (pager) {
                      pager.hidden = matched.length <= PAGE_SIZE;
                      if (pageInfo) pageInfo.textContent = `Page ${currentPage} of ${totalPages}`;
                      if (prevBtn) prevBtn.disabled = currentPage <= 1;
                      if (nextBtn) nextBtn.disabled = currentPage >= totalPages;
                    }
                  };
                  if (searchInput) searchInput.addEventListener('input', () => { currentPage = 1; renderResults(); });
                  if (sortSelect) sortSelect.addEventListener('change', () => { currentPage = 1; renderResults(); });
                  filterButtons.forEach(btn => {
                    btn.addEventListener('click', () => {
                      activeLevel = btn.dataset.levelFilter || 'all';
                      currentPage = 1;
                      filterButtons.forEach(b => b.classList.toggle('is-active', b === btn));
                      renderResults();
                    });
                  });
                  if (prevBtn) prevBtn.addEventListener('click', () => { currentPage--; renderResults(); listEl.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
                  if (nextBtn) nextBtn.addEventListener('click', () => { currentPage++; renderResults(); listEl.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
                  renderResults();
                }

                /* 3. Live Predictor presets & attendance rate calculator */
                const simAtt = document.getElementById('sim_attended_sessions');
                const simElig = document.getElementById('sim_eligible_sessions');
                const simRate = document.getElementById('sim-calc-rate');
                const updateSimRate = () => {
                  if (!simAtt || !simElig || !simRate) return;
                  const att = Math.max(0, parseFloat(simAtt.value) || 0);
                  const elig = Math.max(0, parseFloat(simElig.value) || 0);
                  const pct = elig > 0 ? Math.min(100, (att / elig) * 100) : 0;
                  simRate.textContent = pct.toFixed(1) + '%';
                };
                if (simAtt) simAtt.addEventListener('input', updateSimRate);
                if (simElig) simElig.addEventListener('input', updateSimRate);

                const presets = {
                  high: {
                    sim_attended_sessions: 132, sim_eligible_sessions: 144, sim_recent_30d_attendance_rate: 94,
                    sim_max_consecutive_absences: 1, sim_competition_wins: 2, sim_competition_losses: 0,
                    sim_competition_outcome: 4, sim_achievement_count: 3, sim_achievement_type_code: 4,
                    sim_grading_attempts: 2, sim_previous_belt: 'Red Belt (2nd Gup)', sim_current_belt: 'Black Belt (1st Dan)',
                    sim_period_length: 365, sim_training_type: 'Regular'
                  },
                  medium: {
                    sim_attended_sessions: 108, sim_eligible_sessions: 144, sim_recent_30d_attendance_rate: 76,
                    sim_max_consecutive_absences: 2, sim_competition_wins: 0, sim_competition_losses: 1,
                    sim_competition_outcome: 1, sim_achievement_count: 0, sim_achievement_type_code: 0,
                    sim_grading_attempts: 1, sim_previous_belt: 'Green Tip (7th Gup)', sim_current_belt: 'Green Belt (6th Gup)',
                    sim_period_length: 365, sim_training_type: 'Regular'
                  },
                  low: {
                    sim_attended_sessions: 74, sim_eligible_sessions: 144, sim_recent_30d_attendance_rate: 45,
                    sim_max_consecutive_absences: 6, sim_competition_wins: 0, sim_competition_losses: 0,
                    sim_competition_outcome: 0, sim_achievement_count: 0, sim_achievement_type_code: 0,
                    sim_grading_attempts: 0, sim_previous_belt: 'White Belt (10th Gup)', sim_current_belt: 'White Belt (10th Gup)',
                    sim_period_length: 365, sim_training_type: 'Regular'
                  }
                };
                document.querySelectorAll('[data-sim-preset]').forEach(btn => {
                  btn.addEventListener('click', () => {
                    const p = presets[btn.dataset.simPreset];
                    if (!p) return;
                    Object.entries(p).forEach(([id, val]) => {
                      const el = document.getElementById(id);
                      if (el) el.value = String(val);
                    });
                    updateSimRate();
                  });
                });

                /* 4. Attendance Forecast Table Search, Filter & Pagination */
                const attTable = document.getElementById('att-forecast-table');
                const attSearch = document.getElementById('att-forecast-search');
                const attFilterBtns = document.querySelectorAll('[data-att-filter]');
                const attPager = document.getElementById('att-pagination');
                const attPrev = document.getElementById('att-prev');
                const attNext = document.getElementById('att-next');
                const attPageInfo = document.getElementById('att-page-info');
                if (attTable) {
                  const attRows = Array.from(attTable.querySelectorAll('tbody tr'));
                  const ATT_SIZE = 20;
                  let attFilter = 'all';
                  let attPage = 1;
                  const renderAtt = () => {
                    const q = (attSearch ? attSearch.value : '').trim().toLowerCase();
                    const matched = attRows.filter(tr => {
                      const okStatus = attFilter === 'all' || tr.dataset.attStatus === attFilter;
                      const okText = !q || (tr.dataset.attSearch || '').includes(q);
                      return okStatus && okText;
                    });
                    const totalPages = Math.max(1, Math.ceil(matched.length / ATT_SIZE));
                    attPage = Math.max(1, Math.min(attPage, totalPages));
                    const start = (attPage - 1) * ATT_SIZE;
                    const visible = new Set(matched.slice(start, start + ATT_SIZE));
                    attRows.forEach(tr => { tr.hidden = !visible.has(tr); });
                    if (attPager) {
                      attPager.hidden = matched.length <= ATT_SIZE;
                      if (attPageInfo) attPageInfo.textContent = `Page ${attPage} of ${totalPages} (${matched.length} students)`;
                      if (attPrev) attPrev.disabled = attPage <= 1;
                      if (attNext) attNext.disabled = attPage >= totalPages;
                    }
                  };
                  if (attSearch) attSearch.addEventListener('input', () => { attPage = 1; renderAtt(); });
                  attFilterBtns.forEach(btn => {
                    btn.addEventListener('click', () => {
                      attFilter = btn.dataset.attFilter || 'all';
                      attPage = 1;
                      attFilterBtns.forEach(b => b.classList.toggle('is-active', b === btn));
                      renderAtt();
                    });
                  });
                  if (attPrev) attPrev.addEventListener('click', () => { attPage--; renderAtt(); });
                  if (attNext) attNext.addEventListener('click', () => { attPage++; renderAtt(); });
                  renderAtt();
                }
              });
            </script>

          <?php elseif ($type === 'reports'): ?>
            <div class="card section-gap no-print">
              <div class="card-title">Generate academy report</div>
              <p class="muted">Choose a report and student, set a date range when applicable, then preview or download the same results as a PDF.</p>
              <form method="get" class="filter-bar report-filter-bar<?= $reportUsesDateRange ? ' report-filter-bar-dated' : '' ?>" data-live-form>
                <input type="hidden" name="type" value="reports">
                <div class="field">
                  <label for="report_type">Report type</label>
                  <select id="report_type" name="report_type">
                    <option value="attendance_summary"<?= $reportType === 'attendance_summary' ? ' selected' : '' ?>>Attendance Summary</option>
                    <option value="student_roster"<?= $reportType === 'student_roster' ? ' selected' : '' ?>>Student Roster &amp; Belt Progression</option>
                    <option value="competitions_achievements"<?= $reportType === 'competitions_achievements' ? ' selected' : '' ?>>Achievements &amp; Competition Medals</option>
                    <option value="performance_predictions"<?= $reportType === 'performance_predictions' ? ' selected' : '' ?>>Random Forest Performance Report (4 Decision Trees)</option>
                  </select>
                </div>
                <div class="field">
                  <label for="report_student_id">Student</label>
                  <select id="report_student_id" name="student_id">
                    <option value="">All students</option>
                    <?php foreach ($reportStudents as $reportStudent): ?>
                      <option value="<?= (int) $reportStudent['id'] ?>"<?= $reportStudentId === (int) $reportStudent['id'] ? ' selected' : '' ?>><?= e((string) $reportStudent['full_name'] . ' (' . (string) $reportStudent['student_code'] . ')') ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <?php if ($reportUsesDateRange): ?>
                  <div class="field"><label for="from_date">From date</label><input id="from_date" name="from_date" type="date" value="<?= e($reportFrom) ?>" required></div>
                  <div class="field"><label for="to_date">To date</label><input id="to_date" name="to_date" type="date" value="<?= e($reportTo) ?>" required></div>
                <?php endif; ?>
                <p class="muted report-type-help"><?= e($reportTypeHelp) ?></p>
                <div class="report-filter-actions">
                  <button class="btn btn-primary" type="submit">Preview report</button>
                  <button class="btn btn-secondary" type="submit" name="export" value="pdf">Download PDF</button>
                  <?php if ($reportPreview): ?><button class="btn btn-secondary" type="button" onclick="window.print()">Print preview</button><?php endif; ?>
                </div>
              </form>
            </div>

            <?php if ($reportType === 'performance_predictions'): ?>
              <div class="card section-gap">
                <div class="section-head">
                  <div>
                    <div class="eyebrow">COMBINED RANDOM FOREST ENSEMBLE MODEL</div>
                    <div class="card-title">4 Specialist Decision Trees Combined into 101-Tree Random Forest</div>
                    <p class="muted">Each student is first evaluated independently by 4 Decision Trees (Attendance, Competition, Achievement, Belt Progression). Their 4 verdicts feed into the 101-tree Random Forest to produce the final report prediction.</p>
                  </div>
                  <a class="btn btn-secondary btn-small no-print" href="module.php?type=prediction">Train / Update Model</a>
                </div>
                <?php if ($reportModelSummary && !empty($reportModelSummary['specialists'])): ?>
                  <div class="eval-grid eval-grid-4" style="margin-top:12px">
                    <?php foreach (RF_SPECIALIST_DOMAINS as $dKey => $dSpec): ?>
                      <?php $sInfo = $reportModelSummary['specialists'][$dKey] ?? []; ?>
                      <div class="eval-box">
                        <span><?= e($dSpec['label']) ?></span>
                        <strong><?= isset($sInfo['oof_accuracy']) && $sInfo['oof_accuracy'] !== null ? number_format((float) $sInfo['oof_accuracy'], 1) . '%' : '—' ?></strong>
                        <small>OOF Accuracy · Weight <?= number_format((float) ($reportModelSummary['feature_importance'][$dSpec['meta_feature']] ?? 0), 1) ?>%</small>
                      </div>
                    <?php endforeach; ?>
                  </div>
                  <div class="eval-grid" style="margin-top:10px">
                    <div class="eval-box">
                      <span>Combined Random Forest OOB Accuracy</span>
                      <strong><?= $reportModelSummary['oob_accuracy'] !== null ? number_format((float) $reportModelSummary['oob_accuracy'], 1) . '%' : '—' ?></strong>
                      <small><?= (int) ($reportModelSummary['n_estimators'] ?? RF_N_ESTIMATORS) ?> trees · <?= (int) ($reportModelSummary['training_samples'] ?? 0) ?> training samples</small>
                    </div>
                    <div class="eval-box">
                      <span>Combined Macro F1-Score</span>
                      <strong><?= isset($reportModelSummary['macro_f1']) && $reportModelSummary['macro_f1'] !== null ? number_format((float) $reportModelSummary['macro_f1'], 1) . '%' : '—' ?></strong>
                      <small>Balanced Low / Medium / High</small>
                    </div>
                    <div class="eval-box">
                      <span>Optional Context Status</span>
                      <strong><?= !empty($reportModelSummary['active_context_features']) ? e(implode(', ', $reportModelSummary['active_context_features'])) : 'Excluded' ?></strong>
                      <small><?= !empty($reportModelSummary['active_context_features']) ? 'Consistently recorded' : 'Included only when consistently varied' ?></small>
                    </div>
                  </div>
                <?php else: ?>
                  <div class="notice notice-yellow" style="margin-top:12px">
                    Train the 4 Decision Trees + Random Forest model on the <a href="module.php?type=prediction">Performance Prediction</a> page to view model validation metrics and populate student results below.
                  </div>
                <?php endif; ?>
              </div>
            <?php endif; ?>

            <?php if ($reportPreview): ?>
              <?php if ($reportType === 'performance_predictions' && !empty($reportPreview['detailed_profiles']) && count($reportPreview['detailed_profiles']) === 1): ?>
                <?php
                  $repStu = $reportPreview['detailed_profiles'][0]['row'];
                  $repEv = $reportPreview['detailed_profiles'][0]['eval'];
                  $repVp = $repEv['vote_percentages'];
                  $repLvlClass = strtolower((string) $repEv['predicted_level']);
                  $repRiskClass = $repEv['risk_level'] === 'High Risk' ? 'risk-high' : ($repEv['risk_level'] === 'Moderate Risk' ? 'risk-moderate' : 'risk-low');
                  $repGradClass = $repEv['grading_readiness'] === 'Ready for Grading' ? 'risk-low' : ($repEv['grading_readiness'] === 'Conditional' ? 'risk-moderate' : 'risk-high');
                ?>
                <div class="card section-gap">
                  <div class="section-head">
                    <div>
                      <div class="eyebrow">INDIVIDUAL EXECUTIVE PERFORMANCE REPORT</div>
                      <div class="card-title"><?= e((string) $repStu['full_name']) ?> (<?= e((string) $repStu['student_code']) ?>)</div>
                      <p class="muted">
                        Evaluated <?= e((string) $repStu['generated_at']) ?>
                        <?= !empty($repStu['current_belt']) ? ' · Current Belt: ' . e((string) $repStu['current_belt']) : '' ?>
                      </p>
                    </div>
                    <div class="prediction-outcome">
                      <span class="rf-score-badge"><strong><?= number_format((float) $repEv['performance_score'], 1) ?></strong><span>/ 100</span></span>
                      <span class="prediction-level prediction-level-<?= e($repLvlClass) ?>"><?= e((string) $repEv['predicted_level']) ?> · <?= e((string) $repEv['performance_band']) ?></span>
                    </div>
                  </div>

                  <div class="rf-readiness-strip">
                    <span class="rf-meta-pill <?= e($repRiskClass) ?>"><?= e((string) $repEv['risk_level']) ?></span>
                    <span class="rf-meta-pill <?= e($repGradClass) ?>">Grading: <?= e((string) $repEv['grading_readiness']) ?></span>
                    <span class="rf-meta-pill rf-pill-neutral">Competition: <?= e((string) $repEv['competition_readiness']) ?></span>
                    <span class="rf-meta-pill rf-pill-neutral"><?= e((string) $repEv['certainty_label']) ?> (<?= number_format((float) $repEv['vote_share'], 1) ?>%)</span>
                  </div>

                  <div class="rf-prob-strip">
                    <div class="rf-prob-labels">
                      <span>101-Tree Random Forest Probability Split</span>
                      <span>
                        <strong class="txt-high">High <?= number_format((float) $repVp['High'], 1) ?>%</strong> ·
                        <strong class="txt-med">Medium <?= number_format((float) $repVp['Medium'], 1) ?>%</strong> ·
                        <strong class="txt-low">Low <?= number_format((float) $repVp['Low'], 1) ?>%</strong>
                      </span>
                    </div>
                    <div class="rf-stacked-bar">
                      <?php if ((float) $repVp['High'] > 0): ?><span class="rf-bar-high" style="width:<?= (float) $repVp['High'] ?>%"></span><?php endif; ?>
                      <?php if ((float) $repVp['Medium'] > 0): ?><span class="rf-bar-medium" style="width:<?= (float) $repVp['Medium'] ?>%"></span><?php endif; ?>
                      <?php if ((float) $repVp['Low'] > 0): ?><span class="rf-bar-low" style="width:<?= (float) $repVp['Low'] ?>%"></span><?php endif; ?>
                    </div>
                  </div>

                  <div class="rf-domain-grid section-gap">
                    <?php foreach ($repEv['domains'] as $dInfo): ?>
                      <div class="rf-domain-card">
                        <div class="rf-domain-head">
                          <span><?= e((string) $dInfo['label']) ?></span>
                          <strong><?= number_format((float) $dInfo['score'], 0) ?>/100</strong>
                        </div>
                        <div class="importance-bar" style="height:6px;margin:5px 0">
                          <span class="rf-bar-<?= $dInfo['status'] === 'Strong' ? 'high' : ($dInfo['status'] === 'Moderate' ? 'medium' : 'low') ?>" style="width:<?= min(100, max(0, (float) $dInfo['score'])) ?>%"></span>
                        </div>
                        <div class="rf-domain-metric"><?= e((string) $dInfo['primary_metric']) ?> · DT: <strong><?= e((string) $dInfo['dt_level']) ?></strong></div>
                        <small class="muted"><?= e((string) $dInfo['secondary_detail']) ?></small>
                        <?php if (!empty($dInfo['cohort_delta'])): ?>
                          <small class="rf-cohort-delta"><?= e((string) $dInfo['cohort_delta']) ?></small>
                        <?php endif; ?>
                      </div>
                    <?php endforeach; ?>
                  </div>

                  <div class="rf-explain-box section-gap">
                    <strong>Explainable AI Decision Summary:</strong>
                    <p><?= e((string) $repEv['decision_explanation']) ?></p>
                  </div>

                  <div class="rf-readiness-notes">
                    <div><strong>Risk Assessment:</strong> <?= e((string) $repEv['risk_reason']) ?></div>
                    <div><strong>Belt Grading Readiness:</strong> <?= e((string) $repEv['grading_reason']) ?></div>
                    <div><strong>Competition Readiness:</strong> <?= e((string) $repEv['competition_reason']) ?></div>
                  </div>

                  <div class="rf-sw-grid">
                    <div class="rf-sw-col rf-sw-strengths">
                      <strong>Key Strengths</strong>
                      <ul><?php foreach ($repEv['strengths'] as $st): ?><li><?= e($st) ?></li><?php endforeach; ?></ul>
                    </div>
                    <div class="rf-sw-col rf-sw-gaps">
                      <strong>Areas to Improve</strong>
                      <ul><?php foreach ($repEv['weaknesses'] as $wk): ?><li><?= e($wk) ?></li><?php endforeach; ?></ul>
                    </div>
                  </div>

                  <div class="rf-sw-grid">
                    <div class="rf-targets-box">
                      <strong>Measurable Targets (<?= e((string) $repEv['next_level_goal']) ?>)</strong>
                      <ol><?php foreach ($repEv['improvement_targets'] as $tgt): ?><li><?= e($tgt) ?></li><?php endforeach; ?></ol>
                    </div>
                    <div class="rf-coach-box">
                      <strong>Recommended Coach Actions</strong>
                      <ul class="rf-tips"><?php foreach ($repEv['recommendations'] as $tip): ?><li><?= e($tip) ?></li><?php endforeach; ?></ul>
                    </div>
                  </div>
                </div>
              <?php endif; ?>

              <div class="card section-gap">
                <div class="section-head">
                  <div>
                    <div class="card-title"><?= e($reportPreview['title']) ?></div>
                    <p class="muted"><?= e($reportPreview['period']) ?> · <?= count($reportPreview['rows']) ?> row<?= count($reportPreview['rows']) === 1 ? '' : 's' ?></p>
                  </div>
                </div>
                <?php if (!$reportPreview['rows']): ?>
                  <div class="empty-state"><strong>No matching records for this report</strong><span>Try widening the date range or selecting another report type.</span></div>
                <?php else: ?>
                  <div class="student-table-wrap">
                    <table class="student-table">
                      <thead>
                        <tr><?php foreach ($reportPreview['headers'] as $header): ?><th><?= e($header) ?></th><?php endforeach; ?></tr>
                      </thead>
                      <tbody>
                        <?php foreach (array_slice($reportPreview['rows'], 0, 200) as $previewRow): ?>
                          <tr><?php foreach ($previewRow as $cell): ?><td><?= e((string) $cell) ?></td><?php endforeach; ?></tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                  <?php if (count($reportPreview['rows']) > 200): ?>
                    <p class="muted" style="margin-top:10px">Showing the first 200 rows in preview. Download PDF to export all <?= count($reportPreview['rows']) ?> rows.</p>
                  <?php endif; ?>
                <?php endif; ?>
              </div>
            <?php endif; ?>

            <div class="grid grid-2 section-gap no-print">
              <div class="card">
                <div class="card-title">Save report log entry</div>
                <p class="muted">This records the report title and date in history; it does not save a copy of the report data.</p>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                  <div class="field"><label for="name">Report title</label><input id="name" name="name" value="<?= e($reportPreview['title'] ?? '') ?>" required></div>
                  <div class="field"><label for="record_date">Report date</label><input id="record_date" name="record_date" type="date" value="<?= e(date('Y-m-d')) ?>"></div>
                  <button class="btn btn-primary" type="submit">Save report log</button>
                </form>
              </div>
              <div class="card">
                <div class="card-title">Saved report history</div>
                <?php if (!$rows): ?>
                  <div class="empty-state"><strong>No saved report logs yet</strong><span>Save a report entry to keep a record of generated summaries.</span></div>
                <?php else: ?>
                  <div class="student-list">
                    <?php foreach ($rows as $row): ?>
                      <div class="student-row">
                        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px">
                          <div><strong><?= e((string) $row['label']) ?></strong><br><small><?= e((string) ($row['record_date'] ?? '')) ?></small></div>
                          <form method="post" onsubmit="return confirm('Delete this report log entry?');">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="action" value="delete_report">
                            <input type="hidden" name="report_id" value="<?= (int) $row['id'] ?>">
                            <button class="btn btn-danger btn-small" type="submit">Delete</button>
                          </form>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>
            </div>

          <?php else: ?>
            <div class="grid grid-2 section-gap">
              <?php if ($isStaff): ?>
                <div class="card">
                  <div class="card-title"><?= $type === 'competitions' ? 'Add competition event' : 'Add record' ?></div>
                  <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <?php if (in_array($type, ['achievements', 'grading'], true)): ?>
                      <div class="field"><label for="student_id">Student</label><select id="student_id" name="student_id" required><option value="">Select student</option><?php foreach ($students as $student): ?><option value="<?= (int) $student['id'] ?>"><?= e($student['full_name'] . ' (' . $student['student_code'] . ')') ?></option><?php endforeach; ?></select></div>
                    <?php endif; ?>
                    <?php if ($type === 'grading'): ?>
                      <div class="field"><label for="previous_belt">Previous belt (leave blank to use student's current belt)</label><select id="previous_belt" name="previous_belt"><option value="">Auto-detect current belt</option><?php foreach (BELT_LEVELS as $beltLevelOption): ?><option value="<?= e($beltLevelOption) ?>"><?= e($beltLevelOption) ?></option><?php endforeach; ?></select></div>
                      <div class="field"><label for="belt_level">New belt level</label><select id="belt_level" name="belt_level" required><option value="">Select belt level</option><?php foreach (BELT_LEVELS as $beltLevelOption): ?><option value="<?= e($beltLevelOption) ?>"><?= e($beltLevelOption) ?></option><?php endforeach; ?></select></div>
                      <div class="field"><label for="result">Result</label><select id="result" name="result" required><option value="">Select result</option><?php foreach (BELT_GRADING_RESULTS as $gradingResultOption): ?><option value="<?= e($gradingResultOption) ?>"><?= e($gradingResultOption) ?></option><?php endforeach; ?></select></div>
                      <label class="checkbox-row"><input type="checkbox" name="sync_student_belt" value="1" checked> Update student's current belt level when Passed</label>
                    <?php elseif ($type === 'competitions'): ?>
                      <div class="field"><label for="name">Competition name</label><input id="name" name="name" required></div>
                      <div class="field"><label for="location">Location</label><input id="location" name="location"></div>
                    <?php else: ?>
                      <div class="field"><label for="name">Record / Competition name</label><input id="name" name="name" placeholder="e.g. National ITF Championship 2026 - Sparring" required></div>
                      <div class="field">
                        <label for="achievement_type">Achievement / Competition result</label>
                        <select id="achievement_type" name="achievement_type">
                          <?php foreach (ACHIEVEMENT_FORM_TYPES as $achVal => $achLabel): ?>
                            <option value="<?= e($achVal) ?>"><?= e($achLabel) ?></option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                    <?php endif; ?>
                    <?php if ($type === 'competitions'): ?>
                      <div class="form-grid-2">
                        <div class="field"><label for="record_date">Start date</label><input id="record_date" name="record_date" type="date" data-range-start="end_date"></div>
                        <div class="field"><label for="end_date">End date <span class="field-hint">(optional for 1-day)</span></label><input id="end_date" name="end_date" type="date"></div>
                      </div>
                    <?php else: ?>
                      <div class="field"><label for="record_date">Date</label><input id="record_date" name="record_date" type="date"></div>
                    <?php endif; ?>
                    <button class="btn btn-primary" type="submit"><?= $type === 'competitions' ? 'Add event' : 'Save record' ?></button>
                  </form>
                </div>
              <?php endif; ?>
              <div class="card<?= $isStaff ? '' : ' section-gap' ?>">
                <div class="card-title"><?= $isStaff ? 'Saved records' : 'Academy records' ?></div>
                <?php if (!$rows): ?>
                  <div class="empty-state large"><strong>No records yet</strong><span>Records entered by academy staff will appear here.</span></div>
                <?php else: ?>
                  <div class="student-list">
                    <?php foreach ($rows as $row): ?>
                      <div class="student-row">
                        <div>
                          <strong><?= e((string) $row['label']) ?></strong>
                          <?php if ($type === 'competitions'): ?>
                            <?php $compStatus = competition_date_status($row['record_date'] ?? null, $row['end_date'] ?? null); ?>
                            <?php if ($compStatus): ?>
                              <span class="badge-pill <?= e($compStatus['class']) ?>"><?= e($compStatus['label']) ?></span>
                            <?php endif; ?>
                          <?php endif; ?>
                        </div>
                        <small><?= $type === 'competitions' ? e(format_competition_date_range($row['record_date'] ?? null, $row['end_date'] ?? null)) : e((string) ($row['record_date'] ?? '')) ?></small>
                        <?php if ($type === 'competitions' && !empty($competitionResultsByComp[(int) $row['id']])): ?>
                          <?php $crSum = $competitionResultsByComp[(int) $row['id']]; ?>
                          <div class="rf-readiness-strip" style="margin:6px 0 2px">
                            <span class="rf-meta-pill risk-low">Gold: <?= (int) $crSum['Gold'] ?></span>
                            <span class="rf-meta-pill rf-pill-neutral">Silver: <?= (int) $crSum['Silver'] ?></span>
                            <span class="rf-meta-pill risk-moderate">Bronze: <?= (int) $crSum['Bronze'] ?></span>
                            <span class="rf-meta-pill rf-pill-neutral">No Medal: <?= (int) $crSum['losses'] ?></span>
                          </div>
                          <details class="event-editor">
                            <summary>View competition results (<?= (int) $crSum['total'] ?> entries · <?= (int) $crSum['wins'] ?>W / <?= (int) $crSum['losses'] ?>L)</summary>
                            <div class="student-table-wrap" style="margin-top:8px;max-height:300px;overflow:auto">
                              <table class="student-table" style="min-width:520px">
                                <thead>
                                  <tr><th>Day</th><th>Student</th><th>Belt</th><th>Event</th><th>Result</th></tr>
                                </thead>
                                <tbody>
                                  <?php foreach ($crSum['items'] as $ci): ?>
                                    <tr>
                                      <td><?= e((string) $ci['competition_day']) ?></td>
                                      <td><strong><?= e((string) $ci['full_name']) ?></strong> <small class="muted">(<?= e((string) $ci['student_code']) ?>)</small></td>
                                      <td><?= e((string) $ci['belt_grade']) ?></td>
                                      <td><?= e((string) $ci['event_format']) ?> · <?= e((string) $ci['discipline']) ?></td>
                                      <td>
                                        <span class="status-pill <?= $ci['outcome'] === 'Win' ? 'status-active' : 'status-inactive' ?>">
                                          <?= $ci['medal'] !== 'None' ? e((string) $ci['medal']) : 'Lost (No Medal)' ?>
                                        </span>
                                      </td>
                                    </tr>
                                  <?php endforeach; ?>
                                </tbody>
                              </table>
                            </div>
                          </details>
                        <?php endif; ?>
                        <?php if ($isStaff && $type === 'competitions'): ?>
                          <details class="event-editor">
                            <summary>Edit or delete event</summary>
                            <form method="post">
                              <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                              <input type="hidden" name="action" value="update_competition">
                              <input type="hidden" name="event_id" value="<?= (int) $row['id'] ?>">
                              <div class="field"><label for="event-name-<?= (int) $row['id'] ?>">Competition name</label><input id="event-name-<?= (int) $row['id'] ?>" name="name" value="<?= e((string) $row['name']) ?>" required></div>
                              <div class="field"><label for="event-location-<?= (int) $row['id'] ?>">Location</label><input id="event-location-<?= (int) $row['id'] ?>" name="location" value="<?= e((string) ($row['location'] ?? '')) ?>"></div>
                              <div class="form-grid-2">
                                <div class="field"><label for="event-date-<?= (int) $row['id'] ?>">Start date</label><input id="event-date-<?= (int) $row['id'] ?>" name="record_date" type="date" value="<?= e((string) ($row['record_date'] ?? '')) ?>" data-range-start="event-end-date-<?= (int) $row['id'] ?>"></div>
                                <div class="field"><label for="event-end-date-<?= (int) $row['id'] ?>">End date <span class="field-hint">(optional)</span></label><input id="event-end-date-<?= (int) $row['id'] ?>" name="end_date" type="date" value="<?= e((string) ($row['end_date'] ?? '')) ?>" min="<?= e((string) ($row['record_date'] ?? '')) ?>"></div>
                              </div>
                              <button class="btn btn-secondary btn-small" type="submit">Update event</button>
                            </form>
                            <form method="post" onsubmit="return confirm('Delete this competition event?');">
                              <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                              <input type="hidden" name="action" value="delete_competition">
                              <input type="hidden" name="event_id" value="<?= (int) $row['id'] ?>">
                              <button class="btn btn-danger btn-small" type="submit">Delete event</button>
                            </form>
                          </details>
                        <?php elseif ($isStaff && $type === 'achievements'): ?>
                          <details class="event-editor">
                            <summary>Edit or delete achievement</summary>
                            <form method="post">
                              <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                              <input type="hidden" name="action" value="update_achievement">
                              <input type="hidden" name="record_id" value="<?= (int) $row['id'] ?>">
                              <div class="field"><label for="ach-name-<?= (int) $row['id'] ?>">Record name</label><input id="ach-name-<?= (int) $row['id'] ?>" name="name" value="<?= e((string) $row['title']) ?>" required></div>
                              <div class="field">
                                <label for="ach-type-<?= (int) $row['id'] ?>">Achievement type</label>
                                <select id="ach-type-<?= (int) $row['id'] ?>" name="achievement_type">
                                  <?php foreach (ACHIEVEMENT_FORM_TYPES as $achOpt => $achOptLabel): ?>
                                    <option value="<?= e($achOpt) ?>"<?= $row['achievement_type'] === $achOpt ? ' selected' : '' ?>><?= e($achOptLabel) ?></option>
                                  <?php endforeach; ?>
                                </select>
                              </div>
                              <div class="field"><label for="ach-date-<?= (int) $row['id'] ?>">Date</label><input id="ach-date-<?= (int) $row['id'] ?>" name="record_date" type="date" value="<?= e((string) ($row['record_date'] ?? '')) ?>"></div>
                              <button class="btn btn-secondary btn-small" type="submit">Update achievement</button>
                            </form>
                            <form method="post" onsubmit="return confirm('Delete this achievement?');">
                              <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                              <input type="hidden" name="action" value="delete_achievement">
                              <input type="hidden" name="record_id" value="<?= (int) $row['id'] ?>">
                              <button class="btn btn-danger btn-small" type="submit">Delete achievement</button>
                            </form>
                          </details>
                        <?php elseif ($isStaff && $type === 'grading'): ?>
                          <details class="event-editor">
                            <summary>Edit or delete grading</summary>
                            <form method="post">
                              <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                              <input type="hidden" name="action" value="update_grading">
                              <input type="hidden" name="record_id" value="<?= (int) $row['id'] ?>">
                              <div class="field">
                                <label for="grad-prev-belt-<?= (int) $row['id'] ?>">Previous belt</label>
                                <select id="grad-prev-belt-<?= (int) $row['id'] ?>" name="previous_belt">
                                  <option value="">None / Unspecified</option>
                                  <?php foreach (BELT_LEVELS as $beltOpt): ?>
                                    <option value="<?= e($beltOpt) ?>"<?= ((string) ($row['previous_belt'] ?? '')) === $beltOpt ? ' selected' : '' ?>><?= e($beltOpt) ?></option>
                                  <?php endforeach; ?>
                                </select>
                              </div>
                              <div class="field">
                                <label for="grad-belt-<?= (int) $row['id'] ?>">New belt level</label>
                                <select id="grad-belt-<?= (int) $row['id'] ?>" name="belt_level" required>
                                  <?php foreach (BELT_LEVELS as $beltOpt): ?>
                                    <option value="<?= e($beltOpt) ?>"<?= $row['belt_level'] === $beltOpt ? ' selected' : '' ?>><?= e($beltOpt) ?></option>
                                  <?php endforeach; ?>
                                </select>
                              </div>
                              <div class="field">
                                <label for="grad-res-<?= (int) $row['id'] ?>">Result</label>
                                <select id="grad-res-<?= (int) $row['id'] ?>" name="result" required>
                                  <?php foreach (BELT_GRADING_RESULTS as $resOpt): ?>
                                    <option value="<?= e($resOpt) ?>"<?= $row['result'] === $resOpt ? ' selected' : '' ?>><?= e($resOpt) ?></option>
                                  <?php endforeach; ?>
                                </select>
                              </div>
                              <div class="field"><label for="grad-date-<?= (int) $row['id'] ?>">Date</label><input id="grad-date-<?= (int) $row['id'] ?>" name="record_date" type="date" value="<?= e((string) ($row['record_date'] ?? '')) ?>"></div>
                              <button class="btn btn-secondary btn-small" type="submit">Update grading</button>
                            </form>
                            <form method="post" onsubmit="return confirm('Delete this belt grading record?');">
                              <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                              <input type="hidden" name="action" value="delete_grading">
                              <input type="hidden" name="record_id" value="<?= (int) $row['id'] ?>">
                              <button class="btn btn-danger btn-small" type="submit">Delete grading</button>
                            </form>
                          </details>
                        <?php endif; ?>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </section>
    </main>
  </div>
  <script>
    window.TAEKWONDO_GOOGLE_MAPS_API_KEY = <?= json_encode(google_maps_api_key(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    document.addEventListener('DOMContentLoaded', () => {
      document.querySelectorAll('input[data-range-start]').forEach(startInput => {
        const endInput = document.getElementById(startInput.dataset.rangeStart);
        if (!endInput) return;
        const syncRange = () => {
          if (startInput.value) {
            endInput.min = startInput.value;
            if (endInput.value && endInput.value < startInput.value) {
              endInput.value = startInput.value;
            }
          } else {
            endInput.removeAttribute('min');
          }
        };
        startInput.addEventListener('change', syncRange);
        syncRange();
      });
    });
  </script>
  <script src="app.js"></script>
</body>
</html>
