<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
start_app_session();

function qr_json_response(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
}

function qr_fetch_today_checkins(PDO $pdo, string $activity, string $sessionDate): array
{
    $countStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM attendance WHERE activity = ? AND attended_on = ?'
    );
    $countStmt->execute([$activity, $sessionDate]);
    $totalCount = (int) $countStmt->fetchColumn();

    $recentStmt = $pdo->prepare(
        'SELECT s.full_name, s.student_code, a.activity, a.attended_on, a.created_at
         FROM attendance a
         JOIN students s ON s.id = a.student_id
         WHERE a.activity = ? AND a.attended_on = ?
         ORDER BY a.created_at DESC, a.id DESC
         LIMIT 12'
    );
    $recentStmt->execute([$activity, $sessionDate]);
    $recent = [];
    foreach ($recentStmt->fetchAll() as $row) {
        $recent[] = [
            'student_name' => (string) $row['full_name'],
            'student_code' => (string) $row['student_code'],
            'activity' => (string) $row['activity'],
            'attended_on' => (string) $row['attended_on'],
            'recorded_at' => (string) $row['created_at'],
        ];
    }

    return [
        'total_count' => $totalCount,
        'recent' => $recent,
    ];
}

function qr_build_class_session_payload(PDO $pdo, array $sessionRow): array
{
    $signedToken = sign_class_qr_token($pdo, (string) $sessionRow['session_token']);
    $checkinUrl = app_base_url() . '/class-checkin.php?token=' . rawurlencode($signedToken);
    $remainingSeconds = isset($sessionRow['remaining_seconds'])
        ? max(0, (int) $sessionRow['remaining_seconds'])
        : max(0, (strtotime((string) $sessionRow['expires_at']) ?: time()) - time());
    $checkins = qr_fetch_today_checkins(
        $pdo,
        (string) $sessionRow['activity'],
        (string) $sessionRow['session_date']
    );

    return [
        'active' => true,
        'session_id' => (int) $sessionRow['id'],
        'activity' => (string) $sessionRow['activity'],
        'session_date' => (string) $sessionRow['session_date'],
        'training_type' => (string) $sessionRow['training_type'],
        'expires_at' => (string) $sessionRow['expires_at'],
        'remaining_seconds' => $remainingSeconds,
        'signed_token' => $signedToken,
        'checkin_url' => $checkinUrl,
        'checkin_count' => $checkins['total_count'],
        'recent_checkins' => $checkins['recent'],
    ];
}

$apiAction = (string) ($_GET['api'] ?? '');
$isApiRequest = in_array(
    $apiAction,
    ['csrf', 'scan', 'create_class_qr', 'class_qr_status', 'close_class_qr'],
    true
);
if ($apiAction !== '' && !$isApiRequest) {
    qr_json_response(404, ['error' => 'This QR attendance action is unavailable.']);
}
if (empty($_SESSION['user'])) {
    if ($isApiRequest) {
        qr_json_response(401, ['error' => 'Sign in before using QR attendance.']);
    }
    require_login();
}
if (!in_array((string) ($_SESSION['user']['role'] ?? ''), ['admin', 'coach'], true)) {
    if ($isApiRequest) {
        qr_json_response(403, ['error' => 'Only administrators and coaches can record attendance.']);
    }
    http_response_code(403);
    exit('Only administrators and coaches can record attendance.');
}

if ($isApiRequest) {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    if ($apiAction === 'csrf' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        qr_json_response(200, ['csrf_token' => $_SESSION['csrf_token']]);
    }

    if ($apiAction === 'class_qr_status' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        try {
            $pdo = db();
            ensure_class_qr_infrastructure($pdo);
            ensure_attendance_unique_key($pdo);
            $today = date('Y-m-d');
            $stmt = $pdo->prepare(
                'SELECT id, session_token, activity, session_date, training_type, expires_at,
                        TIMESTAMPDIFF(SECOND, NOW(), expires_at) AS remaining_seconds
                 FROM class_qr_sessions
                 WHERE session_date = ?
                   AND revoked_at IS NULL
                   AND expires_at > NOW()
                 ORDER BY id DESC
                 LIMIT 1'
            );
            $stmt->execute([$today]);
            $activeSession = $stmt->fetch();
            if (!$activeSession) {
                qr_json_response(200, ['active' => false]);
            }
            qr_json_response(200, qr_build_class_session_payload($pdo, $activeSession));
        } catch (Throwable $exception) {
            error_log('Class QR status lookup failed: ' . $exception->getMessage());
            qr_json_response(500, ['error' => 'Unable to load active training class QR status.']);
        }
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        qr_json_response(405, ['error' => 'Unsupported request.']);
    }
    if (!hash_equals($_SESSION['csrf_token'], (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        qr_json_response(403, ['error' => 'Security token expired. Reload the page and try again.']);
    }

    if ($apiAction === 'close_class_qr') {
        try {
            $pdo = db();
            ensure_class_qr_infrastructure($pdo);
            $pdo->exec(
                'UPDATE class_qr_sessions
                 SET revoked_at = NOW()
                 WHERE revoked_at IS NULL AND expires_at > NOW()'
            );
            qr_json_response(200, [
                'active' => false,
                'message' => 'Training class QR check-in has been closed.',
            ]);
        } catch (Throwable $exception) {
            error_log('Class QR close failed: ' . $exception->getMessage());
            qr_json_response(500, ['error' => 'Unable to close the training class QR code.']);
        }
    }

    if ($apiAction === 'create_class_qr') {
        try {
            $input = json_decode((string) file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($input)) {
                throw new InvalidArgumentException('Invalid class QR request.');
            }
            $activity = (string) ($input['activity'] ?? 'Training');
            if (!in_array($activity, ['Training', 'Competition', 'Belt Grading'], true)) {
                throw new InvalidArgumentException('Choose a valid attendance activity.');
            }
            $trainingType = (string) ($input['training_type'] ?? 'Regular');
            if (!in_array($trainingType, TRAINING_TYPES, true)) {
                $trainingType = 'Regular';
            }
            $durationMinutes = (int) ($input['duration_minutes'] ?? 2);
            if (!in_array($durationMinutes, [2, 5, 15, 30, 60], true)) {
                $durationMinutes = 2;
            }
            $isRotation = !empty($input['is_rotation']);

            $pdo = db();
            ensure_class_qr_infrastructure($pdo);
            ensure_attendance_unique_key($pdo);
            $today = date('Y-m-d');
            if ($activity === 'Training') {
                ensure_recurring_training_sessions($pdo);
                $registerSession = $pdo->prepare(
                    'INSERT INTO training_sessions (session_date, training_type)
                     VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE training_type = VALUES(training_type)'
                );
                $registerSession->execute([$today, $trainingType]);
            }

            $pdo->beginTransaction();
            if ($isRotation) {
                $pdo->exec(
                    'UPDATE class_qr_sessions
                     SET expires_at = LEAST(expires_at, DATE_ADD(NOW(), INTERVAL 15 SECOND))
                     WHERE revoked_at IS NULL AND expires_at > NOW()'
                );
            } else {
                $pdo->exec(
                    'UPDATE class_qr_sessions
                     SET revoked_at = NOW()
                     WHERE revoked_at IS NULL AND expires_at > NOW()'
                );
            }

            $sessionToken = bin2hex(random_bytes(16));
            $createdBy = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : null;

            $insert = $pdo->prepare(
                'INSERT INTO class_qr_sessions (session_token, activity, session_date, training_type, created_by, expires_at)
                 VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE))'
            );
            $insert->execute([$sessionToken, $activity, $today, $trainingType, $createdBy, $durationMinutes]);
            $sessionId = (int) $pdo->lastInsertId();
            $fetchCreated = $pdo->prepare(
                'SELECT id, session_token, activity, session_date, training_type, expires_at,
                        TIMESTAMPDIFF(SECOND, NOW(), expires_at) AS remaining_seconds
                 FROM class_qr_sessions WHERE id = ?'
            );
            $fetchCreated->execute([$sessionId]);
            $createdRow = $fetchCreated->fetch();
            $pdo->commit();

            $payload = qr_build_class_session_payload($pdo, $createdRow);
            $payload['duration_minutes'] = $durationMinutes;
            $payload['message'] = $isRotation
                ? "QR code automatically refreshed (valid for {$durationMinutes} minutes)."
                : "Training class QR code is live (auto-refreshes every {$durationMinutes} minutes).";
            qr_json_response(200, $payload);
        } catch (InvalidArgumentException $exception) {
            qr_json_response(422, ['error' => $exception->getMessage()]);
        } catch (JsonException $exception) {
            qr_json_response(400, ['error' => 'The class QR request was not valid JSON.']);
        } catch (Throwable $exception) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Class QR creation failed: ' . $exception->getMessage());
            qr_json_response(500, ['error' => 'Could not generate the training class QR code.']);
        }
    }

    if ($apiAction !== 'scan') {
        qr_json_response(405, ['error' => 'Unsupported request.']);
    }

    try {
        $input = json_decode((string) file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($input)) {
            throw new InvalidArgumentException('Invalid scan request.');
        }
        $qrToken = (string) ($input['qr_token'] ?? '');
        $activity = (string) ($input['activity'] ?? '');
        if (!preg_match('/\A[a-f0-9]{64}\z/i', $qrToken)) {
            throw new InvalidArgumentException('This QR code is not a valid student credential.');
        }
        if (!in_array($activity, ['Training', 'Competition', 'Belt Grading'], true)) {
            throw new InvalidArgumentException('Choose a valid attendance activity.');
        }

        $pdo = db();
        ensure_student_account_links($pdo);
        ensure_student_qr_tokens($pdo);
        ensure_attendance_unique_key($pdo);
        if ($activity === 'Training') {
            ensure_recurring_training_sessions($pdo);
        }
        $pdo->beginTransaction();
        $studentStmt = $pdo->prepare(
            "SELECT id, full_name, student_code FROM students
             WHERE qr_token = ? AND account_status = 'active' FOR UPDATE"
        );
        $studentStmt->execute([$qrToken]);
        $student = $studentStmt->fetch();
        if (!$student) {
            $pdo->rollBack();
            qr_json_response(404, ['error' => 'No student matches this QR code.']);
        }

        $attendedOn = date('Y-m-d');
        if ($activity === 'Training') {
            $sessionStmt = $pdo->prepare('SELECT COUNT(*) FROM training_sessions WHERE session_date = ?');
            $sessionStmt->execute([$attendedOn]);
            if ((int) $sessionStmt->fetchColumn() === 0) {
                $pdo->rollBack();
                qr_json_response(422, ['error' => 'No training session is registered for today.']);
            }
        }

        $duplicateStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM attendance WHERE student_id = ? AND activity = ? AND attended_on = ?'
        );
        $duplicateStmt->execute([(int) $student['id'], $activity, $attendedOn]);
        if ((int) $duplicateStmt->fetchColumn() > 0) {
            $pdo->rollBack();
            qr_json_response(409, ['error' => 'Attendance for this student and activity is already recorded today.']);
        }

        $insert = $pdo->prepare(
            'INSERT INTO attendance (student_id, activity, attended_on) VALUES (?, ?, ?)'
        );
        $insert->execute([(int) $student['id'], $activity, $attendedOn]);
        $pdo->commit();
        qr_json_response(200, [
            'message' => 'Attendance recorded.',
            'student_name' => (string) $student['full_name'],
            'student_code' => (string) $student['student_code'],
            'activity' => $activity,
            'attended_on' => $attendedOn,
        ]);
    } catch (InvalidArgumentException $exception) {
        qr_json_response(422, ['error' => $exception->getMessage()]);
    } catch (JsonException $exception) {
        qr_json_response(400, ['error' => 'The scan request was not valid JSON.']);
    } catch (Throwable $exception) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('QR attendance request failed: ' . $exception->getMessage());
        qr_json_response(500, ['error' => 'Attendance could not be saved. Check the server log and try again.']);
    }
}

try {
    $pdo = db();
    ensure_student_qr_tokens($pdo);
    ensure_attendance_unique_key($pdo);
    ensure_class_qr_infrastructure($pdo);
} catch (Throwable $exception) {
    error_log('QR attendance setup failed: ' . $exception->getMessage());
    http_response_code(500);
    exit('QR attendance is unavailable. Check the database setup and server log.');
}

$isLocalhostHost = in_array(strtolower((string) ($_SERVER['SERVER_NAME'] ?? '')), ['localhost', '127.0.0.1'], true);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>QR Attendance | Taekwondo Student Management</title>
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="attendance.css">
</head>
<body data-page="qr">
  <div class="app">
    <?php render_sidebar('qr'); ?>
    <main class="main">
      <header class="topbar">
        <div class="topbar-title"><div class="eyebrow">ACADEMY PORTAL</div><h1>QR Attendance</h1></div>
        <div class="user"><?= e(ucfirst((string) $_SESSION['user']['role'])) ?></div>
      </header>
      <section class="content">
        <div class="container">
          <div class="page-intro attendance-intro">
            <div>
              <span class="attendance-kicker">DAILY CHECK-IN</span>
              <h2>Attendance station</h2>
              <p class="muted">Use Method 1 to scan each student's ID QR with the staff camera, or switch to Method 2 to display a live Training Class QR code whenever the computer camera, scanner, or IoT device is unavailable.</p>
            </div>
            <span class="attendance-intro-badge"><span aria-hidden="true"></span> DUAL QR MODES</span>
          </div>

          <div class="grid grid-2 attendance-methods section-gap">
            <div class="card attendance-primary-card">
              <div class="attendance-card-header">
                <div>
                  <span class="attendance-step">METHOD 1 · PRIMARY</span>
                  <div class="card-title">Scan student ID QR</div>
                </div>
                <span class="attendance-chip">Staff camera</span>
              </div>
              <p class="muted">Scan each student's ID card using this computer's camera or connected scanner.</p>
              <div class="attendance-scan-controls">
                <div class="field attendance-activity-field">
                  <label for="activity">Activity</label>
                  <select id="activity">
                    <option value="Training">Training</option>
                    <option value="Competition">Competition</option>
                    <option value="Belt Grading">Belt Grading</option>
                  </select>
                </div>
                <button id="scanner-button" class="btn btn-primary" type="button" disabled>Start camera</button>
              </div>
              <p id="scan-status" class="notice notice-yellow" role="status" aria-live="polite">Preparing secure scanner…</p>
              <div class="scanner-frame">
                <div id="qr-reader" class="scanner" aria-label="Camera QR scanner"></div>
                <div id="scanner-idle" class="scanner-idle" aria-hidden="true">
                  <span class="scanner-idle-icon" aria-hidden="true">
                    <svg viewBox="0 0 48 48" focusable="false">
                      <path d="M17 8H9a2 2 0 0 0-2 2v8m24-10h8a2 2 0 0 1 2 2v8M7 30v8a2 2 0 0 0 2 2h8m24-10v8a2 2 0 0 1-2 2h-8" />
                      <circle cx="24" cy="24" r="8" />
                    </svg>
                  </span>
                  <strong>Camera viewfinder</strong>
                  <span>Start the camera, then place a student's QR inside the frame.</span>
                </div>
              </div>
              <p class="attendance-footnote">Camera access needs permission and HTTPS or localhost. Training attendance needs a session registered for today.</p>
            </div>

            <div class="card attendance-backup-card" id="class-qr-card">
              <div class="attendance-card-header">
                <div>
                  <span class="attendance-step">METHOD 2 · BACKUP (NO CAMERA / SCANNER)</span>
                  <div class="card-title">Show training class QR</div>
                </div>
                <span class="attendance-chip attendance-chip-backup">Student scan</span>
              </div>
              <p class="muted">When the computer camera, scanner, or IoT device has a problem, show a signed, time-limited QR code for today's training class so students can scan it to check in.</p>

              <div class="class-qr-controls">
                <div class="field">
                  <label for="class-qr-activity">Activity</label>
                  <select id="class-qr-activity">
                    <option value="Training">Training</option>
                    <option value="Competition">Competition</option>
                    <option value="Belt Grading">Belt Grading</option>
                  </select>
                </div>
                <div class="field" id="class-qr-type-wrap">
                  <label for="class-qr-type">Class type</label>
                  <select id="class-qr-type">
                    <?php foreach (TRAINING_TYPES as $tType): ?>
                      <option value="<?= e($tType) ?>"><?= e($tType) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="field">
                  <label for="class-qr-duration">Auto-refresh interval</label>
                  <select id="class-qr-duration">
                    <option value="2" selected>Every 2 minutes (Recommended)</option>
                    <option value="5">Every 5 minutes</option>
                    <option value="15">Every 15 minutes</option>
                    <option value="30">Every 30 minutes</option>
                  </select>
                </div>
              </div>

              <div class="class-qr-actions">
                <button id="class-qr-generate" class="btn btn-primary" type="button" disabled>Show class QR</button>
                <button id="class-qr-fullscreen" class="btn btn-secondary" type="button" hidden>Fullscreen display</button>
                <button id="class-qr-copy" class="btn btn-secondary" type="button" hidden>Copy link</button>
                <button id="class-qr-close" class="btn btn-secondary" type="button" hidden>Close QR</button>
              </div>

              <p id="class-qr-status" class="notice notice-yellow" role="status" aria-live="polite">Checking active training class QR…</p>

              <div class="class-qr-stage" id="class-qr-stage">
                <div id="class-qr-idle" class="class-qr-idle">
                  <span class="scanner-idle-icon" aria-hidden="true">
                    <svg viewBox="0 0 48 48" focusable="false">
                      <rect x="8" y="8" width="12" height="12" rx="2" />
                      <rect x="28" y="8" width="12" height="12" rx="2" />
                      <rect x="8" y="28" width="12" height="12" rx="2" />
                      <path d="M28 28h5v5h-5zm7 7h5v5h-5zm-7 3h3v2h-3zm7-10h5v3h-5z" />
                    </svg>
                  </span>
                  <strong>Training class QR not active</strong>
                  <span>Click <b>Show class QR</b> to display a signed check-in QR code for students. Today's training session is registered automatically if needed.</span>
                </div>

                <div id="class-qr-active" class="class-qr-active" hidden>
                  <div class="class-qr-meta">
                    <span id="class-qr-meta-label" class="class-qr-pill">Training · Regular</span>
                    <span id="class-qr-countdown" class="class-qr-pill class-qr-pill-timer">New QR in 02:00</span>
                    <span id="class-qr-count" class="class-qr-pill class-qr-pill-count">0 checked in</span>
                  </div>
                  <div class="class-qr-box">
                    <div id="class-qr-canvas" class="class-qr-canvas" role="img" aria-label="Training class check-in QR code"></div>
                  </div>
                  <div class="class-qr-url-row">
                    <code id="class-qr-url"></code>
                  </div>
                </div>
              </div>

              <div id="class-qr-feed-wrap" class="class-qr-feed-wrap" hidden>
                <div class="class-qr-feed-title">Today's check-ins (live)</div>
                <div id="class-qr-feed" class="class-qr-feed"></div>
              </div>

              <p class="attendance-footnote">
                Students scan this QR with their phone camera or from <strong>Class QR Check-In</strong> in the Student Portal.
                <?php if ($isLocalhostHost): ?>
                  When students scan from mobile phones on the same Wi-Fi, open this portal using your computer's LAN IP (e.g. <code>http://192.168.x.x:8000</code>) instead of <code>localhost</code>.
                <?php endif; ?>
              </p>
            </div>
          </div>

          <div class="card attendance-result-card section-gap">
            <div class="attendance-result-heading">
              <div>
                <span class="attendance-step">LATEST SCAN</span>
                <div class="card-title">Attendance result</div>
              </div>
              <a class="btn btn-secondary" href="module.php?type=attendance">Manual attendance</a>
            </div>
            <div id="scan-result" class="empty-state large" role="status" aria-live="polite">
              <strong>Ready to verify</strong>
              <span>The student's name and attendance status will appear here after a scan.</span>
            </div>
          </div>
        </div>
      </section>
    </main>
  </div>

  <div id="class-qr-modal" class="class-qr-modal" role="dialog" aria-modal="true" aria-labelledby="class-qr-modal-title" hidden>
    <div class="class-qr-modal-panel">
      <div class="class-qr-modal-head">
        <div>
          <span class="attendance-kicker">TRAINING CLASS CHECK-IN</span>
          <h2 id="class-qr-modal-title">Scan to record attendance</h2>
        </div>
        <button id="class-qr-modal-close" class="btn btn-secondary" type="button">Exit fullscreen</button>
      </div>
      <div class="class-qr-modal-meta">
        <span id="class-qr-modal-label" class="class-qr-pill">Training · Regular</span>
        <span id="class-qr-modal-timer" class="class-qr-pill class-qr-pill-timer">New QR in 02:00</span>
        <span id="class-qr-modal-count" class="class-qr-pill class-qr-pill-count">0 checked in</span>
      </div>
      <div class="class-qr-modal-box">
        <div id="class-qr-modal-canvas" role="img" aria-label="Fullscreen training class QR code"></div>
      </div>
      <p class="muted">Point your phone camera at this QR code (or open <strong>Class QR Check-In</strong> in your Student Portal) and sign in to mark yourself present.</p>
    </div>
  </div>

  <script src="app.js"></script>
  <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
  <script src="attendance.js"></script>
</body>
</html>
