<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
start_app_session();

function checkin_json_response(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode($payload, JSON_THROW_ON_ERROR);
    exit;
}

function process_student_class_checkin(PDO $pdo, int $studentId, string $rawToken, bool $fromLoginReturn = false): array
{
    ensure_student_account_links($pdo);
    ensure_attendance_unique_key($pdo);
    ensure_class_qr_infrastructure($pdo);

    $signedToken = extract_class_qr_token_from_input($rawToken);
    $sessionToken = verify_signed_class_qr_token($pdo, $signedToken);
    if ($sessionToken === null) {
        return [
            'ok' => false,
            'http_status' => 422,
            'code' => 'invalid',
            'title' => 'Invalid class QR code',
            'message' => 'This QR code is not a valid training class check-in code.',
        ];
    }

    $pdo->beginTransaction();
    try {
        $studentStmt = $pdo->prepare(
            "SELECT id, full_name, student_code FROM students
             WHERE id = ? AND account_status = 'active' FOR UPDATE"
        );
        $studentStmt->execute([$studentId]);
        $student = $studentStmt->fetch();
        if (!$student) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'http_status' => 403,
                'code' => 'inactive_student',
                'title' => 'Account not active',
                'message' => 'Your student profile is not active. Please contact academy staff.',
            ];
        }

        $qrStmt = $pdo->prepare(
            'SELECT id, activity, session_date, training_type, expires_at, revoked_at,
                    (expires_at <= NOW()) AS is_expired,
                    (DATE_ADD(expires_at, INTERVAL 2 MINUTE) <= NOW()) AS is_past_login_grace
             FROM class_qr_sessions
             WHERE session_token = ?
             LIMIT 1'
        );
        $qrStmt->execute([$sessionToken]);
        $qrSession = $qrStmt->fetch();
        if (!$qrSession) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'http_status' => 404,
                'code' => 'not_found',
                'title' => 'Class QR not found',
                'message' => 'No active training class matches this QR code.',
            ];
        }
        if ($qrSession['revoked_at'] !== null) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'http_status' => 410,
                'code' => 'closed',
                'title' => 'Class check-in closed',
                'message' => 'The coach has closed this training class QR code.',
            ];
        }
        $expired = $fromLoginReturn
            ? ((int) $qrSession['is_past_login_grace'] === 1)
            : ((int) $qrSession['is_expired'] === 1);
        if ($expired) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'http_status' => 410,
                'code' => 'expired',
                'title' => 'Class QR expired',
                'message' => 'This training class QR code has expired (valid for 2 minutes). Please scan the new QR code on screen.',
            ];
        }

        $activity = (string) $qrSession['activity'];
        $attendedOn = (string) $qrSession['session_date'];
        $trainingType = (string) $qrSession['training_type'];

        if ($activity === 'Training') {
            $regSession = $pdo->prepare(
                'INSERT IGNORE INTO training_sessions (session_date, training_type) VALUES (?, ?)'
            );
            $regSession->execute([$attendedOn, $trainingType]);
        }

        $dupStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM attendance WHERE student_id = ? AND activity = ? AND attended_on = ?'
        );
        $dupStmt->execute([(int) $student['id'], $activity, $attendedOn]);
        if ((int) $dupStmt->fetchColumn() > 0) {
            $pdo->rollBack();
            return [
                'ok' => true,
                'already_recorded' => true,
                'http_status' => 200,
                'code' => 'already_recorded',
                'title' => 'Attendance already recorded',
                'message' => sprintf(
                    '%s (%s) is already marked present for %s on %s.',
                    (string) $student['full_name'],
                    (string) $student['student_code'],
                    $activity,
                    $attendedOn
                ),
                'student_name' => (string) $student['full_name'],
                'student_code' => (string) $student['student_code'],
                'activity' => $activity,
                'attended_on' => $attendedOn,
            ];
        }

        $insert = $pdo->prepare(
            'INSERT INTO attendance (student_id, activity, attended_on) VALUES (?, ?, ?)'
        );
        $insert->execute([(int) $student['id'], $activity, $attendedOn]);
        $pdo->commit();

        return [
            'ok' => true,
            'already_recorded' => false,
            'http_status' => 200,
            'code' => 'recorded',
            'title' => 'Attendance recorded!',
            'message' => sprintf(
                '%s (%s) checked in for %s on %s.',
                (string) $student['full_name'],
                (string) $student['student_code'],
                $activity === 'Training' ? "Training ({$trainingType})" : $activity,
                $attendedOn
            ),
            'student_name' => (string) $student['full_name'],
            'student_code' => (string) $student['student_code'],
            'activity' => $activity,
            'attended_on' => $attendedOn,
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Student class QR check-in failed: ' . $exception->getMessage());
        return [
            'ok' => false,
            'http_status' => 500,
            'code' => 'server_error',
            'title' => 'Check-in failed',
            'message' => 'Attendance could not be saved right now. Please try again or inform your coach.',
        ];
    }
}

$incomingToken = trim((string) ($_GET['token'] ?? ''));
$apiAction = (string) ($_GET['api'] ?? '');

if (empty($_SESSION['user'])) {
    if ($apiAction !== '') {
        checkin_json_response(401, ['error' => 'Sign in with your student account first.']);
    }
    if ($incomingToken !== '') {
        $_SESSION['pending_class_checkin_token'] = $incomingToken;
        $_SESSION['pending_class_checkin_from_login'] = true;
        header('Location: Login.php?checkin=1');
        exit;
    }
    require_login();
}

require_login();
$role = (string) ($_SESSION['user']['role'] ?? '');
$studentId = isset($_SESSION['user']['student_id']) ? (int) $_SESSION['user']['student_id'] : 0;
$isStudent = $role === 'student' && $studentId > 0;
$csrfToken = csrf_token();

if ($apiAction === 'checkin') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        checkin_json_response(405, ['error' => 'Unsupported request.']);
    }
    if (!verify_csrf_token((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        checkin_json_response(403, ['error' => 'Security token expired. Reload the page and try again.']);
    }
    if (!$isStudent) {
        checkin_json_response(403, ['error' => 'Only active student accounts can check in using the training class QR code.']);
    }
    try {
        $input = json_decode((string) file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
        $rawToken = is_array($input) ? (string) ($input['token'] ?? '') : '';
        $result = process_student_class_checkin(db(), $studentId, $rawToken);
        checkin_json_response((int) $result['http_status'], $result);
    } catch (JsonException $exception) {
        checkin_json_response(400, ['error' => 'Invalid check-in request.']);
    }
}

$directOutcome = null;
if ($incomingToken !== '') {
    $fromLoginReturn = !empty($_SESSION['pending_class_checkin_from_login']);
    unset($_SESSION['pending_class_checkin_token'], $_SESSION['pending_class_checkin_from_login']);
    if ($isStudent) {
        $directOutcome = process_student_class_checkin(db(), $studentId, $incomingToken, $fromLoginReturn);
    } else {
        $directOutcome = [
            'ok' => false,
            'code' => 'staff_account',
            'title' => 'Signed in as staff',
            'message' => 'This training class QR link is for student self check-in. Ask students to scan it while signed in to their student account.',
        ];
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['class_token'])) {
    if (!verify_csrf_token((string) ($_POST['csrf_token'] ?? ''))) {
        $directOutcome = [
            'ok' => false,
            'code' => 'csrf',
            'title' => 'Session expired',
            'message' => 'Security token expired. Please try submitting the code again.',
        ];
    } elseif ($isStudent) {
        $directOutcome = process_student_class_checkin(db(), $studentId, (string) $_POST['class_token']);
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Class QR Check-In | Taekwondo Student Management</title>
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="attendance.css">
</head>
<body class="page-attendance" data-page="checkin">
  <div class="app">
    <?php render_sidebar($isStudent ? 'checkin' : 'qr'); ?>
    <main class="main">
      <header class="topbar">
        <div class="topbar-title"><div class="eyebrow">STUDENT PORTAL</div><h1>Class QR Check-In</h1></div>
        <div class="user"><?= e(ucfirst($role)) ?></div>
      </header>
      <section class="content">
        <div class="container">
          <div class="page-intro attendance-intro">
            <div>
              <span class="attendance-kicker">BACKUP ATTENDANCE CHECK-IN</span>
              <h2>Scan training class QR code</h2>
              <p class="muted">When your coach displays a Training Class QR code on screen, scan it here (or with your phone camera) to mark your attendance for today's class.</p>
            </div>
            <span class="attendance-intro-badge"><span aria-hidden="true"></span> STUDENT CHECK-IN</span>
          </div>

          <?php if ($directOutcome !== null): ?>
            <div class="card section-gap" style="border-top:4px solid <?= !empty($directOutcome['ok']) ? '#2e8b57' : 'var(--gold)' ?>">
              <div class="notice <?= !empty($directOutcome['ok']) ? 'notice-green' : 'notice-yellow' ?>" role="status" style="margin:0 0 12px">
                <strong><?= e((string) $directOutcome['title']) ?></strong><br>
                <?= e((string) $directOutcome['message']) ?>
              </div>
              <div class="inline-actions">
                <a class="btn btn-primary" href="index.php">Back to dashboard</a>
                <?php if (!$isStudent): ?>
                  <a class="btn btn-secondary" href="qr-attendance.php">Open staff QR station</a>
                <?php else: ?>
                  <a class="btn btn-secondary" href="class-checkin.php">Scan another QR</a>
                <?php endif; ?>
              </div>
            </div>
          <?php endif; ?>

          <?php if ($isStudent): ?>
            <div class="grid grid-2 attendance-methods section-gap">
              <div class="card attendance-primary-card">
                <div class="attendance-card-header">
                  <div>
                    <span class="attendance-step">CAMERA SCANNER</span>
                    <div class="card-title">Scan coach's class QR</div>
                  </div>
                  <span class="attendance-chip">Student phone</span>
                </div>
                <p class="muted">Start your camera and point it at the Training Class QR code displayed by your coach.</p>
                <div class="class-qr-actions">
                  <button id="student-scan-btn" class="btn btn-primary" type="button">Start camera</button>
                </div>
                <p id="student-scan-status" class="notice notice-yellow" role="status" aria-live="polite">Ready. Click Start camera to scan today's training class QR code.</p>
                <div class="scanner-frame">
                  <div id="student-qr-reader" class="scanner" style="min-height:280px" aria-label="Student class QR scanner"></div>
                  <div id="student-scanner-idle" class="scanner-idle" aria-hidden="true">
                    <span class="scanner-idle-icon" aria-hidden="true">
                      <svg viewBox="0 0 48 48" focusable="false">
                        <path d="M17 8H9a2 2 0 0 0-2 2v8m24-10h8a2 2 0 0 1 2 2v8M7 30v8a2 2 0 0 0 2 2h8m24-10v8a2 2 0 0 1-2 2h-8" />
                        <circle cx="24" cy="24" r="8" />
                      </svg>
                    </span>
                    <strong>Point camera at class QR</strong>
                    <span>Your attendance will be saved automatically once the signed class QR is detected.</span>
                  </div>
                </div>
              </div>

              <div class="card attendance-backup-card">
                <div class="attendance-card-header">
                  <div>
                    <span class="attendance-step">MANUAL FALLBACK</span>
                    <div class="card-title">Enter check-in link or code</div>
                  </div>
                  <span class="attendance-chip attendance-chip-backup">No camera needed</span>
                </div>
                <p class="muted">If your device camera cannot open, paste the training class check-in link or signed token shared by your coach.</p>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                  <div class="field">
                    <label for="class_token">Class check-in link or token</label>
                    <input id="class_token" name="class_token" required placeholder="Paste check-in URL or token from coach">
                  </div>
                  <button class="btn btn-primary" type="submit">Record my attendance</button>
                </form>
                <div id="student-scan-result" class="empty-state large section-gap" role="status" aria-live="polite">
                  <strong>Waiting for check-in</strong>
                  <span>Your confirmation will appear here immediately after scanning or submitting.</span>
                </div>
              </div>
            </div>
          <?php elseif ($directOutcome === null): ?>
            <div class="card section-gap">
              <div class="notice notice-yellow" style="margin:0 0 12px">
                This page is for student self check-in. As staff, open the <strong>QR Attendance Station</strong> to display a Training Class QR code for students.
              </div>
              <a class="btn btn-primary" href="qr-attendance.php#class-qr-card">Go to Training Class QR display</a>
            </div>
          <?php endif; ?>
        </div>
      </section>
    </main>
  </div>
  <script src="app.js"></script>
  <?php if ($isStudent): ?>
    <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
    <script>
      document.addEventListener('DOMContentLoaded', () => {
        const readerEl = document.getElementById('student-qr-reader');
        const idleEl = document.getElementById('student-scanner-idle');
        const btn = document.getElementById('student-scan-btn');
        const statusEl = document.getElementById('student-scan-status');
        const resultEl = document.getElementById('student-scan-result');
        if (!readerEl || !btn || !statusEl || !resultEl) return;

        const csrfToken = <?= json_encode($csrfToken, JSON_THROW_ON_ERROR) ?>;
        const scanner = window.Html5Qrcode ? new Html5Qrcode(readerEl.id) : null;
        let running = false;
        let busy = false;

        const setStatus = (msg, isError = false) => {
          statusEl.textContent = msg;
          statusEl.className = `notice ${isError ? 'notice-yellow' : 'notice-green'}`;
        };

        const setResult = (title, detail) => {
          resultEl.replaceChildren();
          const h = document.createElement('strong');
          h.textContent = title;
          const s = document.createElement('span');
          s.textContent = detail;
          resultEl.append(h, s);
        };

        const stopCam = async () => {
          if (!running || !scanner) return;
          await scanner.stop();
          running = false;
          await scanner.clear();
          if (idleEl) idleEl.hidden = false;
          btn.textContent = 'Start camera';
        };

        const submitToken = async rawValue => {
          if (busy) return;
          busy = true;
          btn.disabled = true;
          try {
            await stopCam();
            setStatus('Class QR detected. Recording attendance…', false);
            const res = await fetch('class-checkin.php?api=checkin', {
              method: 'POST',
              credentials: 'same-origin',
              headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken
              },
              body: JSON.stringify({ token: rawValue })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
              throw new Error(data.message || data.error || 'Could not record attendance.');
            }
            setStatus(data.title || 'Attendance recorded!', false);
            setResult(data.title || 'Attendance recorded!', data.message || '');
          } catch (err) {
            setStatus(err.message || 'Invalid or expired class QR code.', true);
            setResult('Check-in not recorded', err.message || 'Please scan the active QR code again.');
          } finally {
            busy = false;
            btn.disabled = false;
          }
        };

        btn.addEventListener('click', async () => {
          if (!scanner) {
            setStatus('Camera scanner could not load. Use the link/code form on the right instead.', true);
            return;
          }
          if (running) {
            await stopCam();
            setStatus('Camera stopped.', false);
            return;
          }
          btn.disabled = true;
          try {
            await scanner.start(
              { facingMode: 'environment' },
              { fps: 10, qrbox: { width: 240, height: 240 } },
              decoded => { void submitToken(decoded); },
              () => {}
            );
            running = true;
            if (idleEl) idleEl.hidden = true;
            btn.textContent = 'Stop camera';
            setStatus('Camera on. Point at your coach\'s Training Class QR code.', false);
          } catch (err) {
            setStatus('Camera permission denied or unavailable. Paste the link/code on the right instead.', true);
          } finally {
            btn.disabled = false;
          }
        });
      });
    </script>
  <?php endif; ?>
</body>
</html>
