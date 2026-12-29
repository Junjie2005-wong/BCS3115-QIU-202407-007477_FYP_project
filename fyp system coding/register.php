<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
start_app_session();

if (!empty($_SESSION['user'])) {
    $role = (string) ($_SESSION['user']['role'] ?? '');
    header('Location: ' . ($role === 'student' ? 'student_dashboard.php' : 'admin_dashboard.php'));
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$values = ['full_name' => '', 'email' => '', 'phone' => '', 'emergency_contact' => ''];
$error = '';
$success = '';
$studentCode = '';
$emailSent = false;
if (isset($_GET['submitted'], $_SESSION['registration_complete'])) {
    $registration = $_SESSION['registration_complete'];
    $emailSent = (bool) ($registration['email_sent'] ?? false);
    $success = $emailSent
        ? 'Account created. A confirmation email was sent to your registered email address. Your registration is waiting for staff approval.'
        : 'Account created, but the confirmation email could not be sent. Your registration is waiting for staff approval; please contact academy staff.';
    $studentCode = (string) $registration['student_code'];
    unset($_SESSION['registration_complete']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($values as $field => $_) {
        $values[$field] = trim((string) ($_POST[$field] ?? ''));
    }
    $values['email'] = strtolower($values['email']);
    $password = (string) ($_POST['password'] ?? '');
    $passwordCharacterCount = preg_match_all('/./us', $password, $passwordCharacters);
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    if (!hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
        $error = 'Your form expired. Reload the page and try again.';
    } elseif (!preg_match('/\A.{1,150}\z/us', $values['full_name'])) {
        $error = 'Enter your full name using no more than 150 characters.';
    } elseif (strlen($values['email']) > 150 || !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a valid email address.';
    } elseif ($values['phone'] === '' || strlen($values['phone']) > 40) {
        $error = 'Enter a phone number using no more than 40 characters.';
    } elseif (strlen($values['emergency_contact']) > 80) {
        $error = 'Emergency contact details must be 80 characters or fewer.';
    } elseif ($passwordCharacterCount === false || $passwordCharacterCount <= 8 || strlen($password) > 72) {
        $error = 'Your password must be more than 8 characters and no more than 72 bytes.';
    } elseif (!preg_match('/\p{L}/u', $password) || !preg_match('/[^\p{L}\p{N}\s]/u', $password)) {
        $error = 'Your password must include at least one letter and one special symbol.';
    } elseif ($password !== $confirmPassword) {
        $error = 'The passwords do not match.';
    } else {
        try {
            $pdo = db();
            ensure_student_account_links($pdo);
            ensure_student_qr_tokens($pdo);

            $duplicate = $pdo->prepare(
                'SELECT
                    (SELECT COUNT(*) FROM app_users WHERE username = ?) +
                    (SELECT COUNT(*) FROM students WHERE email = ?) AS matches_found'
            );
            $duplicate->execute([$values['email'], $values['email']]);
            if ((int) $duplicate->fetchColumn() > 0) {
                $error = 'An account with this email is already registered. Log in or contact academy staff.';
            } else {
                $studentCode = 'TKD-' . strtoupper(bin2hex(random_bytes(6)));
                $pdo->beginTransaction();
                try {
                    $student = $pdo->prepare(
                        "INSERT INTO students
                            (full_name, student_code, email, phone, emergency_contact, account_status, qr_token)
                         VALUES (?, ?, ?, ?, ?, 'pending', ?)"
                    );
                    $student->execute([
                        $values['full_name'],
                        $studentCode,
                        $values['email'],
                        $values['phone'],
                        $values['emergency_contact'] ?: null,
                        bin2hex(random_bytes(32)),
                    ]);
                    $studentId = (int) $pdo->lastInsertId();

                    $account = $pdo->prepare(
                        "INSERT INTO app_users (username, password_hash, role, student_id, status)
                         VALUES (?, ?, 'student', ?, 'pending')"
                    );
                    $account->execute([
                        $values['email'],
                        password_hash($password, PASSWORD_DEFAULT),
                        $studentId,
                    ]);
                    $pdo->commit();
                } catch (Throwable $exception) {
                    $pdo->rollBack();
                    throw $exception;
                }

                $emailSent = false;
                try {
                    require_once __DIR__ . '/registration_email.php';
                    send_registration_pending_email($values['email'], $values['full_name']);
                    $emailSent = true;
                } catch (Throwable $exception) {
                    error_log('Student registration confirmation email failed: ' . $exception->getMessage());
                }

                $_SESSION['registration_complete'] = [
                    'student_code' => $studentCode,
                    'email_sent' => $emailSent,
                ];
                header('Location: register.php?submitted=1');
                exit;
            }
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                $error = 'An account with this email is already registered. Log in or contact academy staff.';
            } else {
                error_log('Student registration database operation failed.');
                $error = 'Registration is temporarily unavailable. Please try again later.';
            }
        } catch (Throwable $exception) {
            error_log('Student registration failed.');
            $error = 'Registration is temporarily unavailable. Please try again later.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Student Registration | Taekwondo Student Management System</title>
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="login.css">
</head>
<body class="login-page">
  <main class="login-card login-shell login-single register-card">
    <div class="belt-strip-mini" aria-hidden="true">
      <span class="bs-white"></span><span class="bs-yellow"></span><span class="bs-green"></span>
      <span class="bs-blue"></span><span class="bs-red"></span><span class="bs-black"></span>
    </div>
    <a class="login-back" href="Login.php">&larr; Back to log in</a>
    <div class="brand login-brand">TAEKWONDO<br><span>STUDENT MANAGEMENT SYSTEM</span></div>
    <div class="eyebrow">STUDENT REGISTRATION</div>
    <h1>Create your account</h1>
    <p class="muted">Student accounts are reviewed by academy staff before access is enabled.</p>
    <?php if ($success): ?>
      <div class="notice notice-<?= $emailSent ? 'green' : 'yellow' ?>" role="status">
        <?= e($success) ?><br>
        Your student ID is <strong><?= e($studentCode) ?></strong>.
        <a href="Login.php" style="text-decoration:underline;font-weight:700">Go to log in &rarr;</a>
      </div>
    <?php else: ?>
      <?php if ($error): ?><div class="notice notice-yellow" role="alert"><?= e($error) ?></div><?php endif; ?>
      <a class="google-signin-button" href="google_login.php?mode=register">
        <svg class="google-signin-icon" viewBox="0 0 48 48" aria-hidden="true">
          <path fill="#4285F4" d="M43.6 24.5c0-1.4-.1-2.8-.4-4.1H24v7.8h11a9.4 9.4 0 0 1-4.1 6.2v5.1h6.7c3.9-3.6 6-8.8 6-15Z"/>
          <path fill="#34A853" d="M24 44c5.5 0 10.1-1.8 13.5-4.9l-6.7-5.1c-1.8 1.2-4 1.9-6.8 1.9-5.2 0-9.6-3.5-11.2-8.2H5.9v5.2A20 20 0 0 0 24 44Z"/>
          <path fill="#FBBC05" d="M12.8 27.7a12 12 0 0 1 0-7.4v-5.2H5.9a20 20 0 0 0 0 17.8l6.9-5.2Z"/>
          <path fill="#EA4335" d="M24 12.1c3 0 5.7 1 7.8 3.1l5.8-5.8A19.4 19.4 0 0 0 24 4 20 20 0 0 0 5.9 15.1l6.9 5.2c1.6-4.7 6-8.2 11.2-8.2Z"/>
        </svg>
        <span>Register with Google</span>
      </a>
      <p class="google-signin-note">Uses your verified Google name and email to create a pending student profile.</p>
      <div class="google-signin-divider"><span>or register with email</span></div>
      <form method="post" action="register.php">
        <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">
        <div class="form-grid-2">
          <div class="field">
            <label for="full_name">Full name</label>
            <input id="full_name" name="full_name" maxlength="150" required autocomplete="name" value="<?= e($values['full_name']) ?>">
          </div>
          <div class="field">
            <label for="email">Email address <span class="field-hint">(login)</span></label>
            <input id="email" name="email" type="email" maxlength="150" required autocomplete="email" value="<?= e($values['email']) ?>">
          </div>
          <div class="field">
            <label for="phone">Phone number</label>
            <input id="phone" name="phone" type="tel" maxlength="40" required autocomplete="tel" value="<?= e($values['phone']) ?>">
          </div>
          <div class="field">
            <label for="emergency_contact">Emergency contact <span class="field-hint">(optional)</span></label>
            <input id="emergency_contact" name="emergency_contact" maxlength="80" autocomplete="off" placeholder="Name and phone" value="<?= e($values['emergency_contact']) ?>">
          </div>
        </div>
        <div class="field">
          <label for="password">Password <span class="field-hint">(more than 8 characters)</span></label>
          <div class="password-control">
            <input id="password" name="password" type="password" minlength="9" maxlength="72" required autocomplete="new-password">
            <button class="password-toggle" type="button" aria-controls="password" aria-pressed="false">Show</button>
          </div>
          <div class="pw-strength" aria-live="polite">
            <div class="pw-strength-bar"><span id="pw-strength-fill"></span></div>
            <small class="field-hint password-requirement" id="pw-strength-text">Use more than 8 characters, including one letter and one special symbol (e.g., ! or #).</small>
          </div>
        </div>
        <div class="field">
          <label for="confirm_password">Confirm password</label>
          <div class="password-control">
            <input id="confirm_password" name="confirm_password" type="password" minlength="9" maxlength="72" required autocomplete="new-password">
            <button class="password-toggle" type="button" aria-controls="confirm_password" aria-pressed="false">Show</button>
          </div>
        </div>
        <button class="btn btn-primary" type="submit">Register as a student</button>
      </form>
    <?php endif; ?>
    <div class="login-account-help">
      <strong>Student accounts only</strong>
      <p>Admin and coach accounts are created by system administrators. Registration does not grant management access.</p>
    </div>
  </main>
  <script src="register.js"></script>
</body>
</html>
