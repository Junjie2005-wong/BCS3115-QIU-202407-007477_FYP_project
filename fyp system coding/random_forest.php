<?php
declare(strict_types=1);

/**
 * Taekwondo-Specific Stacked Decision Tree + Random Forest Classifier Engine
 * for the ITF Taekwondo Student Management System.
 *
 * Provides:
 *  1. Stacked Performance Classifier (Low / Medium / High) — Model Version 3:
 *     - Stage 1: Four Domain Specialist CART Decision Trees (Gini impurity):
 *         1) Attendance Decision Tree:
 *              attended_sessions, eligible_sessions, attendance_rate,
 *              recent_30d_attendance_rate, max_consecutive_absences
 *              (+ optional context period_length, training_type_code when consistently recorded)
 *         2) Competition Decision Tree:
 *              competition_count, competition_wins, competition_losses,
 *              competition_win_rate, competition_outcome, competition_result_score
 *         3) Achievement Decision Tree:
 *              achievement_count, achievement_type_code,
 *              gold_count, silver_count, bronze_count, general_achievement_count
 *         4) Belt Progression Decision Tree:
 *              current_belt_rank, previous_belt_rank, belt_change,
 *              belt_progression, grading_attempts, grading_pass_rate
 *     - Stage 2: 101-tree Random Forest trained on leak-free Stratified 5-Fold
 *       Out-of-Fold (OOF) expected scores (0.00-2.00) from the 4 specialist
 *       Decision Trees (+ active context features).
 *     - True Out-of-Bag (OOB) evaluation, Confusion Matrix, Per-Class
 *       Precision / Recall / F1-Score, Macro F1, Specialist OOF Accuracies,
 *       and Gini Feature Importance.
 *     - Portable JSON model export/import compatible with train_random_forest.py (scikit-learn).
 *  2. 61-tree Random Forest Classifier for Next-Session Attendance Forecasting (Present / Absent).
 */

const RF_MODEL_VERSION = 3;
const RF_PERFORMANCE_LEVELS = ['Low', 'Medium', 'High'];
const RF_LEVEL_TO_INT = ['Low' => 0, 'Medium' => 1, 'High' => 2];

const RF_SPECIALIST_DOMAINS = [
    'attendance' => [
        'label' => 'Attendance Decision Tree',
        'meta_feature' => 'attendance_dt',
        'features' => [
            'attended_sessions',
            'eligible_sessions',
            'attendance_rate',
            'recent_30d_attendance_rate',
            'max_consecutive_absences',
        ],
    ],
    'competition' => [
        'label' => 'Competition Decision Tree',
        'meta_feature' => 'competition_dt',
        'features' => [
            'competition_count',
            'competition_wins',
            'competition_losses',
            'competition_win_rate',
            'competition_outcome',
            'competition_result_score',
        ],
    ],
    'achievement' => [
        'label' => 'Achievement Decision Tree',
        'meta_feature' => 'achievement_dt',
        'features' => [
            'achievement_count',
            'achievement_type_code',
            'gold_count',
            'silver_count',
            'bronze_count',
            'general_achievement_count',
        ],
    ],
    'belt' => [
        'label' => 'Belt Progression Decision Tree',
        'meta_feature' => 'belt_dt',
        'features' => [
            'current_belt_rank',
            'previous_belt_rank',
            'belt_change',
            'belt_progression',
            'grading_attempts',
            'grading_pass_rate',
        ],
    ],
];

const RF_CONTEXT_FEATURES = [
    'period_length',
    'training_type_code',
];

const RF_PERFORMANCE_FEATURES = [
    'attended_sessions',
    'eligible_sessions',
    'attendance_rate',
    'recent_30d_attendance_rate',
    'max_consecutive_absences',
    'competition_count',
    'competition_wins',
    'competition_losses',
    'competition_win_rate',
    'competition_outcome',
    'competition_result_score',
    'achievement_count',
    'achievement_type_code',
    'gold_count',
    'silver_count',
    'bronze_count',
    'general_achievement_count',
    'current_belt_rank',
    'previous_belt_rank',
    'belt_change',
    'belt_progression',
    'grading_attempts',
    'grading_pass_rate',
];

const RF_FEATURE_LABELS = [
    'attendance_dt' => 'Attendance Decision Tree',
    'competition_dt' => 'Competition Decision Tree',
    'achievement_dt' => 'Achievement Decision Tree',
    'belt_dt' => 'Belt Progression Decision Tree',
    'attended_sessions' => 'Attended Sessions',
    'eligible_sessions' => 'Eligible Sessions',
    'attendance_rate' => 'Training Attendance Rate (%)',
    'recent_30d_attendance_rate' => 'Recent 30-Day Attendance (%)',
    'max_consecutive_absences' => 'Max Consecutive Absences',
    'competition_count' => 'Competitions Attended',
    'competition_wins' => 'Competition Podium Wins',
    'competition_losses' => 'Competition Losses (No Medal)',
    'competition_win_rate' => 'Competition Podium Rate (%)',
    'competition_outcome' => 'Best Competition Outcome (0-4)',
    'competition_result_score' => 'Competition Medal Points',
    'achievement_count' => 'Earned Achievements',
    'achievement_type_code' => 'Highest Achievement Tier',
    'gold_count' => 'Gold Medals',
    'silver_count' => 'Silver Medals',
    'bronze_count' => 'Bronze Medals',
    'general_achievement_count' => 'General Achievements',
    'current_belt_rank' => 'Current Belt (ITF Ordinal)',
    'previous_belt_rank' => 'Previous Belt (ITF Ordinal)',
    'belt_change' => 'Belt Promotion Steps',
    'belt_progression' => 'Passed Belt Gradings',
    'grading_attempts' => 'Grading Attempts',
    'grading_pass_rate' => 'Grading Pass Rate (%)',
    'period_length' => 'Period Length (Days)',
    'training_type_code' => 'Training Type',
];

const RF_MIN_TRAINING_SAMPLES = 30;
const RF_MIN_SAMPLES_PER_LEVEL = 5;
const RF_N_ESTIMATORS = 101;
const RF_MAX_DEPTH = 8;
const RF_SPECIALIST_MAX_DEPTH = 5;
const RF_MIN_SAMPLES_SPLIT = 4;
const RF_MIN_SAMPLES_LEAF = 2;
const RF_CONTEXT_MIN_COVERAGE = 0.90;

const RF_ATTENDANCE_LEVELS = ['Absent', 'Present'];
const RF_ATTENDANCE_MIN_HISTORY = 8;
const RF_ATTENDANCE_MAX_TRAINING_ROWS = 2500;
const RF_ATTENDANCE_MAX_VALIDATION_ROWS = 5000;

function rf_model_file_path(): string
{
    return __DIR__ . DIRECTORY_SEPARATOR . 'models' . DIRECTORY_SEPARATOR . 'performance_rf_model.json';
}

function rf_calculate_attendance_rate(float $attendedSessions, float $eligibleSessions): float
{
    if ($eligibleSessions <= 0.0) {
        return 0.0;
    }
    $clampedAttended = max(0.0, min($attendedSessions, $eligibleSessions));
    return round(($clampedAttended / $eligibleSessions) * 100.0, 2);
}

function rf_normalize_feature_vector(array $raw): array
{
    // 1. Attendance
    $attended = max(0.0, (float) ($raw['attended_sessions'] ?? 0));
    $eligible = max(0.0, (float) ($raw['eligible_sessions'] ?? 0));
    if ($eligible > 0.0) {
        $attendanceRate = rf_calculate_attendance_rate($attended, $eligible);
    } else {
        $attendanceRate = round(max(0.0, min(100.0, (float) ($raw['attendance_rate'] ?? 0))), 2);
    }
    $recent30dRate = isset($raw['recent_30d_attendance_rate']) && is_numeric($raw['recent_30d_attendance_rate'])
        ? round(max(0.0, min(100.0, (float) $raw['recent_30d_attendance_rate'])), 2)
        : $attendanceRate;
    $maxConsecAbsences = max(0, (int) ($raw['max_consecutive_absences'] ?? 0));

    // 2. Achievement & Medals (used cleanly across Competition & Achievement)
    $goldCount = max(0, (int) ($raw['gold_count'] ?? 0));
    $silverCount = max(0, (int) ($raw['silver_count'] ?? 0));
    $bronzeCount = max(0, (int) ($raw['bronze_count'] ?? 0));
    $medalCount = $goldCount + $silverCount + $bronzeCount;
    $generalAchCount = isset($raw['general_achievement_count']) && is_numeric($raw['general_achievement_count'])
        ? max(0, (int) $raw['general_achievement_count'])
        : max(0, (int) ($raw['achievement_count'] ?? $medalCount) - $medalCount);
    $achievementCount = isset($raw['achievement_count']) && is_numeric($raw['achievement_count'])
        ? max($medalCount, (int) $raw['achievement_count'])
        : ($medalCount + $generalAchCount);

    if (isset($raw['achievement_type_code']) && is_numeric($raw['achievement_type_code'])) {
        $achievementTypeCode = max(0, min(4, (int) $raw['achievement_type_code']));
    } elseif ($goldCount > 0) {
        $achievementTypeCode = 4;
    } elseif ($silverCount > 0) {
        $achievementTypeCode = 3;
    } elseif ($bronzeCount > 0) {
        $achievementTypeCode = 2;
    } elseif ($achievementCount > 0) {
        $achievementTypeCode = 1;
    } else {
        $achievementTypeCode = 0;
    }

    // 3. Competition (explicitly includes wins & losses / participated without medal)
    $competitionWins = isset($raw['competition_wins']) && is_numeric($raw['competition_wins'])
        ? max(0, (int) $raw['competition_wins'])
        : $medalCount;
    $competitionLosses = isset($raw['competition_losses']) && is_numeric($raw['competition_losses'])
        ? max(0, (int) $raw['competition_losses'])
        : max(0, (int) ($raw['competition_count'] ?? 0) - $competitionWins);
    $competitionCount = max(
        (int) ($raw['competition_count'] ?? 0),
        $competitionWins + $competitionLosses
    );
    if ($competitionCount > ($competitionWins + $competitionLosses)) {
        $competitionLosses = $competitionCount - $competitionWins;
    }
    $competitionWinRate = $competitionCount > 0
        ? round(($competitionWins / $competitionCount) * 100.0, 2)
        : 0.0;
    $competitionResultScore = isset($raw['competition_result_score']) && is_numeric($raw['competition_result_score'])
        ? max(0, (int) $raw['competition_result_score'])
        : (($goldCount * 3) + ($silverCount * 2) + ($bronzeCount * 1));

    if (isset($raw['competition_outcome']) && is_numeric($raw['competition_outcome'])) {
        $competitionOutcome = max(0, min(4, (int) $raw['competition_outcome']));
        if ($competitionOutcome === 0 && $competitionCount > 0) {
            $competitionOutcome = 1;
        }
    } elseif ($goldCount > 0 || $competitionResultScore >= 3) {
        $competitionOutcome = 4;
    } elseif ($silverCount > 0 || $competitionResultScore === 2) {
        $competitionOutcome = 3;
    } elseif ($bronzeCount > 0 || $competitionResultScore === 1) {
        $competitionOutcome = 2;
    } elseif ($competitionCount > 0) {
        $competitionOutcome = 1;
    } else {
        $competitionOutcome = 0;
    }

    // 4. Belt Progression (ITF 19-rank ordinal + grading pass rate)
    if (isset($raw['current_belt_rank']) && is_numeric($raw['current_belt_rank'])) {
        $currentBeltRank = max(0, min(19, (int) $raw['current_belt_rank']));
    } elseif (!empty($raw['current_belt']) && function_exists('belt_level_to_rank')) {
        $currentBeltRank = belt_level_to_rank((string) $raw['current_belt']);
    } else {
        $currentBeltRank = 0;
    }

    if (isset($raw['previous_belt_rank']) && is_numeric($raw['previous_belt_rank'])) {
        $previousBeltRank = max(0, min(19, (int) $raw['previous_belt_rank']));
    } elseif (!empty($raw['previous_belt']) && function_exists('belt_level_to_rank')) {
        $previousBeltRank = belt_level_to_rank((string) $raw['previous_belt']);
    } else {
        $previousBeltRank = max(0, $currentBeltRank - max(0, (int) ($raw['belt_progression'] ?? 0)));
    }

    if (isset($raw['belt_change']) && is_numeric($raw['belt_change'])) {
        $beltChange = max(0, (int) $raw['belt_change']);
    } else {
        $beltChange = max(0, $currentBeltRank - $previousBeltRank);
        if ($beltChange === 0 && (int) ($raw['belt_progression'] ?? 0) > 0 && $currentBeltRank === 0) {
            $beltChange = (int) $raw['belt_progression'];
        }
    }

    $beltProgression = isset($raw['belt_progression']) && is_numeric($raw['belt_progression'])
        ? max(0, (int) $raw['belt_progression'])
        : $beltChange;
    $gradingAttempts = isset($raw['grading_attempts']) && is_numeric($raw['grading_attempts'])
        ? max($beltProgression, (int) $raw['grading_attempts'])
        : $beltProgression;
    $gradingPassRate = $gradingAttempts > 0
        ? round(($beltProgression / $gradingAttempts) * 100.0, 2)
        : 0.0;

    // 5. Optional Context
    $periodLength = null;
    if (isset($raw['period_length']) && $raw['period_length'] !== '' && is_numeric($raw['period_length']) && (float) $raw['period_length'] > 0) {
        $periodLength = (float) ((int) $raw['period_length']);
    }

    $trainingTypeCode = null;
    if (isset($raw['training_type_code']) && $raw['training_type_code'] !== '' && is_numeric($raw['training_type_code'])) {
        $trainingTypeCode = (float) max(0, min(2, (int) $raw['training_type_code']));
    } elseif (!empty($raw['training_type']) && function_exists('training_type_to_code')) {
        $code = training_type_to_code((string) $raw['training_type']);
        $trainingTypeCode = $code !== null ? (float) $code : null;
    }

    return [
        'attended_sessions' => $attended,
        'eligible_sessions' => $eligible,
        'attendance_rate' => $attendanceRate,
        'recent_30d_attendance_rate' => $recent30dRate,
        'max_consecutive_absences' => (float) $maxConsecAbsences,
        'competition_count' => (float) $competitionCount,
        'competition_wins' => (float) $competitionWins,
        'competition_losses' => (float) $competitionLosses,
        'competition_win_rate' => $competitionWinRate,
        'competition_outcome' => (float) $competitionOutcome,
        'competition_result_score' => (float) $competitionResultScore,
        'achievement_count' => (float) $achievementCount,
        'achievement_type_code' => (float) $achievementTypeCode,
        'gold_count' => (float) $goldCount,
        'silver_count' => (float) $silverCount,
        'bronze_count' => (float) $bronzeCount,
        'general_achievement_count' => (float) $generalAchCount,
        'current_belt_rank' => (float) $currentBeltRank,
        'previous_belt_rank' => (float) $previousBeltRank,
        'belt_change' => (float) $beltChange,
        'belt_progression' => (float) $beltProgression,
        'grading_attempts' => (float) $gradingAttempts,
        'grading_pass_rate' => $gradingPassRate,
        'period_length' => $periodLength,
        'training_type_code' => $trainingTypeCode,
    ];
}

/**
 * Context features (period_length, training_type_code) are included ONLY when
 * recorded consistently (>= 90% coverage) and showing more than one distinct value.
 */
function rf_select_consistent_context_features(array $trainingRows): array
{
    $total = count($trainingRows);
    if ($total === 0) {
        return [];
    }
    $active = [];
    foreach (RF_CONTEXT_FEATURES as $ctxFeature) {
        $presentValues = [];
        foreach ($trainingRows as $row) {
            $val = $row['features'][$ctxFeature] ?? null;
            if ($val !== null && is_numeric($val)) {
                $presentValues[] = (float) $val;
            }
        }
        $coverage = count($presentValues) / $total;
        $distinctCount = count(array_unique($presentValues, SORT_REGULAR));
        if ($coverage >= RF_CONTEXT_MIN_COVERAGE && $distinctCount >= 2) {
            $active[] = $ctxFeature;
        }
    }
    return $active;
}

function rf_gini_impurity(array $rows, array $classes): float
{
    $total = count($rows);
    if ($total === 0) {
        return 0.0;
    }
    $counts = array_fill_keys($classes, 0);
    foreach ($rows as $row) {
        $counts[$row['label']]++;
    }
    $impurity = 1.0;
    foreach ($counts as $count) {
        $p = $count / $total;
        $impurity -= $p * $p;
    }
    return $impurity;
}

function rf_majority_leaf(array $rows, array $classes): array
{
    $counts = array_fill_keys($classes, 0);
    foreach ($rows as $row) {
        $counts[$row['label']]++;
    }
    arsort($counts);
    return ['counts' => $counts];
}

function rf_build_tree(
    array $rows,
    array $featureNames,
    array $classes,
    int $depth,
    int $maxDepth,
    int $minSamplesSplit,
    int $minSamplesLeaf,
    int $maxFeatures,
    array &$featureGains
): array {
    $leaf = rf_majority_leaf($rows, $classes);
    $rowCount = count($rows);
    $parentImpurity = rf_gini_impurity($rows, $classes);

    if ($depth >= $maxDepth || $rowCount < $minSamplesSplit || $parentImpurity <= 0.0) {
        return $leaf;
    }

    $candidateFeatures = $featureNames;
    if ($maxFeatures < count($featureNames)) {
        shuffle($candidateFeatures);
        $candidateFeatures = array_slice($candidateFeatures, 0, max(1, $maxFeatures));
    }

    $bestScore = $parentImpurity;
    $bestSplit = null;

    foreach ($candidateFeatures as $feature) {
        $values = [];
        foreach ($rows as $row) {
            $values[] = (float) ($row['features'][$feature] ?? 0.0);
        }
        $values = array_values(array_unique($values));
        sort($values, SORT_NUMERIC);
        $valueCount = count($values);
        if ($valueCount < 2) {
            continue;
        }

        // Cap candidate split points for speed on high-cardinality continuous features
        $indexes = range(0, $valueCount - 2);
        if (count($indexes) > 24) {
            $step = (count($indexes) - 1) / 23;
            $sampled = [];
            for ($i = 0; $i < 24; $i++) {
                $sampled[] = (int) round($i * $step);
            }
            $indexes = array_values(array_unique($sampled));
        }

        foreach ($indexes as $index) {
            $threshold = ($values[$index] + $values[$index + 1]) / 2.0;
            $left = [];
            $right = [];
            foreach ($rows as $row) {
                if ((float) ($row['features'][$feature] ?? 0.0) <= $threshold) {
                    $left[] = $row;
                } else {
                    $right[] = $row;
                }
            }
            if (count($left) < $minSamplesLeaf || count($right) < $minSamplesLeaf) {
                continue;
            }
            $score = (
                count($left) * rf_gini_impurity($left, $classes)
                + count($right) * rf_gini_impurity($right, $classes)
            ) / $rowCount;

            if ($score < $bestScore) {
                $bestScore = $score;
                $bestSplit = [$feature, $threshold, $left, $right];
            }
        }
    }

    if ($bestSplit === null) {
        return $leaf;
    }

    [$feature, $threshold, $left, $right] = $bestSplit;
    $impurityDecrease = max(0.0, ($parentImpurity - $bestScore) * $rowCount);
    $featureGains[$feature] = ($featureGains[$feature] ?? 0.0) + $impurityDecrease;

    return [
        'feature' => $feature,
        'threshold' => round((float) $threshold, 6),
        'left' => rf_build_tree(
            $left,
            $featureNames,
            $classes,
            $depth + 1,
            $maxDepth,
            $minSamplesSplit,
            $minSamplesLeaf,
            $maxFeatures,
            $featureGains
        ),
        'right' => rf_build_tree(
            $right,
            $featureNames,
            $classes,
            $depth + 1,
            $maxDepth,
            $minSamplesSplit,
            $minSamplesLeaf,
            $maxFeatures,
            $featureGains
        ),
    ];
}

function rf_classify_tree_detail(array $tree, array $features): array
{
    while (isset($tree['feature'])) {
        $value = (float) ($features[$tree['feature']] ?? 0.0);
        $tree = $value <= (float) $tree['threshold'] ? $tree['left'] : $tree['right'];
    }
    if (isset($tree['label'])) {
        $label = (string) $tree['label'];
        return [
            'label' => $label,
            'confidence' => 100.0,
            'expected_score' => (float) (RF_LEVEL_TO_INT[$label] ?? 0),
            'counts' => [$label => 1],
        ];
    }
    $counts = $tree['counts'];
    $total = max(1e-9, (float) array_sum($counts));
    $sorted = $counts;
    arsort($sorted);
    $label = (string) array_key_first($sorted);
    $expectedScore = (
        ((float) ($counts['Low'] ?? 0) * 0.0)
        + ((float) ($counts['Medium'] ?? 0) * 1.0)
        + ((float) ($counts['High'] ?? 0) * 2.0)
    ) / $total;

    return [
        'label' => $label,
        'confidence' => round(((float) $sorted[$label] / $total) * 100.0, 1),
        'expected_score' => round($expectedScore, 4),
        'counts' => $counts,
    ];
}

function rf_classify_tree(array $tree, array $features): string
{
    return rf_classify_tree_detail($tree, $features)['label'];
}

function rf_stratified_fold_assignments(array $trainingRows, int $nFolds = 5): array
{
    $byClass = [];
    foreach ($trainingRows as $idx => $row) {
        $byClass[$row['label']][] = $idx;
    }
    $folds = array_fill(0, count($trainingRows), 0);
    foreach ($byClass as $indices) {
        $k = 0;
        foreach ($indices as $idx) {
            $folds[$idx] = $k % $nFolds;
            $k++;
        }
    }
    return $folds;
}

function rf_compute_classification_metrics(array $confusion, array $classes): array
{
    $perClass = [];
    $totalCorrect = 0;
    $totalSamples = 0;
    $f1Sum = 0.0;
    $f1Count = 0;

    foreach ($classes as $cls) {
        $tp = (int) ($confusion[$cls][$cls] ?? 0);
        $rowSum = 0;
        $colSum = 0;
        foreach ($classes as $other) {
            $rowSum += (int) ($confusion[$cls][$other] ?? 0);
            $colSum += (int) ($confusion[$other][$cls] ?? 0);
        }
        $totalCorrect += $tp;
        $totalSamples += $rowSum;

        $precision = $colSum > 0 ? $tp / $colSum : 0.0;
        $recall = $rowSum > 0 ? $tp / $rowSum : 0.0;
        $f1 = ($precision + $recall) > 0 ? (2.0 * $precision * $recall) / ($precision + $recall) : 0.0;

        $perClass[$cls] = [
            'precision' => round($precision * 100, 1),
            'recall' => round($recall * 100, 1),
            'f1' => round($f1 * 100, 1),
            'support' => $rowSum,
        ];
        if ($rowSum > 0) {
            $f1Sum += $f1;
            $f1Count++;
        }
    }

    return [
        'accuracy' => $totalSamples > 0 ? round(($totalCorrect / $totalSamples) * 100, 2) : null,
        'macro_f1' => $f1Count > 0 ? round(($f1Sum / $f1Count) * 100, 2) : null,
        'evaluated' => $totalSamples,
        'per_class' => $perClass,
    ];
}

function rf_normalize_importance(array $gains): array
{
    $total = array_sum($gains);
    $importance = [];
    foreach ($gains as $name => $gain) {
        $importance[$name] = $total > 0.0 ? round(($gain / $total) * 100.0, 1) : 0.0;
    }
    arsort($importance);
    return $importance;
}

function rf_train_performance_forest(array $assessments, int $nTrees = RF_N_ESTIMATORS): array
{
    $counts = array_fill_keys(RF_PERFORMANCE_LEVELS, 0);
    $trainingRows = [];

    foreach ($assessments as $assessment) {
        $label = (string) ($assessment['label'] ?? '');
        if (!array_key_exists($label, $counts)) {
            throw new InvalidArgumentException('Training assessments contain an invalid performance label.');
        }
        $counts[$label]++;
        $features = rf_normalize_feature_vector($assessment);
        $trainingRows[] = ['features' => $features, 'label' => $label];
    }

    $sampleCount = count($trainingRows);
    if ($sampleCount < RF_MIN_TRAINING_SAMPLES) {
        throw new InvalidArgumentException(
            'At least ' . RF_MIN_TRAINING_SAMPLES . ' coach-labeled assessments are required before training the Random Forest model.'
        );
    }
    foreach ($counts as $level => $count) {
        if ($count < RF_MIN_SAMPLES_PER_LEVEL) {
            throw new InvalidArgumentException(
                'At least ' . RF_MIN_SAMPLES_PER_LEVEL . ' assessments in each performance level are required. Current counts: Low '
                . $counts['Low'] . ', Medium ' . $counts['Medium'] . ', High ' . $counts['High'] . '.'
            );
        }
    }

    mt_srand(crc32(json_encode($trainingRows, JSON_THROW_ON_ERROR)));

    // Context features are included ONLY if consistently recorded across samples
    $activeContext = rf_select_consistent_context_features($trainingRows);
    $contextDefaults = [];
    foreach ($activeContext as $ctxFeat) {
        $vals = [];
        foreach ($trainingRows as $row) {
            if ($row['features'][$ctxFeat] !== null) {
                $vals[] = (float) $row['features'][$ctxFeat];
            }
        }
        sort($vals, SORT_NUMERIC);
        $contextDefaults[$ctxFeat] = $vals ? $vals[(int) floor(count($vals) / 2)] : 0.0;
        foreach ($trainingRows as &$row) {
            if ($row['features'][$ctxFeat] === null) {
                $row['features'][$ctxFeat] = $contextDefaults[$ctxFeat];
            }
        }
        unset($row);
    }

    // Build domain feature lists (context attaches to Attendance specialist & Stage-2 RF)
    $domainFeatureMap = [];
    foreach (RF_SPECIALIST_DOMAINS as $domainKey => $domainSpec) {
        $feats = $domainSpec['features'];
        if ($domainKey === 'attendance' && $activeContext) {
            $feats = array_values(array_merge($feats, $activeContext));
        }
        $domainFeatureMap[$domainKey] = $feats;
    }

    // Stage 1: Leak-free Stratified K-Fold Out-of-Fold (OOF) expected scores (0.00-2.00)
    // from the 4 Taekwondo Specialist Decision Trees
    $minClassCount = min($counts);
    $nFolds = max(2, min(5, $minClassCount));
    $foldIds = rf_stratified_fold_assignments($trainingRows, $nFolds);

    $metaRows = [];
    for ($i = 0; $i < $sampleCount; $i++) {
        $metaFeatures = [];
        foreach ($activeContext as $ctxFeat) {
            $metaFeatures[$ctxFeat] = (float) $trainingRows[$i]['features'][$ctxFeat];
        }
        $metaRows[$i] = [
            'features' => $metaFeatures,
            'label' => $trainingRows[$i]['label'],
        ];
    }

    $specialistOofConfusion = [];
    foreach (RF_SPECIALIST_DOMAINS as $domainKey => $_spec) {
        $specialistOofConfusion[$domainKey] = [];
        foreach (RF_PERFORMANCE_LEVELS as $actual) {
            $specialistOofConfusion[$domainKey][$actual] = array_fill_keys(RF_PERFORMANCE_LEVELS, 0);
        }
    }

    for ($fold = 0; $fold < $nFolds; $fold++) {
        $foldTrain = [];
        $foldValIndices = [];
        for ($i = 0; $i < $sampleCount; $i++) {
            if ($foldIds[$i] === $fold) {
                $foldValIndices[] = $i;
            } else {
                $foldTrain[] = $trainingRows[$i];
            }
        }

        foreach (RF_SPECIALIST_DOMAINS as $domainKey => $domainSpec) {
            $dFeats = $domainFeatureMap[$domainKey];
            $dummyGains = array_fill_keys($dFeats, 0.0);
            $foldTree = rf_build_tree(
                $foldTrain,
                $dFeats,
                RF_PERFORMANCE_LEVELS,
                0,
                RF_SPECIALIST_MAX_DEPTH,
                RF_MIN_SAMPLES_SPLIT,
                RF_MIN_SAMPLES_LEAF,
                count($dFeats),
                $dummyGains
            );
            $metaName = $domainSpec['meta_feature'];
            foreach ($foldValIndices as $idx) {
                $detail = rf_classify_tree_detail($foldTree, $trainingRows[$idx]['features']);
                $metaRows[$idx]['features'][$metaName] = (float) $detail['expected_score'];
                $specialistOofConfusion[$domainKey][$trainingRows[$idx]['label']][$detail['label']]++;
            }
        }
    }

    // Train final 4 production Specialist Decision Trees on full training set
    $specialists = [];
    foreach (RF_SPECIALIST_DOMAINS as $domainKey => $domainSpec) {
        $dFeats = $domainFeatureMap[$domainKey];
        $dGains = array_fill_keys($dFeats, 0.0);
        $fullTree = rf_build_tree(
            $trainingRows,
            $dFeats,
            RF_PERFORMANCE_LEVELS,
            0,
            RF_SPECIALIST_MAX_DEPTH,
            RF_MIN_SAMPLES_SPLIT,
            RF_MIN_SAMPLES_LEAF,
            count($dFeats),
            $dGains
        );
        $oofMetrics = rf_compute_classification_metrics($specialistOofConfusion[$domainKey], RF_PERFORMANCE_LEVELS);
        $specialists[$domainKey] = [
            'label' => $domainSpec['label'],
            'meta_feature' => $domainSpec['meta_feature'],
            'features' => $dFeats,
            'max_depth' => RF_SPECIALIST_MAX_DEPTH,
            'oof_accuracy' => $oofMetrics['accuracy'],
            'oof_macro_f1' => $oofMetrics['macro_f1'],
            'feature_importance' => rf_normalize_importance($dGains),
            'tree' => $fullTree,
        ];
    }

    // Stage 2: Train 101-tree Random Forest on OOF Specialist Decision Tree scores (+ active context)
    $metaFeatureNames = array_map(
        static fn(array $spec): string => $spec['meta_feature'],
        array_values(RF_SPECIALIST_DOMAINS)
    );
    foreach ($activeContext as $ctxFeat) {
        $metaFeatureNames[] = $ctxFeat;
    }

    $trees = [];
    $featureGains = array_fill_keys($metaFeatureNames, 0.0);
    $oobVotes = array_fill(0, $sampleCount, array_fill_keys(RF_PERFORMANCE_LEVELS, 0));
    $maxFeatures = max(2, (int) floor(sqrt(count($metaFeatureNames))));

    for ($treeIndex = 0; $treeIndex < $nTrees; $treeIndex++) {
        $bootstrap = [];
        $inBag = [];
        for ($sampleIndex = 0; $sampleIndex < $sampleCount; $sampleIndex++) {
            $picked = mt_rand(0, $sampleCount - 1);
            $bootstrap[] = $metaRows[$picked];
            $inBag[$picked] = true;
        }

        $tree = rf_build_tree(
            $bootstrap,
            $metaFeatureNames,
            RF_PERFORMANCE_LEVELS,
            0,
            RF_MAX_DEPTH,
            RF_MIN_SAMPLES_SPLIT,
            RF_MIN_SAMPLES_LEAF,
            $maxFeatures,
            $featureGains
        );
        $trees[] = $tree;

        // True Out-of-Bag (OOB) evaluation: only score rows never seen by this tree
        for ($rowIndex = 0; $rowIndex < $sampleCount; $rowIndex++) {
            if (!isset($inBag[$rowIndex])) {
                $predictedLabel = rf_classify_tree($tree, $metaRows[$rowIndex]['features']);
                $oobVotes[$rowIndex][$predictedLabel]++;
            }
        }
    }

    $confusion = [];
    foreach (RF_PERFORMANCE_LEVELS as $actual) {
        $confusion[$actual] = array_fill_keys(RF_PERFORMANCE_LEVELS, 0);
    }
    for ($rowIndex = 0; $rowIndex < $sampleCount; $rowIndex++) {
        $votes = $oobVotes[$rowIndex];
        if (array_sum($votes) === 0) {
            continue;
        }
        arsort($votes);
        $predicted = (string) array_key_first($votes);
        $actual = $metaRows[$rowIndex]['label'];
        $confusion[$actual][$predicted]++;
    }

    $metrics = rf_compute_classification_metrics($confusion, RF_PERFORMANCE_LEVELS);
    $featureImportance = rf_normalize_importance($featureGains);

    return [
        'version' => RF_MODEL_VERSION,
        'architecture' => 'taekwondo-stacked-4dt-random-forest',
        'engine' => 'php-taekwondo-stacked-rf',
        'n_estimators' => $nTrees,
        'max_depth' => RF_MAX_DEPTH,
        'specialist_max_depth' => RF_SPECIALIST_MAX_DEPTH,
        'max_features' => $maxFeatures,
        'features' => RF_PERFORMANCE_FEATURES,
        'meta_features' => $metaFeatureNames,
        'active_context_features' => $activeContext,
        'context_defaults' => $contextDefaults,
        'classes' => RF_PERFORMANCE_LEVELS,
        'specialists' => $specialists,
        'trees' => $trees,
        'training_samples' => $sampleCount,
        'class_counts' => $counts,
        'oob_accuracy' => $metrics['accuracy'],
        'oob_evaluated' => $metrics['evaluated'],
        'macro_f1' => $metrics['macro_f1'],
        'per_class' => $metrics['per_class'],
        'confusion' => $confusion,
        'feature_importance' => $featureImportance,
        'trained_at' => gmdate('c'),
    ];
}

function rf_predict_performance(array $model, array $rawFeatures): array
{
    $trees = $model['trees'] ?? [];
    if (!$trees) {
        throw new InvalidArgumentException('Trained Random Forest model contains no trees.');
    }

    $normalized = rf_normalize_feature_vector($rawFeatures);
    $activeContext = is_array($model['active_context_features'] ?? null) ? $model['active_context_features'] : [];
    $contextDefaults = is_array($model['context_defaults'] ?? null) ? $model['context_defaults'] : [];
    foreach ($activeContext as $ctxFeat) {
        if (!isset($normalized[$ctxFeat]) || $normalized[$ctxFeat] === null) {
            $normalized[$ctxFeat] = (float) ($contextDefaults[$ctxFeat] ?? 0.0);
        }
    }

    $specialistOutputs = [];
    if (!empty($model['specialists']) && is_array($model['specialists'])) {
        $rfInput = [];
        $useExpectedScore = (int) ($model['version'] ?? 2) >= 3;
        foreach (RF_SPECIALIST_DOMAINS as $domainKey => $domainSpec) {
            $specModel = $model['specialists'][$domainKey] ?? null;
            if (!$specModel || empty($specModel['tree'])) {
                throw new InvalidArgumentException('Trained stacked model is missing specialist tree: ' . $domainKey);
            }
            $detail = rf_classify_tree_detail($specModel['tree'], $normalized);
            $predLevel = $detail['label'];
            $metaName = (string) ($specModel['meta_feature'] ?? $domainSpec['meta_feature']);
            $rfInput[$metaName] = $useExpectedScore
                ? (float) $detail['expected_score']
                : (float) (RF_LEVEL_TO_INT[$predLevel] ?? 0);
            $specialistOutputs[$domainKey] = [
                'label' => $domainSpec['label'],
                'predicted_level' => $predLevel,
                'confidence' => $detail['confidence'],
                'expected_score' => $detail['expected_score'],
            ];
        }
        foreach ($activeContext as $ctxFeat) {
            $rfInput[$ctxFeat] = (float) ($normalized[$ctxFeat] ?? 0.0);
        }
    } else {
        // Legacy flat-model compatibility
        $rfInput = $normalized;
    }

    $votes = array_fill_keys(RF_PERFORMANCE_LEVELS, 0);
    foreach ($trees as $tree) {
        $predicted = rf_classify_tree($tree, $rfInput);
        if (isset($votes[$predicted])) {
            $votes[$predicted]++;
        }
    }

    $totalTrees = max(1, count($trees));
    $votePercentages = [];
    foreach (RF_PERFORMANCE_LEVELS as $level) {
        $votePercentages[$level] = round(($votes[$level] / $totalTrees) * 100, 1);
    }

    $sortedVotes = $votes;
    arsort($sortedVotes);
    $level = (string) array_key_first($sortedVotes);
    $voteShare = round(($votes[$level] / $totalTrees) * 100, 2);

    $details = rf_build_detailed_evaluation(
        $rawFeatures,
        $level,
        $voteShare,
        $votePercentages,
        $specialistOutputs,
        null
    );

    return [
        'predicted_level' => $level,
        'vote_share' => $voteShare,
        'votes' => $votes,
        'vote_percentages' => $votePercentages,
        'specialists' => $specialistOutputs,
        'normalized_features' => $normalized,
        'recommendations' => $details['recommendations'],
        'details' => $details,
    ];
}

/**
 * Compute transparent 0-100 diagnostic scores for all 4 Taekwondo domains
 * plus an overall weighted domain score.
 */
function rf_compute_domain_scores(array $rawFeatures): array
{
    $f = rf_normalize_feature_vector($rawFeatures);

    // 1. Attendance & Discipline (0-100): overall rate + recent 30d momentum - streak penalty
    $attBase = min(100.0, max(0.0, (float) $f['attendance_rate']));
    $attRecent = min(100.0, max(0.0, (float) $f['recent_30d_attendance_rate']));
    $streakPenalty = min(14.0, max(0.0, ((float) $f['max_consecutive_absences'] - 3.0) * 2.5));
    $attendanceScore = round(max(0.0, min(100.0, ($attBase * 0.72) + ($attRecent * 0.28) - $streakPenalty)), 1);

    // 2. Competition Performance (0-100): participation + best outcome + win rate + medal points
    $hasComp = $f['competition_count'] > 0;
    $competitionScore = $hasComp
        ? round(min(100.0, ($f['competition_count'] * 10.0) + ($f['competition_outcome'] * 14.0) + ($f['competition_win_rate'] * 0.28) + ($f['competition_result_score'] * 2.0)), 1)
        : 0.0;

    // 3. Achievements & Recognition (0-100): earned awards + highest tier + medal volume
    $hasAch = $f['achievement_count'] > 0;
    $achievementScore = $hasAch
        ? round(min(100.0, ($f['achievement_count'] * 14.0) + ($f['achievement_type_code'] * 15.0) + ($f['gold_count'] * 8.0) + ($f['silver_count'] * 5.0) + ($f['bronze_count'] * 3.0)), 1)
        : 0.0;

    // 4. Belt Progression & Technical Mastery (0-100): verified ITF belt maturity + promotions + grading pass rate
    $hasBeltActivity = ($f['belt_change'] > 0 || $f['grading_attempts'] > 0);
    $hasBelt = ($f['current_belt_rank'] > 0 || $hasBeltActivity);
    if ($hasBelt) {
        $rankBase = $f['current_belt_rank'] > 0 ? min(70.0, 28.0 + ($f['current_belt_rank'] * 3.8)) : 0.0;
        $promoBonus = ($f['belt_change'] * 18.0) + ($f['grading_attempts'] > 0 ? ($f['grading_pass_rate'] * 0.25) : 0.0);
        $beltScore = round(min(100.0, $rankBase + $promoBonus), 1);
    } else {
        $beltScore = 0.0;
    }

    // Adaptive composite so every active domain contributes fairly without penalizing ungraded juniors
    $totalWeight = 0.55;
    $weightedSum = $attendanceScore * 0.55;
    if ($hasBelt) {
        $beltWeight = $hasBeltActivity ? 0.22 : 0.15;
        $weightedSum += $beltScore * $beltWeight;
        $totalWeight += $beltWeight;
    }
    if ($hasComp) {
        $weightedSum += $competitionScore * 0.15;
        $totalWeight += 0.15;
    }
    if ($hasAch) {
        $weightedSum += $achievementScore * 0.15;
        $totalWeight += 0.15;
    }
    $domainComposite = $totalWeight > 0.0 ? ($weightedSum / $totalWeight) : $attendanceScore;
    $multiDomainBonus = ($hasComp ? 3.5 : 0.0) + ($hasAch ? 3.5 : 0.0) + ($f['belt_change'] > 0 ? 4.0 : 0.0);
    $compositeScore = round(min(100.0, max(0.0, $domainComposite + $multiDomainBonus)), 1);

    return [
        'attendance' => $attendanceScore,
        'competition' => $competitionScore,
        'achievement' => $achievementScore,
        'belt' => $beltScore,
        'composite' => $compositeScore,
    ];
}

/**
 * Compute academy-wide averages and readiness/risk summaries across a batch of
 * student prediction rows so every individual result can show cohort benchmarks.
 */
function rf_compute_cohort_benchmarks(array $predictionRows): array
{
    $n = count($predictionRows);
    if ($n === 0) {
        return [
            'count' => 0,
            'avg_attendance_rate' => 0.0,
            'avg_recent_30d' => 0.0,
            'avg_competition_count' => 0.0,
            'avg_win_rate' => 0.0,
            'avg_achievement_count' => 0.0,
            'avg_belt_rank' => 0.0,
            'avg_belt_change' => 0.0,
            'avg_performance_score' => 0.0,
            'high_count' => 0,
            'medium_count' => 0,
            'low_count' => 0,
            'grading_ready_count' => 0,
            'competition_ready_count' => 0,
            'high_risk_count' => 0,
            'moderate_risk_count' => 0,
            'low_risk_count' => 0,
        ];
    }

    $sumAtt = 0.0;
    $sumRecent = 0.0;
    $sumComp = 0.0;
    $sumWinRate = 0.0;
    $compStudents = 0;
    $sumAch = 0.0;
    $sumBeltRank = 0.0;
    $sumBeltChg = 0.0;
    $sumScore = 0.0;
    $counts = [
        'high_count' => 0,
        'medium_count' => 0,
        'low_count' => 0,
        'grading_ready_count' => 0,
        'competition_ready_count' => 0,
        'high_risk_count' => 0,
        'moderate_risk_count' => 0,
        'low_risk_count' => 0,
    ];

    foreach ($predictionRows as $row) {
        $att = (float) ($row['attendance_rate'] ?? 0);
        $recent = isset($row['recent_30d_attendance_rate']) && (float) $row['recent_30d_attendance_rate'] > 0
            ? (float) $row['recent_30d_attendance_rate']
            : $att;
        $compCnt = (int) ($row['competition_count'] ?? 0);
        $sumAtt += $att;
        $sumRecent += $recent;
        $sumComp += $compCnt;
        if ($compCnt > 0) {
            $sumWinRate += (float) ($row['competition_win_rate'] ?? 0);
            $compStudents++;
        }
        $sumAch += (int) ($row['achievement_count'] ?? 0);
        $sumBeltRank += (int) ($row['current_belt_rank'] ?? 0);
        $sumBeltChg += (int) ($row['belt_change'] ?? 0);

        $lvl = (string) ($row['predicted_level'] ?? 'Medium');
        if ($lvl === 'High') {
            $counts['high_count']++;
        } elseif ($lvl === 'Low') {
            $counts['low_count']++;
        } else {
            $counts['medium_count']++;
        }

        $quickEval = rf_build_detailed_evaluation(
            $row,
            $lvl,
            (float) ($row['vote_share'] ?? 0),
            rf_extract_row_vote_percentages($row),
            rf_extract_row_specialists($row),
            null
        );
        $sumScore += $quickEval['performance_score'];
        if ($quickEval['grading_readiness'] === 'Ready for Grading') {
            $counts['grading_ready_count']++;
        }
        if ($quickEval['competition_readiness'] === 'Tournament Ready') {
            $counts['competition_ready_count']++;
        }
        if ($quickEval['risk_level'] === 'High Risk') {
            $counts['high_risk_count']++;
        } elseif ($quickEval['risk_level'] === 'Moderate Risk') {
            $counts['moderate_risk_count']++;
        } else {
            $counts['low_risk_count']++;
        }
    }

    return array_merge([
        'count' => $n,
        'avg_attendance_rate' => round($sumAtt / $n, 1),
        'avg_recent_30d' => round($sumRecent / $n, 1),
        'avg_competition_count' => round($sumComp / $n, 1),
        'avg_win_rate' => $compStudents > 0 ? round($sumWinRate / $compStudents, 1) : 0.0,
        'avg_achievement_count' => round($sumAch / $n, 1),
        'avg_belt_rank' => round($sumBeltRank / $n, 1),
        'avg_belt_change' => round($sumBeltChg / $n, 2),
        'avg_performance_score' => round($sumScore / $n, 1),
    ], $counts);
}

function rf_extract_row_vote_percentages(array $row): array
{
    if (
        isset($row['vote_high_pct'], $row['vote_medium_pct'], $row['vote_low_pct'])
        && $row['vote_high_pct'] !== null
        && $row['vote_medium_pct'] !== null
        && $row['vote_low_pct'] !== null
    ) {
        return [
            'High' => round((float) $row['vote_high_pct'], 1),
            'Medium' => round((float) $row['vote_medium_pct'], 1),
            'Low' => round((float) $row['vote_low_pct'], 1),
        ];
    }
    return [];
}

function rf_extract_row_specialists(array $row): array
{
    $specs = [];
    $map = [
        'attendance' => 'attendance_dt_level',
        'competition' => 'competition_dt_level',
        'achievement' => 'achievement_dt_level',
        'belt' => 'belt_dt_level',
    ];
    foreach ($map as $domainKey => $col) {
        if (!empty($row[$col])) {
            $specs[$domainKey] = [
                'label' => RF_SPECIALIST_DOMAINS[$domainKey]['label'],
                'predicted_level' => (string) $row[$col],
            ];
        }
    }
    return $specs;
}

/**
 * Build a complete, explainable Taekwondo student performance evaluation
 * going far beyond a bare Low/Medium/High label:
 *   - 0-100 Composite Performance Index & Band
 *   - Full 3-Class Random Forest Vote Distribution & Consensus Certainty
 *   - 4-Domain Diagnostic Scores (0-100), Statuses, Evidence & Cohort Deltas
 *   - Plain-English Explainable AI Decision Summary
 *   - Risk / Retention Alert Status
 *   - Belt Grading Readiness & Competition Readiness Assessments
 *   - Quantified Key Strengths, Limiting Weaknesses, Measurable Next-Level Targets & Coach Plan
 */
function rf_build_detailed_evaluation(
    array $rawFeatures,
    string $predictedLevel,
    float $voteShare,
    array $votePercentages = [],
    array $specialistOutputs = [],
    ?array $cohortBenchmarks = null
): array {
    $f = rf_normalize_feature_vector($rawFeatures);
    $domainScores = rf_compute_domain_scores($rawFeatures);

    // Ensure 3-class vote percentages always sum cleanly to ~100%
    $votesExact = isset($votePercentages['High'], $votePercentages['Medium'], $votePercentages['Low']);
    if (!$votesExact) {
        $primary = max(34.0, min(100.0, round($voteShare, 1)));
        $remainder = round(max(0.0, 100.0 - $primary), 1);
        if ($predictedLevel === 'High') {
            $votePercentages = [
                'High' => $primary,
                'Medium' => round($remainder * 0.78, 1),
                'Low' => round($remainder * 0.22, 1),
            ];
        } elseif ($predictedLevel === 'Low') {
            $votePercentages = [
                'High' => round($remainder * 0.20, 1),
                'Medium' => round($remainder * 0.80, 1),
                'Low' => $primary,
            ];
        } else {
            $highBias = $domainScores['composite'] >= 58.0 ? 0.62 : 0.38;
            $votePercentages = [
                'High' => round($remainder * $highBias, 1),
                'Medium' => $primary,
                'Low' => round($remainder * (1.0 - $highBias), 1),
            ];
        }
    }

    // Blend Random Forest expected probability score (0-100) with 4-domain score (0-100)
    $rfExpectedPct = (($votePercentages['High'] ?? 0.0) * 1.0) + (($votePercentages['Medium'] ?? 0.0) * 0.5);
    $performanceScore = round(
        min(100.0, max(0.0, ($domainScores['composite'] * 0.55) + ($rfExpectedPct * 0.45))),
        1
    );
    if (isset($rawFeatures['performance_score']) && is_numeric($rawFeatures['performance_score']) && (float) $rawFeatures['performance_score'] > 0) {
        $performanceScore = round((float) $rawFeatures['performance_score'], 1);
    }

    if ($performanceScore >= 80.0) {
        $performanceBand = 'Elite / Distinction';
    } elseif ($performanceScore >= 65.0) {
        $performanceBand = 'Proficient / Strong';
    } elseif ($performanceScore >= 48.0) {
        $performanceBand = 'Developing / Steady';
    } elseif ($performanceScore >= 32.0) {
        $performanceBand = 'Foundational';
    } else {
        $performanceBand = 'At-Risk / Intervention Needed';
    }

    // Tree consensus certainty
    if ($voteShare >= 75.0) {
        $certaintyLabel = 'High Consensus';
        $certaintyNote = 'Strong agreement across the 101-tree Random Forest ensemble.';
    } elseif ($voteShare >= 55.0) {
        $certaintyLabel = 'Moderate Consensus';
        $certaintyNote = 'Majority forest agreement with mixed secondary indicators.';
    } else {
        $certaintyLabel = 'Borderline (Coach Review)';
        $certaintyNote = 'Split decision across trees; student sits near a tier boundary.';
    }

    // Extract clean values for diagnostics
    $attRate = (float) $f['attendance_rate'];
    $recent30d = (float) $f['recent_30d_attendance_rate'];
    $maxAbs = (int) $f['max_consecutive_absences'];
    $attended = (int) $f['attended_sessions'];
    $eligible = (int) $f['eligible_sessions'];
    $compCount = (int) $f['competition_count'];
    $compWins = (int) $f['competition_wins'];
    $compLosses = (int) $f['competition_losses'];
    $compWinRate = (float) $f['competition_win_rate'];
    $compOutcome = (int) $f['competition_outcome'];
    $medalPts = (int) $f['competition_result_score'];
    $achCount = (int) $f['achievement_count'];
    $achTypeCode = (int) $f['achievement_type_code'];
    $goldCnt = (int) $f['gold_count'];
    $silverCnt = (int) $f['silver_count'];
    $bronzeCnt = (int) $f['bronze_count'];
    $genAchCnt = (int) $f['general_achievement_count'];
    $currRank = (int) $f['current_belt_rank'];
    $prevRank = (int) $f['previous_belt_rank'];
    $beltChange = (int) $f['belt_change'];
    $gradingAttempts = (int) $f['grading_attempts'];
    $gradingPassRate = (float) $f['grading_pass_rate'];
    $currBeltLabel = trim((string) ($rawFeatures['current_belt'] ?? ''));
    $prevBeltLabel = trim((string) ($rawFeatures['previous_belt'] ?? ''));

    // Momentum trend
    $trendDiff = round($recent30d - $attRate, 1);
    if ($trendDiff >= 8.0) {
        $momentum = 'Improving (+' . number_format($trendDiff, 1) . '% in last 30d)';
    } elseif ($trendDiff <= -10.0) {
        $momentum = 'Declining (' . number_format($trendDiff, 1) . '% in last 30d)';
    } else {
        $momentum = 'Stable (30d: ' . number_format($recent30d, 1) . '%)';
    }

    // Risk & retention status
    if ($predictedLevel === 'Low' || $attRate < 45.0 || $maxAbs >= 6) {
        $riskLevel = 'High Risk';
        $riskReason = $attRate < 45.0
            ? 'Critical attendance drop (' . number_format($attRate, 1) . '%) signals potential dropout or disengagement.'
            : ($maxAbs >= 6
                ? "Extended {$maxAbs}-session consecutive absence streak requires coach check-in."
                : 'Overall performance falls in the Low tier and requires structured coaching support.');
    } elseif ($trendDiff <= -12.0 || $maxAbs >= 4 || ($gradingAttempts > 0 && $gradingPassRate < 60.0) || $predictedLevel === 'Medium' && $attRate < 65.0) {
        $riskLevel = 'Moderate Risk';
        $riskReason = $trendDiff <= -12.0
            ? 'Recent 30-day attendance fell to ' . number_format($recent30d, 1) . '% compared to ' . number_format($attRate, 1) . '% overall.'
            : ($maxAbs >= 4
                ? "Recent {$maxAbs}-session absence streak should be monitored."
                : 'Attendance or grading consistency needs reinforcement to prevent slippage.');
    } else {
        $riskLevel = 'Low Risk';
        $riskReason = 'Consistent dojang engagement and steady progression across tracked domains.';
    }

    // Belt Grading Readiness
    if ($attRate >= 75.0 && $maxAbs <= 3 && ($gradingAttempts === 0 || $gradingPassRate >= 75.0)) {
        $gradingReadiness = 'Ready for Grading';
        $gradingReason = 'Attendance (' . number_format($attRate, 1) . '%) and consistency meet next ITF belt grading eligibility.';
    } elseif ($attRate >= 58.0) {
        $gradingReadiness = 'Conditional';
        $gradingReason = 'Close to grading threshold; raise attendance to 75%+ and complete pattern (tul) syllabus review.';
    } else {
        $gradingReadiness = 'Not Ready Yet';
        $gradingReason = 'Attendance (' . number_format($attRate, 1) . '%) is below the 75% dojang minimum for belt promotion.';
    }

    // Competition Readiness
    if ($attRate >= 75.0 && ($compWins > 0 || $currRank >= 4 || $predictedLevel === 'High')) {
        $competitionReadiness = 'Tournament Ready';
        $competitionReason = $compWins > 0
            ? "Proven podium competitor ({$compWins}W/{$compLosses}L) with strong conditioning."
            : 'Strong attendance and belt maturity support competitive sparring/tul tournament entry.';
    } elseif ($attRate >= 60.0 && ($compCount > 0 || $currRank >= 2)) {
        $competitionReadiness = 'Sparring Prep Needed';
        $competitionReason = 'Ready for supervised inter-club sparring and tactical drills before major tournaments.';
    } else {
        $competitionReadiness = 'Build Fundamentals First';
        $competitionReason = 'Focus on core attendance, basic blocks/kicks, and foundational belt syllabus first.';
    }

    // Build the 4 Detailed Domain Diagnostics
    $statusFor = static function (float $score, ?string $dtLevel): string {
        if ($dtLevel === 'High' || $score >= 72.0) {
            return 'Strong';
        }
        if ($dtLevel === 'Medium' || $score >= 45.0) {
            return 'Moderate';
        }
        return 'Needs Focus';
    };

    $outcomeShort = [0 => 'No entries', 1 => 'Participant (No medal)', 2 => 'Bronze', 3 => 'Silver', 4 => 'Gold'][$compOutcome] ?? 'No entries';
    $achShort = ACHIEVEMENT_TYPE_LABELS[$achTypeCode] ?? 'None';

    $attDelta = null;
    $compDelta = null;
    $achDelta = null;
    $beltDelta = null;
    if ($cohortBenchmarks && ($cohortBenchmarks['count'] ?? 0) > 1) {
        $dAtt = round($attRate - (float) $cohortBenchmarks['avg_attendance_rate'], 1);
        $attDelta = ($dAtt >= 0 ? '+' : '') . number_format($dAtt, 1) . '% vs academy avg (' . number_format((float) $cohortBenchmarks['avg_attendance_rate'], 1) . '%)';

        $dComp = round($compCount - (float) $cohortBenchmarks['avg_competition_count'], 1);
        $compDelta = ($dComp >= 0 ? '+' : '') . number_format($dComp, 1) . ' events vs avg (' . number_format((float) $cohortBenchmarks['avg_competition_count'], 1) . ')';

        $dAch = round($achCount - (float) $cohortBenchmarks['avg_achievement_count'], 1);
        $achDelta = ($dAch >= 0 ? '+' : '') . number_format($dAch, 1) . ' awards vs avg (' . number_format((float) $cohortBenchmarks['avg_achievement_count'], 1) . ')';

        $dBelt = round($currRank - (float) $cohortBenchmarks['avg_belt_rank'], 1);
        $beltDelta = ($dBelt >= 0 ? '+' : '') . number_format($dBelt, 1) . ' ranks vs avg (R' . number_format((float) $cohortBenchmarks['avg_belt_rank'], 1) . ')';
    }

    $attDt = $specialistOutputs['attendance']['predicted_level'] ?? null;
    $compDt = $specialistOutputs['competition']['predicted_level'] ?? null;
    $achDt = $specialistOutputs['achievement']['predicted_level'] ?? null;
    $beltDt = $specialistOutputs['belt']['predicted_level'] ?? null;

    $medalParts = [];
    if ($goldCnt > 0) { $medalParts[] = "{$goldCnt}G"; }
    if ($silverCnt > 0) { $medalParts[] = "{$silverCnt}S"; }
    if ($bronzeCnt > 0) { $medalParts[] = "{$bronzeCnt}B"; }
    if ($genAchCnt > 0) { $medalParts[] = "{$genAchCnt} Gen"; }
    $medalBreakdown = $medalParts ? implode(' · ', $medalParts) : 'No awards yet';

    $beltDetail = $currBeltLabel !== ''
        ? $currBeltLabel . ($prevBeltLabel !== '' && $prevBeltLabel !== $currBeltLabel ? " (from {$prevBeltLabel})" : '')
        : ($currRank > 0 ? "Rank {$currRank}" : 'Belt unassigned');
    if ($gradingAttempts > 0) {
        $beltDetail .= ' · Pass rate ' . number_format($gradingPassRate, 0) . "% ({$gradingAttempts} attempts)";
    }

    $domains = [
        'attendance' => [
            'label' => 'Attendance & Discipline',
            'score' => $domainScores['attendance'],
            'dt_level' => $attDt ?? '—',
            'status' => $statusFor($domainScores['attendance'], $attDt),
            'primary_metric' => number_format($attRate, 1) . '%' . ($eligible > 0 ? " ({$attended}/{$eligible})" : ''),
            'secondary_detail' => $momentum . ' · Max streak: ' . $maxAbs . ' absent',
            'cohort_delta' => $attDelta,
        ],
        'competition' => [
            'label' => 'Competition Performance',
            'score' => $domainScores['competition'],
            'dt_level' => $compDt ?? '—',
            'status' => $statusFor($domainScores['competition'], $compDt),
            'primary_metric' => $compCount > 0 ? "{$compWins}W / {$compLosses}L (" . number_format($compWinRate, 0) . '%)' : '0 Events',
            'secondary_detail' => "Best: {$outcomeShort}" . ($medalPts > 0 ? " · {$medalPts} medal pts" : ''),
            'cohort_delta' => $compDelta,
        ],
        'achievement' => [
            'label' => 'Achievements & Medals',
            'score' => $domainScores['achievement'],
            'dt_level' => $achDt ?? '—',
            'status' => $statusFor($domainScores['achievement'], $achDt),
            'primary_metric' => "{$achCount} Award" . ($achCount === 1 ? '' : 's') . " · {$achShort}",
            'secondary_detail' => $medalBreakdown,
            'cohort_delta' => $achDelta,
        ],
        'belt' => [
            'label' => 'Belt Progression',
            'score' => $domainScores['belt'],
            'dt_level' => $beltDt ?? '—',
            'status' => $statusFor($domainScores['belt'], $beltDt),
            'primary_metric' => "Rank {$currRank} (+{$beltChange})",
            'secondary_detail' => $beltDetail,
            'cohort_delta' => $beltDelta,
        ],
    ];

    // Strengths & Weaknesses (quantified, evidence-based)
    $strengths = [];
    $weaknesses = [];

    if ($attRate >= 75.0) {
        $strengths[] = 'Consistent training attendance at ' . number_format($attRate, 1) . '%' . ($eligible > 0 ? " ({$attended}/{$eligible} sessions)" : '') . '.';
    } elseif ($attRate < 60.0) {
        $weaknesses[] = 'Low training attendance (' . number_format($attRate, 1) . '%' . ($eligible > 0 ? ", {$attended}/{$eligible} sessions" : '') . ') limits technical retention.';
    } else {
        $weaknesses[] = 'Moderate attendance (' . number_format($attRate, 1) . '%) is below the 75–80% High-tier benchmark.';
    }

    if ($trendDiff >= 8.0) {
        $strengths[] = 'Positive 30-day attendance momentum (+' . number_format($trendDiff, 1) . '% above baseline).';
    } elseif ($trendDiff <= -10.0) {
        $weaknesses[] = 'Recent 30-day attendance declined to ' . number_format($recent30d, 1) . '% (' . number_format($trendDiff, 1) . '% drop).';
    }

    if ($maxAbs >= 4) {
        $weaknesses[] = "Experienced an absence streak of {$maxAbs} consecutive sessions.";
    }

    if ($compWins > 0) {
        $strengths[] = "Proven tournament performance with {$compWins} podium win" . ($compWins > 1 ? 's' : '') . " ({$outcomeShort}, " . number_format($compWinRate, 0) . '% win rate).';
    } elseif ($compCount > 0) {
        $strengths[] = "Demonstrated competitive initiative by entering {$compCount} competition" . ($compCount > 1 ? 's' : '') . '.';
        $weaknesses[] = 'No competition podium medals yet (' . $compLosses . ' non-podium finish' . ($compLosses > 1 ? 'es' : '') . ').';
    } else {
        $weaknesses[] = 'No competition participation recorded during this evaluation window.';
    }

    if ($achCount > 0) {
        $strengths[] = "Earned {$achCount} verified academy/tournament award" . ($achCount > 1 ? 's' : '') . " (highest tier: {$achShort}).";
    } else {
        $weaknesses[] = 'No earned achievements or medal certificates recorded yet.';
    }

    if ($beltChange > 0 && ($gradingAttempts === 0 || $gradingPassRate >= 75.0)) {
        $strengths[] = "Advanced +{$beltChange} ITF belt rank" . ($beltChange > 1 ? 's' : '') . " (now {$beltDetail}).";
    } elseif ($gradingAttempts > 0 && $gradingPassRate < 75.0) {
        $weaknesses[] = 'Belt grading pass rate is ' . number_format($gradingPassRate, 0) . "% across {$gradingAttempts} attempts.";
    } elseif ($beltChange === 0) {
        $weaknesses[] = 'No belt rank promotion completed in this period (currently Rank ' . $currRank . ').';
    }

    if (!$strengths) {
        $strengths[] = 'Enrolled and active in the academy; ready to build consistent training habits.';
    }
    if (!$weaknesses) {
        $weaknesses[] = 'No major performance gaps detected; focus on sustaining high consistency.';
    }

    // Explainable AI Decision Summary ("Why did the 4 Decision Trees + 101-Tree Random Forest predict this?")
    $agreeCount = 0;
    $agreeNames = [];
    $differParts = [];
    foreach ($domains as $dKey => $dInfo) {
        $dtVal = $dInfo['dt_level'];
        if ($dtVal === '—') {
            continue;
        }
        if ($dtVal === $predictedLevel) {
            $agreeCount++;
            $agreeNames[] = $dInfo['label'];
        } else {
            $differParts[] = $dInfo['label'] . ' (' . $dtVal . ')';
        }
    }

    $sortedDomainScores = [
        'Attendance' => $domainScores['attendance'],
        'Belt Progression' => $domainScores['belt'],
        'Competition' => $domainScores['competition'],
        'Achievements' => $domainScores['achievement'],
    ];
    arsort($sortedDomainScores);
    $topDomain = (string) array_key_first($sortedDomainScores);
    $topDomainVal = $sortedDomainScores[$topDomain];
    asort($sortedDomainScores);
    $lowDomain = (string) array_key_first($sortedDomainScores);
    $lowDomainVal = $sortedDomainScores[$lowDomain];

    if ($agreeCount > 0) {
        $explanation = sprintf(
            'Rated %s (%.1f/100 · %s) with %.1f%% forest vote support (H %.1f%% / M %.1f%% / L %.1f%%). %d of 4 Specialist Decision Trees (%s) aligned on %s',
            $predictedLevel,
            $performanceScore,
            $performanceBand,
            $voteShare,
            $votePercentages['High'],
            $votePercentages['Medium'],
            $votePercentages['Low'],
            $agreeCount,
            implode(', ', $agreeNames),
            $predictedLevel
        );
        if ($differParts) {
            $explanation .= ', while ' . implode(' and ', $differParts) . ' differed.';
        } else {
            $explanation .= ' with unanimous specialist agreement.';
        }
    } else {
        $explanation = sprintf(
            'Rated %s (%.1f/100 · %s) with %.1f%% forest vote support (H %.1f%% / M %.1f%% / L %.1f%%).',
            $predictedLevel,
            $performanceScore,
            $performanceBand,
            $voteShare,
            $votePercentages['High'],
            $votePercentages['Medium'],
            $votePercentages['Low']
        );
    }
    $explanation .= sprintf(
        ' Strongest pillar: %s (%.1f/100); biggest opportunity: %s (%.1f/100).',
        $topDomain,
        $topDomainVal,
        $lowDomain,
        $lowDomainVal
    );

    // Concrete, measurable next-tier upgrade targets
    $targets = [];
    if ($predictedLevel === 'Low') {
        $nextLevelGoal = 'Upgrade from Low -> Medium Tier';
        if ($attRate < 65.0) {
            $gap = round(65.0 - $attRate, 1);
            $targets[] = 'Raise training attendance from ' . number_format($attRate, 1) . '% to >= 65.0% (+' . number_format($gap, 1) . '%) by attending at least 2 of 3 weekly sessions.';
        }
        if ($maxAbs >= 3) {
            $targets[] = "Eliminate multi-week gaps (currently {$maxAbs} consecutive absences max) — target <= 2 missed classes in a row.";
        }
        if ($beltChange === 0) {
            $targets[] = 'Prepare syllabus and pass the next scheduled ITF belt grading (+1 belt rank).';
        }
        if ($compCount === 0) {
            $targets[] = 'Attend 1 academy sparring showcase or entry-level tournament to build match exposure.';
        }
    } elseif ($predictedLevel === 'Medium') {
        $nextLevelGoal = 'Upgrade from Medium -> High Tier';
        if ($attRate < 80.0) {
            $gap = round(80.0 - $attRate, 1);
            $targets[] = 'Increase training attendance from ' . number_format($attRate, 1) . '% to >= 80.0% (+' . number_format($gap, 1) . '%) for consistent High-tier readiness.';
        }
        if ($compWins === 0) {
            $targets[] = $compCount === 0
                ? 'Enter at least 1 upcoming Taekwondo competition and target a Bronze+ podium finish.'
                : 'Convert competition participation into a podium finish (Bronze/Silver/Gold) through targeted sparring drills.';
        }
        if ($beltChange === 0) {
            $targets[] = 'Achieve +1 ITF belt rank promotion at the next grading examination.';
        }
        if ($achCount < 2) {
            $targets[] = 'Earn at least ' . (2 - $achCount) . ' additional medal or academy recognition award.';
        }
    } else {
        $nextLevelGoal = 'Sustain High Tier & Leadership Excellence';
        $targets[] = 'Maintain >= 80% attendance (currently ' . number_format($attRate, 1) . '%) and keep 30-day momentum strong.';
        if ($compOutcome < 4) {
            $targets[] = 'Target Champion (Gold) medal finish at the next regional or national ITF tournament.';
        } else {
            $targets[] = 'Defend Gold-level competitive standard and represent the academy at higher-division events.';
        }
        $targets[] = 'Advance toward the next ITF Gup/Dan milestone and assist coaches in mentoring junior belts.';
    }

    $recommendations = rf_generate_recommendations($f, $predictedLevel, $specialistOutputs);
    if ($riskLevel === 'High Risk') {
        array_unshift($recommendations, 'Schedule a 1-on-1 coach/parent check-in this week to address attendance barriers and set a 30-day recovery plan.');
    }

    return [
        'performance_score' => $performanceScore,
        'performance_band' => $performanceBand,
        'predicted_level' => $predictedLevel,
        'vote_share' => round($voteShare, 1),
        'vote_percentages' => $votePercentages,
        'votes_exact' => $votesExact,
        'certainty_label' => $certaintyLabel,
        'certainty_note' => $certaintyNote,
        'risk_level' => $riskLevel,
        'risk_reason' => $riskReason,
        'grading_readiness' => $gradingReadiness,
        'grading_reason' => $gradingReason,
        'competition_readiness' => $competitionReadiness,
        'competition_reason' => $competitionReason,
        'momentum' => $momentum,
        'domains' => $domains,
        'domain_scores' => $domainScores,
        'top_domain' => $topDomain,
        'weakest_domain' => $lowDomain,
        'decision_explanation' => $explanation,
        'strengths' => $strengths,
        'weaknesses' => $weaknesses,
        'next_level_goal' => $nextLevelGoal,
        'improvement_targets' => array_slice($targets, 0, 3),
        'recommendations' => array_slice($recommendations, 0, 4),
    ];
}

function rf_generate_recommendations(array $features, string $predictedLevel, array $specialists = []): array
{
    $tips = [];
    $attendance = (float) ($features['attendance_rate'] ?? 0);
    $recent30d = (float) ($features['recent_30d_attendance_rate'] ?? $attendance);
    $maxAbsences = (int) ($features['max_consecutive_absences'] ?? 0);
    $attended = (int) ($features['attended_sessions'] ?? 0);
    $eligible = (int) ($features['eligible_sessions'] ?? 0);
    $competitions = (int) ($features['competition_count'] ?? 0);
    $compWins = (int) ($features['competition_wins'] ?? 0);
    $compLosses = (int) ($features['competition_losses'] ?? 0);
    $outcome = (int) ($features['competition_outcome'] ?? 0);
    $achievements = (int) ($features['achievement_count'] ?? 0);
    $beltChange = (int) ($features['belt_change'] ?? 0);
    $currentRank = (int) ($features['current_belt_rank'] ?? 0);
    $gradingAttempts = (int) ($features['grading_attempts'] ?? 0);
    $gradingPassRate = (float) ($features['grading_pass_rate'] ?? 0);

    $attDetail = $eligible > 0 ? "{$attended}/{$eligible} sessions, " . number_format($attendance, 1) . '%' : number_format($attendance, 1) . '%';
    if ($attendance < 60.0) {
        $tips[] = "Improve Thu/Sat/Sun training attendance ({$attDetail}) — aim for at least 75% consistency across eligible classes.";
    } elseif ($recent30d < ($attendance - 15.0)) {
        $tips[] = 'Recent 30-day attendance dipped to ' . number_format($recent30d, 1) . '% (overall ' . number_format($attendance, 1) . '%) — check in early to rebuild dojang momentum.';
    } elseif ($maxAbsences >= 4) {
        $tips[] = "Attendance is {$attDetail}, but had a {$maxAbsences}-session absence streak — focus on steady weekly attendance.";
    } elseif ($attendance < 80.0) {
        $tips[] = "Steady training attendance ({$attDetail}; recent 30d: " . number_format($recent30d, 1) . '%) — reaching 80%+ strengthens readiness for grading and competitions.';
    } else {
        $tips[] = "Strong training discipline ({$attDetail}; recent 30d: " . number_format($recent30d, 1) . '%).';
    }

    if ($competitions === 0) {
        $tips[] = 'Encourage entry into an academy or regional ITF competition to build sparring/pattern tournament experience.';
    } elseif ($compWins === 0 && $compLosses > 0) {
        $tips[] = "Competed in {$competitions} event" . ($competitions > 1 ? 's' : '') . " ({$compLosses} loss" . ($compLosses > 1 ? 'es' : '') . ', no medal yet) — commend ring courage and focus sparring drills on timing and counter-attacks to reach the podium.';
    } elseif ($compLosses > 0) {
        $outcomeNames = [2 => 'Bronze', 3 => 'Silver', 4 => 'Gold'];
        $best = $outcomeNames[$outcome] ?? 'Medal';
        $tips[] = "Competitive track record: {$compWins}W / {$compLosses}L (best finish: {$best}); review non-podium matches to sharpen consistency.";
    } else {
        $outcomeNames = [2 => 'Bronze', 3 => 'Silver', 4 => 'Gold'];
        $best = $outcomeNames[$outcome] ?? 'Medal';
        $tips[] = "Undefeated podium record ({$compWins}W / 0L, best: {$best}) across {$competitions} competition" . ($competitions > 1 ? 's' : '') . '.';
    }

    if ($gradingAttempts > 0 && $gradingPassRate < 100.0) {
        $tips[] = 'Belt grading pass rate is ' . number_format($gradingPassRate, 0) . "% ({$gradingAttempts} attempts) — reinforce ITF pattern (tul) and basic technique drills before the next grading.";
    } elseif ($beltChange === 0) {
        $tips[] = $currentRank > 0
            ? 'No belt promotion recorded in this period; prepare technical syllabus for the next Gup/Dan grading.'
            : 'Assign initial ITF belt rank and prepare for the first belt grading milestone.';
    } else {
        $tips[] = 'Verified ITF belt progression (+' . $beltChange . ' rank' . ($beltChange > 1 ? 's' : '') . ') confirms solid technical mastery.';
    }

    if ($predictedLevel === 'High' && $achievements > 0) {
        $tips[] = 'Candidate for advanced ITF sparring/tul squad or mentoring junior belt students.';
    }

    return array_slice($tips, 0, 3);
}

/**
 * Transparent Taekwondo coach rubric helper used only when staff explicitly
 * request starter assessments to bootstrap an initial training set.
 * Adapts cleanly whether all 4 domains are populated or only Attendance history
 * has been imported so far (preventing impossible High thresholds during setup).
 */
function rf_suggest_rubric_level(array $rawFeatures): string
{
    $scores = rf_compute_domain_scores($rawFeatures);
    $finalScore = (float) $scores['composite'];

    if ($finalScore >= 76.0) {
        return 'High';
    }
    if ($finalScore >= 62.0) {
        return 'Medium';
    }
    return 'Low';
}

function rf_save_model(array $model): bool
{
    $path = rf_model_file_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }
    try {
        $encoded = json_encode($model, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        return @file_put_contents($path, $encoded) !== false;
    } catch (Throwable $exception) {
        error_log('Unable to persist Random Forest model JSON: ' . $exception->getMessage());
        return false;
    }
}

function rf_load_saved_model(): ?array
{
    $path = rf_model_file_path();
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (
        !is_array($decoded)
        || empty($decoded['trees'])
        || !is_array($decoded['trees'])
        || (int) ($decoded['version'] ?? 1) < RF_MODEL_VERSION
        || empty($decoded['specialists'])
    ) {
        return null;
    }
    return $decoded;
}

/* ---------- Attendance Forecast Random Forest (Present / Absent) ---------- */

function rf_build_attendance_tree(array $rows, int $depth = 0): array
{
    $leaf = rf_majority_leaf($rows, RF_ATTENDANCE_LEVELS);
    if ($depth >= 8 || count($rows) < 30 || rf_gini_impurity($rows, RF_ATTENDANCE_LEVELS) === 0.0) {
        return $leaf;
    }

    $featureNames = array_keys($rows[0]['features']);
    shuffle($featureNames);
    $candidateFeatures = array_slice($featureNames, 0, 2);
    $bestScore = rf_gini_impurity($rows, RF_ATTENDANCE_LEVELS);
    $bestSplit = null;

    foreach ($candidateFeatures as $feature) {
        $values = array_values(array_unique(array_map(
            static fn(array $row): float => (float) $row['features'][$feature],
            $rows
        )));
        sort($values, SORT_NUMERIC);
        $valueCount = count($values);
        if ($valueCount < 2) {
            continue;
        }
        $candidateIndexes = [];
        for ($attempt = 0; $attempt < 40 && count($candidateIndexes) < 12; $attempt++) {
            $candidateIndexes[mt_rand(0, $valueCount - 2)] = true;
        }
        foreach (array_keys($candidateIndexes) as $index) {
            $threshold = ($values[$index] + $values[$index + 1]) / 2.0;
            $left = [];
            $right = [];
            foreach ($rows as $row) {
                if ($row['features'][$feature] <= $threshold) {
                    $left[] = $row;
                } else {
                    $right[] = $row;
                }
            }
            if (count($left) < 15 || count($right) < 15) {
                continue;
            }
            $score = (
                count($left) * rf_gini_impurity($left, RF_ATTENDANCE_LEVELS)
                + count($right) * rf_gini_impurity($right, RF_ATTENDANCE_LEVELS)
            ) / count($rows);
            if ($score < $bestScore) {
                $bestScore = $score;
                $bestSplit = [$feature, $threshold, $left, $right];
            }
        }
    }

    if ($bestSplit === null) {
        return $leaf;
    }
    [$feature, $threshold, $left, $right] = $bestSplit;
    return [
        'feature' => $feature,
        'threshold' => $threshold,
        'left' => rf_build_attendance_tree($left, $depth + 1),
        'right' => rf_build_attendance_tree($right, $depth + 1),
    ];
}

function rf_train_attendance_forest(array $trainingRows, int $nTrees = 61): array
{
    if (count($trainingRows) < 100) {
        throw new InvalidArgumentException(
            'At least 100 combined attendance examples are required to train the attendance model.'
        );
    }
    $trees = [];
    $sampleCount = count($trainingRows);
    for ($treeIndex = 0; $treeIndex < $nTrees; $treeIndex++) {
        $bootstrap = [];
        for ($sampleIndex = 0; $sampleIndex < $sampleCount; $sampleIndex++) {
            $bootstrap[] = $trainingRows[mt_rand(0, $sampleCount - 1)];
        }
        $trees[] = rf_build_attendance_tree($bootstrap);
    }
    return $trees;
}

function rf_predict_attendance(array $trees, array $features): array
{
    $votes = array_fill_keys(RF_ATTENDANCE_LEVELS, 0);
    foreach ($trees as $tree) {
        $votes[rf_classify_tree($tree, $features)]++;
    }
    arsort($votes);
    $status = (string) array_key_first($votes);
    return [$status, round(($votes[$status] / max(1, count($trees))) * 100, 2)];
}

function rf_attendance_features_from_state(array $state, int $weekday): array
{
    return [
        'weekday' => $weekday,
        'prior_attendance_rate' => $state['present'] / $state['total'],
        'recent_attendance_rate' => array_sum($state['recent']) / count($state['recent']),
        'previous_session_present' => $state['last_status'] === 'Present' ? 1 : 0,
        'absence_streak' => min($state['absence_streak'], 10),
        'prior_sessions' => min($state['total'], 100),
    ];
}

function rf_attendance_add_to_reservoir(array &$reservoir, int &$seen, array $row, int $limit): void
{
    $seen++;
    if (count($reservoir) < $limit) {
        $reservoir[] = $row;
        return;
    }
    $index = mt_rand(0, $seen - 1);
    if ($index < $limit) {
        $reservoir[$index] = $row;
    }
}

function rf_attendance_model_dataset(PDO $pdo, string $cutoffDate, int $forecastWeekday): array
{
    $trainingRows = [];
    $validationRows = [];
    $allRows = [];
    $trainingSeen = 0;
    $validationSeen = 0;
    $allSeen = 0;
    $trainingLabels = array_fill_keys(RF_ATTENDANCE_LEVELS, 0);
    $studentFeatures = [];
    $currentStudentId = null;
    $state = [
        'total' => 0,
        'present' => 0,
        'recent' => [],
        'absence_streak' => 0,
        'last_status' => null,
    ];
    $statement = $pdo->query(
        'SELECT combined.student_id, combined.session_date, combined.status,
                DAYOFWEEK(combined.session_date) - 1 AS weekday_index
         FROM (' . combined_training_attendance_sql() . ') combined
         ORDER BY combined.student_id, combined.session_date'
    );
    while ($record = $statement->fetch()) {
        $studentId = (int) $record['student_id'];
        if ($studentId !== $currentStudentId) {
            $currentStudentId = $studentId;
            $state = [
                'total' => 0,
                'present' => 0,
                'recent' => [],
                'absence_streak' => 0,
                'last_status' => null,
            ];
        }
        $status = (string) $record['status'];
        if ($status === 'Holiday') {
            continue;
        }

        if ($state['total'] >= RF_ATTENDANCE_MIN_HISTORY) {
            $features = rf_attendance_features_from_state($state, (int) $record['weekday_index']);
            $example = ['features' => $features, 'label' => $status];
            if ($record['session_date'] < $cutoffDate) {
                $trainingLabels[$status]++;
                rf_attendance_add_to_reservoir($trainingRows, $trainingSeen, $example, RF_ATTENDANCE_MAX_TRAINING_ROWS);
            } else {
                rf_attendance_add_to_reservoir($validationRows, $validationSeen, $example, RF_ATTENDANCE_MAX_VALIDATION_ROWS);
            }
            rf_attendance_add_to_reservoir($allRows, $allSeen, $example, RF_ATTENDANCE_MAX_TRAINING_ROWS);
        }

        $state['total']++;
        if ($status === 'Present') {
            $state['present']++;
            $state['absence_streak'] = 0;
        } else {
            $state['absence_streak']++;
        }
        $state['last_status'] = $status;
        $state['recent'][] = $status === 'Present' ? 1 : 0;
        if (count($state['recent']) > RF_ATTENDANCE_MIN_HISTORY) {
            array_shift($state['recent']);
        }
        if ($state['total'] >= RF_ATTENDANCE_MIN_HISTORY) {
            $studentFeatures[$studentId] = rf_attendance_features_from_state($state, $forecastWeekday);
        }
    }

    return [
        'training_rows' => $trainingRows,
        'validation_rows' => $validationRows,
        'all_rows' => $allRows,
        'training_total' => $trainingSeen,
        'validation_total' => $validationSeen,
        'all_total' => $allSeen,
        'training_labels' => $trainingLabels,
        'student_features' => $studentFeatures,
    ];
}
