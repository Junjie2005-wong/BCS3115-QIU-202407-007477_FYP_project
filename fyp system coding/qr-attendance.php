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

$apiAction = (string) ($_GET['api'] ?? '');
$isApiRequest = in_array($apiAction, ['csrf', 'scan'], true);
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
    if ($apiAction !== 'scan' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        qr_json_response(405, ['error' => 'Unsupported request.']);
    }
    if (!hash_equals($_SESSION['csrf_token'], (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        qr_json_response(403, ['error' => 'Security token expired. Reload the page and try again.']);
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
} catch (Throwable $exception) {
    error_log('QR attendance setup failed: ' . $exception->getMessage());
    http_response_code(500);
    exit('QR attendance is unavailable. Check the database setup and server log.');
}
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
              <p class="muted">Staff scan each student's ID QR to record attendance. Students can review attendance records but cannot submit or change them.</p>
            </div>
            <span class="attendance-intro-badge"><span aria-hidden="true"></span> CAMERA-FIRST</span>
          </div>
          <div class="grid grid-2 attendance-methods section-gap">
            <div class="card attendance-primary-card">
              <div class="attendance-card-header">
                <div>
                  <span class="attendance-step">PRIMARY METHOD</span>
                  <div class="card-title">Scan student ID QR</div>
                </div>
                <span class="attendance-chip">Staff camera</span>
              </div>
              <p class="muted">Scan each student's ID card using this device's camera.</p>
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
  <script src="app.js"></script>
  <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
  <script src="attendance.js"></script>
</body>
</html>
