<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
start_app_session();
require_login();
$isStaff = in_array((string) $_SESSION['user']['role'], ['admin', 'coach'], true);
$isAdmin = (string) $_SESSION['user']['role'] === 'admin';
$dashboardRole = defined('DASHBOARD_ROLE') ? DASHBOARD_ROLE : null;
if ($dashboardRole === null) {
    header('Location: ' . ($isStaff ? 'admin_dashboard.php' : 'student_dashboard.php'));
    exit;
}
if (($dashboardRole === 'admin' && !$isStaff) || ($dashboardRole === 'student' && $isStaff)) {
    http_response_code(403);
    exit('You do not have permission to access this page.');
}

$csrfToken = csrf_token();
$photoNotice = $_SESSION['id_photo_flash'] ?? null;
unset($_SESSION['id_photo_flash']);
$idCard = null;
$counts = [
    'students' => 0,
    'pending_students' => 0,
    'attendance' => 0,
    'today_attendance' => 0,
    'competitions' => 0,
    'model_predictions' => 0,
    'achievements' => 0,
    'belt_gradings' => 0,
    'my_attendance' => 0,
    'training_sessions' => 0,
    'my_training_attendance' => 0,
];
$recentAttendance = [];
$recentRecords = [];
$competitionHighlights = [];
$studentJourney = [];
$latestForecastSummary = null;
$performanceSummary = null;
$databaseError = '';

try {
    $pdo = db();
    ensure_student_account_links($pdo);
    ensure_id_photo_columns($pdo);
    ensure_student_qr_tokens($pdo);
    ensure_competition_date_columns($pdo);

    $counts['students'] = (int) $pdo->query("SELECT COUNT(*) FROM students WHERE account_status = 'active'")->fetchColumn();
    $counts['competitions'] = (int) $pdo->query('SELECT COUNT(*) FROM competitions')->fetchColumn();
    $counts['training_sessions'] = (int) $pdo->query('SELECT COUNT(*) FROM training_sessions')->fetchColumn();

    if ($isStaff) {
        $counts['pending_students'] = (int) $pdo->query(
            "SELECT COUNT(*) FROM app_users WHERE role = 'student' AND status = 'pending'"
        )->fetchColumn();
        $counts['attendance'] = (int) $pdo->query(
            'SELECT COUNT(*) FROM (' . combined_training_attendance_sql() . '
             UNION ALL
             SELECT student_id, attended_on AS session_date, \'Present\' AS status, created_at
             FROM attendance WHERE activity <> \'Training\') combined'
        )->fetchColumn();
        $todayStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM (' . combined_training_attendance_sql() . '
             UNION ALL
             SELECT student_id, attended_on AS session_date, \'Present\' AS status, created_at
             FROM attendance WHERE activity <> \'Training\') combined
             WHERE combined.session_date = ?'
        );
        $todayStmt->execute([date('Y-m-d')]);
        $counts['today_attendance'] = (int) $todayStmt->fetchColumn();
        $counts['model_predictions'] = (int) $pdo->query('SELECT COUNT(*) FROM model_predictions')->fetchColumn();

        $cardQuery = $pdo->prepare('SELECT username AS display_name, role AS subtitle, id_photo_path FROM app_users WHERE id = ?');
        $cardQuery->execute([(int) $_SESSION['user']['id']]);
        $idCard = $cardQuery->fetch() ?: null;

        $recentAttendance = $pdo->query(
            'SELECT s.full_name, s.student_code, combined.activity,
                    combined.attendance_status, combined.attended_on
             FROM (
                 SELECT training.student_id, \'Training\' AS activity,
                        training.status AS attendance_status,
                        training.session_date AS attended_on, training.created_at
                 FROM (' . combined_training_attendance_sql() . ') training
                 UNION ALL
                 SELECT a.student_id, a.activity, \'Present\' AS attendance_status,
                        a.attended_on, a.created_at
                 FROM attendance a
                 WHERE a.activity <> \'Training\'
             ) combined
             JOIN students s ON s.id = combined.student_id
             ORDER BY combined.attended_on DESC, combined.created_at DESC
             LIMIT 5'
        )->fetchAll();

        $recentRecords = $pdo->query(
            "(SELECT 'Achievement' AS kind, CONCAT(s.full_name, ' — ', a.title) AS title, a.achieved_on AS record_date, NULL AS end_date, a.created_at
              FROM achievements a JOIN students s ON s.id = a.student_id)
             UNION ALL
             (SELECT 'Belt Grading' AS kind, CONCAT(s.full_name, ' — ', g.belt_level, ' (', COALESCE(g.result, 'Pending'), ')') AS title, g.grading_date AS record_date, NULL AS end_date, g.created_at
              FROM belt_gradings g JOIN students s ON s.id = g.student_id)
             UNION ALL
             (SELECT 'Competition' AS kind, CONCAT(c.name, COALESCE(CONCAT(' · ', c.location), '')) AS title, c.event_date AS record_date, c.end_date, c.created_at
              FROM competitions c)
             ORDER BY created_at DESC
             LIMIT 6"
        )->fetchAll();

        $latestForecastSummary = $pdo->query(
            "SELECT forecast_date,
                    SUM(CASE WHEN predicted_status = 'Present' THEN 1 ELSE 0 END) AS predicted_present,
                    COUNT(*) AS total_students,
                    MAX(validation_accuracy) AS validation_accuracy
             FROM attendance_predictions
             WHERE forecast_date = (SELECT MAX(forecast_date) FROM attendance_predictions)
             GROUP BY forecast_date"
        )->fetch() ?: null;

        try {
            $performanceSummary = $pdo->query(
                "SELECT COUNT(*) AS total_evaluated,
                        ROUND(AVG(p.performance_score), 1) AS avg_score,
                        SUM(CASE WHEN p.predicted_level = 'High' THEN 1 ELSE 0 END) AS high_count,
                        SUM(CASE WHEN p.predicted_level = 'Medium' THEN 1 ELSE 0 END) AS medium_count,
                        SUM(CASE WHEN p.predicted_level = 'Low' THEN 1 ELSE 0 END) AS low_count,
                        SUM(CASE WHEN p.risk_level = 'High Risk' THEN 1 ELSE 0 END) AS high_risk_count,
                        SUM(CASE WHEN p.grading_readiness = 'Ready for Grading' THEN 1 ELSE 0 END) AS grading_ready_count
                 FROM model_predictions p
                 JOIN (SELECT student_id, MAX(id) AS latest_id FROM model_predictions GROUP BY student_id) latest
                   ON latest.latest_id = p.id"
            )->fetch() ?: null;
            if ($performanceSummary && (int) ($performanceSummary['total_evaluated'] ?? 0) === 0) {
                $performanceSummary = null;
            }
        } catch (Throwable $ignored) {
            $performanceSummary = null;
        }
    } elseif (!empty($_SESSION['user']['student_id'])) {
        $studentId = (int) $_SESSION['user']['student_id'];
        $cardQuery = $pdo->prepare(
            "SELECT id, full_name AS display_name, student_code, belt_level, qr_token, id_photo_path
             FROM students WHERE id = ? AND account_status = 'active'"
        );
        $cardQuery->execute([$studentId]);
        $idCard = $cardQuery->fetch() ?: null;
        if ($idCard) {
            $idCard['subtitle'] = 'Student ID: ' . (string) $idCard['student_code'];
        }

        $myAttendanceStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM (' . combined_training_attendance_sql() . '
             UNION ALL
             SELECT student_id, attended_on AS session_date, \'Present\' AS status, created_at
             FROM attendance WHERE activity <> \'Training\') combined
             WHERE combined.student_id = ?'
        );
        $myAttendanceStmt->execute([$studentId]);
        $counts['my_attendance'] = (int) $myAttendanceStmt->fetchColumn();

        $myTrainingStmt = $pdo->prepare(
            'SELECT COUNT(DISTINCT ts.id)
             FROM training_sessions ts
             JOIN (' . combined_training_attendance_sql() . ') combined
               ON combined.session_date = ts.session_date
              AND combined.status = \'Present\'
             WHERE combined.student_id = ?'
        );
        $myTrainingStmt->execute([$studentId]);
        $counts['my_training_attendance'] = (int) $myTrainingStmt->fetchColumn();

        $myAchievementsStmt = $pdo->prepare('SELECT COUNT(*) FROM achievements WHERE student_id = ?');
        $myAchievementsStmt->execute([$studentId]);
        $counts['achievements'] = (int) $myAchievementsStmt->fetchColumn();

        $myGradingsStmt = $pdo->prepare('SELECT COUNT(*) FROM belt_gradings WHERE student_id = ?');
        $myGradingsStmt->execute([$studentId]);
        $counts['belt_gradings'] = (int) $myGradingsStmt->fetchColumn();

        $competitionHighlights = $pdo->query(
            "SELECT name, event_date, end_date, location
             FROM competitions
             ORDER BY (event_date IS NULL), (COALESCE(end_date, event_date) < CURDATE()), ABS(DATEDIFF(COALESCE(event_date, CURDATE()), CURDATE())) ASC, created_at DESC
             LIMIT 5"
        )->fetchAll();

        $journeyStmt = $pdo->prepare(
            "(SELECT 'Attendance' AS kind, CONCAT('Training — ', combined.status) AS title,
                     combined.session_date AS record_date, combined.created_at
              FROM (" . combined_training_attendance_sql() . ") combined
              WHERE combined.student_id = ?)
             UNION ALL
             (SELECT 'Attendance' AS kind, CONCAT(activity, ' — Present') AS title,
                     attended_on AS record_date, created_at
              FROM attendance WHERE student_id = ? AND activity <> 'Training')
             UNION ALL
             (SELECT 'Achievement' AS kind, CONCAT(title, ' (', achievement_type, ')') AS title, achieved_on AS record_date, created_at
              FROM achievements WHERE student_id = ?)
             UNION ALL
             (SELECT 'Belt Grading' AS kind, CONCAT(belt_level, ' (', COALESCE(result, 'Pending'), ')') AS title, grading_date AS record_date, created_at
              FROM belt_gradings WHERE student_id = ?)
             ORDER BY COALESCE(record_date, DATE(created_at)) DESC, created_at DESC
             LIMIT 6"
        );
        $journeyStmt->execute([$studentId, $studentId, $studentId, $studentId]);
        $studentJourney = $journeyStmt->fetchAll();
    }
} catch (Throwable $exception) {
    $databaseError = 'Database connection is not ready. Import database.sql and check config.php.';
    $idCard = null;
}

$studentAttendanceRate = $counts['training_sessions'] > 0
    ? round(($counts['my_training_attendance'] / $counts['training_sessions']) * 100, 1)
    : null;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Dashboard | Taekwondo Student Management</title>
  <link rel="stylesheet" href="styles.css">
</head>
<body class="page-dashboard" data-page="dashboard">
  <div class="app">
    <?php render_sidebar('dashboard'); ?>
    <main class="main">
      <header class="topbar">
        <div class="topbar-title"><div class="eyebrow">ACADEMY PORTAL</div><h1>Dashboard</h1></div>
        <div class="user"><?= e(ucfirst((string) $_SESSION['user']['role'])) ?></div>
      </header>
      <section class="content">
        <div class="container">
          <?php if ($databaseError): ?><div class="notice notice-yellow section-gap"><?= e($databaseError) ?></div><?php endif; ?>
          <?php if (is_array($photoNotice)): ?><div class="notice <?= ($photoNotice['type'] ?? '') === 'success' ? 'notice-green' : 'notice-yellow' ?> section-gap" role="status"><?= e((string) ($photoNotice['message'] ?? '')) ?></div><?php endif; ?>
          <?php if ($isStaff && $counts['pending_students'] > 0): ?>
            <div class="notice notice-yellow section-gap" role="status">
              <strong><?= $counts['pending_students'] ?> pending student registration<?= $counts['pending_students'] === 1 ? '' : 's' ?></strong> waiting for review.
              <a href="students.php" style="text-decoration:underline;font-weight:700;margin-left:6px">Review registrations &rarr;</a>
            </div>
          <?php endif; ?>

          <?php if ($idCard): ?>
            <div class="card section-gap id-card">
              <div class="id-card-content">
                <?php if (!empty($idCard['id_photo_path'])): ?>
                  <img class="id-card-photo" src="<?= $isStaff ? 'id_photo.php?account=self' : 'id_photo.php?student_id=' . (int) $idCard['id'] ?>" alt="ID photo of <?= e((string) $idCard['display_name']) ?>">
                <?php else: ?>
                  <div class="id-card-placeholder" role="img" aria-label="No ID photo uploaded">No photo</div>
                <?php endif; ?>
                <div class="id-card-details">
                  <div class="card-title">Taekwondo ID card</div>
                  <strong><?= e((string) $idCard['display_name']) ?></strong>
                  <span><?= e((string) $idCard['subtitle']) ?></span>
                  <?php if (!$isStaff && !empty($idCard['belt_level'])): ?><span><?= e((string) $idCard['belt_level']) ?></span><?php endif; ?>
                </div>
              </div>
              <div class="id-card-actions">
                <?php if (!$isStaff && !empty($idCard['qr_token'])): ?>
                  <div class="id-card-qr">
                    <div data-qr-token="<?= e((string) $idCard['qr_token']) ?>" role="img" aria-label="Your student ID QR code"></div>
                    <small>Staff scan this QR to record attendance</small>
                  </div>
                <?php endif; ?>
                <form class="id-photo-upload" action="upload_id_photo.php" method="post" enctype="multipart/form-data">
                  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                  <input type="hidden" name="target" value="<?= $isStaff ? 'account' : 'student' ?>">
                  <?php if (!$isStaff): ?><input type="hidden" name="student_id" value="<?= (int) $idCard['id'] ?>"><?php endif; ?>
                  <input type="hidden" name="return_to" value="index.php">
                  <label for="dashboard-id-photo">Upload or replace your face photo</label>
                  <input id="dashboard-id-photo" type="file" name="photo" accept="image/jpeg,image/png,image/webp" required>
                  <small>JPEG, PNG, or WebP; maximum 5 MB.</small>
                  <button class="btn btn-primary" type="submit">Save ID photo</button>
                </form>
              </div>
            </div>
          <?php elseif (!$isStaff): ?>
            <div class="notice notice-yellow section-gap" role="status">No student ID card is linked to this account. Please contact academy staff.</div>
          <?php endif; ?>

          <div class="welcome card section-gap">
            <div class="welcome-copy">
              <div class="eyebrow"><?= $isStaff ? 'YOUR DOJANG, AT A GLANCE' : 'STUDENT PORTAL' ?></div>
              <h2><?= $isStaff ? 'Build skill. Earn every belt.' : 'Your Taekwondo journey.' ?></h2>
              <p class="muted"><?= $isStaff ? 'A focused space to support every student&apos;s Taekwondo journey, from their first class to black belt.' : 'Review your training attendance, upcoming academy competitions, achievements, and belt gradings.' ?></p>
              <div class="dashboard-actions">
                <?php if ($isStaff): ?>
                  <a class="btn btn-primary" href="qr-attendance.php">Open QR attendance</a>
                  <a class="btn btn-secondary" href="students.php">Manage students</a>
                <?php else: ?>
                  <a class="btn btn-primary" href="class-checkin.php">Scan Class QR</a>
                  <a class="btn btn-secondary" href="module.php?type=competitions">View academy events</a>
                  <a class="btn btn-secondary" href="students.php">My full profile</a>
                <?php endif; ?>
              </div>
            </div>
            <div class="belt-journey" aria-label="Traditional Taekwondo belt journey. Belt order varies by academy.">
              <div class="belt-journey-label">THE BELT JOURNEY</div>
              <div class="belt-track" aria-hidden="true">
                <span class="belt-swatch belt-white"></span><span class="belt-swatch belt-yellow"></span>
                <span class="belt-swatch belt-green"></span><span class="belt-swatch belt-blue"></span>
                <span class="belt-swatch belt-red"></span><span class="belt-swatch belt-black"></span>
              </div>
              <div class="belt-journey-note"><strong>Respect</strong><span>Discipline · Perseverance</span></div>
              <small>Traditional ranks; order varies by academy.</small>
            </div>
          </div>

          <div class="grid grid-4 stats-row section-gap">
            <?php if ($isStaff): ?>
              <a class="stat stat-link" href="students.php?view=all" aria-label="View all active student profiles">
                <div class="label">Active Students</div>
                <div class="value"><?= $counts['students'] ?></div>
                <small><?= $counts['pending_students'] > 0 ? $counts['pending_students'] . ' pending approval' : 'View all student profiles &rarr;' ?></small>
              </a>
              <a class="stat stat-link" href="module.php?type=attendance" aria-label="Open attendance records">
                <div class="label">Attendance Records</div>
                <div class="value"><?= $counts['attendance'] ?></div>
                <small><?= $counts['today_attendance'] ?> recorded today &rarr;</small>
              </a>
              <a class="stat stat-link" href="module.php?type=competitions" aria-label="Open competitions">
                <div class="label">Competitions</div>
                <div class="value"><?= $counts['competitions'] ?></div>
                <small>Open competitions &rarr;</small>
              </a>
              <a class="stat stat-link" href="module.php?type=prediction" aria-label="Open performance predictions">
                <div class="label">Predictions Saved</div>
                <div class="value"><?= $counts['model_predictions'] ?></div>
                <small><?php if ($performanceSummary && $performanceSummary['avg_score'] !== null): ?>Avg <?= number_format((float) $performanceSummary['avg_score'], 1) ?>/100 · H <?= (int) $performanceSummary['high_count'] ?> / M <?= (int) $performanceSummary['medium_count'] ?> / L <?= (int) $performanceSummary['low_count'] ?><?php else: ?>Open predictions &rarr;<?php endif; ?></small>
              </a>
            <?php else: ?>
              <a class="stat stat-link" href="students.php" aria-label="View your student profile">
                <div class="label">My Attendance</div>
                <div class="value"><?= $counts['my_attendance'] ?></div>
                <small><?= $studentAttendanceRate !== null ? number_format($studentAttendanceRate, 1) . '% training rate' : 'View profile &rarr;' ?></small>
              </a>
              <a class="stat stat-link" href="module.php?type=competitions" aria-label="Open competitions">
                <div class="label">Academy Competitions</div>
                <div class="value"><?= $counts['competitions'] ?></div>
                <small>Open events &rarr;</small>
              </a>
              <a class="stat stat-link" href="module.php?type=achievements" aria-label="Open achievements">
                <div class="label">My Achievements</div>
                <div class="value"><?= $counts['achievements'] ?></div>
                <small>Open achievements &rarr;</small>
              </a>
              <a class="stat stat-link" href="module.php?type=grading" aria-label="Open belt gradings">
                <div class="label">My Belt Gradings</div>
                <div class="value"><?= $counts['belt_gradings'] ?></div>
                <small>Open belt gradings &rarr;</small>
              </a>
            <?php endif; ?>
          </div>

          <?php if ($isStaff && $performanceSummary): ?>
            <?php
              $psTotal = max(1, (int) $performanceSummary['total_evaluated']);
              $psHighPct = round(((int) $performanceSummary['high_count'] / $psTotal) * 100, 1);
              $psMedPct = round(((int) $performanceSummary['medium_count'] / $psTotal) * 100, 1);
              $psLowPct = round(((int) $performanceSummary['low_count'] / $psTotal) * 100, 1);
            ?>
            <div class="card section-gap">
              <div class="section-head">
                <div>
                  <div class="card-title">Random Forest performance snapshot</div>
                  <p class="muted">Latest AI evaluation across <?= number_format($psTotal) ?> active students.</p>
                </div>
                <a href="module.php?type=prediction" class="btn btn-primary btn-small">Open Performance AI</a>
              </div>
              <div class="eval-grid eval-grid-4" style="margin-top:0">
                <div class="eval-box">
                  <span>Academy Avg Score</span>
                  <strong><?= $performanceSummary['avg_score'] !== null ? number_format((float) $performanceSummary['avg_score'], 1) . ' / 100' : '—' ?></strong>
                  <small>Composite 4-domain index</small>
                </div>
                <div class="eval-box">
                  <span>Performance Tiers</span>
                  <strong>H <?= (int) $performanceSummary['high_count'] ?> · M <?= (int) $performanceSummary['medium_count'] ?> · L <?= (int) $performanceSummary['low_count'] ?></strong>
                  <small><?= number_format($psHighPct, 0) ?>% High · <?= number_format($psMedPct, 0) ?>% Med · <?= number_format($psLowPct, 0) ?>% Low</small>
                </div>
                <div class="eval-box">
                  <span>Grading Readiness</span>
                  <strong><?= (int) $performanceSummary['grading_ready_count'] ?> Ready</strong>
                  <small>Eligible for next belt test</small>
                </div>
                <div class="eval-box">
                  <span>Priority Follow-Up</span>
                  <strong><?= (int) $performanceSummary['high_risk_count'] ?> High Risk</strong>
                  <small>Requires coach intervention</small>
                </div>
              </div>
              <div class="rf-stacked-bar" aria-label="Academy tier distribution">
                <?php if ($psHighPct > 0): ?><span class="rf-bar-high" style="width:<?= $psHighPct ?>%" title="High: <?= $psHighPct ?>%"></span><?php endif; ?>
                <?php if ($psMedPct > 0): ?><span class="rf-bar-medium" style="width:<?= $psMedPct ?>%" title="Medium: <?= $psMedPct ?>%"></span><?php endif; ?>
                <?php if ($psLowPct > 0): ?><span class="rf-bar-low" style="width:<?= $psLowPct ?>%" title="Low: <?= $psLowPct ?>%"></span><?php endif; ?>
              </div>
            </div>
          <?php endif; ?>

          <div class="grid grid-2 section-gap">
            <?php if ($isStaff): ?>
              <div class="card">
                <div class="section-head">
                  <div>
                    <div class="card-title">Attendance overview</div>
                    <p class="muted">Live check-ins and imported training attendance history.</p>
                  </div>
                  <a href="module.php?type=attendance" class="btn btn-secondary btn-small">View all</a>
                </div>
                <div class="dashboard-summary-strip">
                  <div class="dashboard-mini-stat"><span>Today's attendance records</span><strong><?= $counts['today_attendance'] ?></strong></div>
                  <div class="dashboard-mini-stat"><span>Scheduled sessions</span><strong><?= number_format($counts['training_sessions']) ?></strong></div>
                  <div class="dashboard-mini-stat"><span>Next forecast</span><strong><?= $latestForecastSummary ? (int) $latestForecastSummary['predicted_present'] . '/' . (int) $latestForecastSummary['total_students'] : '—' ?></strong></div>
                </div>
                <?php if (!$recentAttendance): ?>
                  <div class="empty-state">
                    <div class="empty-icon">&#9673;</div>
                    <strong>No attendance data yet</strong>
                    <span>Record attendance or import training history to see recent records.</span>
                    <a href="qr-attendance.php" class="btn btn-secondary">Start QR attendance</a>
                  </div>
                <?php else: ?>
                  <div class="student-list">
                    <?php foreach ($recentAttendance as $item): ?>
                      <div class="student-row">
                        <strong><?= e((string) $item['full_name']) ?> (<?= e((string) $item['student_code']) ?>)</strong>
                        <small><?= e((string) $item['activity']) ?> · <?= e((string) $item['attendance_status']) ?> · <?= e((string) $item['attended_on']) ?></small>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>

              <div class="card">
                <div class="section-head">
                  <div>
                    <div class="card-title">Recent academy records</div>
                    <p class="muted">Latest achievements, belt gradings, and competitions.</p>
                  </div>
                  <a href="module.php?type=reports" class="btn btn-secondary btn-small">Reports</a>
                </div>
                <?php if (!$recentRecords): ?>
                  <div class="empty-state">
                    <div class="empty-icon">&#9672;</div>
                    <strong>No records shown yet</strong>
                    <span>New achievements, gradings, and competition events will appear here.</span>
                  </div>
                <?php else: ?>
                  <div class="student-list">
                    <?php foreach ($recentRecords as $record): ?>
                      <div class="student-row">
                        <strong><?= e((string) $record['kind']) ?>: <?= e((string) $record['title']) ?></strong>
                        <small><?= $record['kind'] === 'Competition' ? e(format_competition_date_range($record['record_date'] ?? null, $record['end_date'] ?? null)) : e((string) ($record['record_date'] ?: substr((string) $record['created_at'], 0, 10))) ?></small>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>
            <?php else: ?>
              <div class="card">
                <div class="section-head">
                  <div>
                    <div class="card-title">Academy competitions</div>
                    <p class="muted">Upcoming and recent Taekwondo events.</p>
                  </div>
                  <a href="module.php?type=competitions" class="btn btn-secondary btn-small">View all</a>
                </div>
                <?php if (!$competitionHighlights): ?>
                  <div class="empty-state">
                    <div class="empty-icon">&#9734;</div>
                    <strong>No academy events yet</strong>
                    <span>Competition details will appear here when posted by staff.</span>
                  </div>
                <?php else: ?>
                  <div class="student-list">
                    <?php foreach ($competitionHighlights as $event): ?>
                      <div class="student-row">
                        <strong><?= e((string) $event['name']) ?></strong>
                        <small><?= e(format_competition_date_range($event['event_date'] ?? null, $event['end_date'] ?? null)) ?><?= !empty($event['location']) ? ' · ' . e((string) $event['location']) : '' ?></small>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>

              <div class="card">
                <div class="section-head">
                  <div>
                    <div class="card-title">My Taekwondo journey</div>
                    <p class="muted">Your latest training check-ins, awards, and gradings.</p>
                  </div>
                  <a href="module.php?type=achievements" class="btn btn-secondary btn-small">Achievements</a>
                </div>
                <?php if (!$studentJourney): ?>
                  <div class="empty-state">
                    <div class="empty-icon">&#9672;</div>
                    <strong>No personal milestones yet</strong>
                    <span>Your attendance, achievements, and belt grading results will appear here.</span>
                  </div>
                <?php else: ?>
                  <div class="student-list">
                    <?php foreach ($studentJourney as $item): ?>
                      <div class="student-row">
                        <strong><?= e((string) $item['kind']) ?>: <?= e((string) $item['title']) ?></strong>
                        <small><?= e((string) ($item['record_date'] ?: substr((string) $item['created_at'], 0, 10))) ?></small>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>
            <?php endif; ?>
          </div>

          <div class="card section-gap">
            <div class="section-head">
              <div>
                <div class="card-title"><?= $isStaff ? 'System modules' : 'Review sections' ?></div>
                <p class="muted"><?= $isStaff ? 'Choose a module to manage academy operations.' : 'Choose a section to explore your academy records.' ?></p>
              </div>
            </div>
            <div class="grid grid-3">
              <?php if ($isStaff): ?>
                <a class="module-link" href="qr-attendance.php"><span class="module-icon">&#9673;</span><strong>QR attendance</strong><small>Scan student ID cards to record attendance</small></a>
                <a class="module-link" href="students.php"><span class="module-icon">&#9827;</span><strong>Student management</strong><small>Approve registrations, edit profiles, and view QR cards</small></a>
                <a class="module-link" href="module.php?type=prediction"><span class="module-icon">&#8981;</span><strong>Performance prediction</strong><small>Assess students and run Random Forest forecasts</small></a>
                <a class="module-link" href="module.php?type=reports"><span class="module-icon">&#9672;</span><strong>Reports &amp; export</strong><small>Generate live summaries and export PDF reports</small></a>
                <a class="module-link" href="module.php?type=grading"><span class="module-icon">&#9733;</span><strong>Belt grading</strong><small>Record grading outcomes and update belt ranks</small></a>
                <a class="module-link" href="users.php"><span class="module-icon">&#9881;</span><strong>Staff accounts</strong><small><?= $isAdmin ? 'Create coaches or administrators and manage access' : 'Create coach accounts and manage staff access' ?></small></a>
                <a class="module-link" href="module.php?type=competitions"><span class="module-icon">&#9734;</span><strong>Competitions</strong><small>Schedule tournaments and set map venues</small></a>
              <?php else: ?>
                <a class="module-link" href="class-checkin.php"><span class="module-icon">&#9673;</span><strong>Class QR check-in</strong><small>Scan your coach's training class QR code to record attendance</small></a>
                <a class="module-link" href="students.php"><span class="module-icon">&#9827;</span><strong>My profile &amp; QR ID</strong><small>View your belt rank, ID card, and attendance summary</small></a>
                <a class="module-link" href="module.php?type=achievements"><span class="module-icon">&#9734;</span><strong>Achievements</strong><small>Review your competition medals and awards</small></a>
                <a class="module-link" href="module.php?type=grading"><span class="module-icon">&#9672;</span><strong>Belt grading</strong><small>Review your belt grading history</small></a>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </section>
    </main>
  </div>
  <script src="app.js"></script>
  <?php if (!$isStaff && !empty($idCard['qr_token'])): ?>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script>
      document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('[data-qr-token]').forEach(el => {
          if (!window.QRCode) {
            el.textContent = 'QR unavailable';
            return;
          }
          new QRCode(el, { text: el.dataset.qrToken, width: 120, height: 120 });
        });
      });
    </script>
  <?php endif; ?>
  <script>document.addEventListener('DOMContentLoaded',()=>{document.body.classList.add('page-dashboard');});</script>
</body>
</html>
