<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
start_app_session();

if (!empty($_SESSION['user'])) {
    $role = (string) ($_SESSION['user']['role'] ?? '');
    header('Location: ' . ($role === 'student' ? 'student_dashboard.php' : 'admin_dashboard.php'));
    exit;
}

$googleConfig = google_oauth_config();
$googleErrorCode = (string) ($_GET['google_error'] ?? '');
$googleErrorDetail = (string) ($_SESSION['google_error_detail'] ?? '');
$googleUnlinkedEmail = (string) ($_SESSION['google_unlinked_email'] ?? '');
unset($_SESSION['google_error_detail'], $_SESSION['google_unlinked_email']);

$lastIdentifier = (string) ($_SESSION['last_login_identifier'] ?? '');
$failedAttemptCount = (int) ($_SESSION['failed_attempt_count'] ?? 0);
$showForgotPrompt = !empty($_SESSION['show_forgot_password']);
$blockedEmailMasked = (string) ($_SESSION['blocked_email_masked'] ?? '');
$blockedEmailSent = !empty($_SESSION['blocked_email_sent']);
$blockedJustNow = !empty($_SESSION['blocked_just_now']);
$resetUnblocked = !empty($_SESSION['password_reset_unblocked']);
unset($_SESSION['password_reset_unblocked']);

$forgotHref = 'forgot_password.php' . ($lastIdentifier !== '' ? '?identifier=' . rawurlencode($lastIdentifier) : '');
$remainingAttempts = max(0, MAX_FAILED_LOGIN_ATTEMPTS - $failedAttemptCount);

$googleMessages = [
    'cancelled' => 'Google sign-in was cancelled.',
    'not_configured' => 'Google sign-in is not configured yet. Sign in as an administrator and add your Google OAuth Client ID and Client Secret in Account Settings (or google.local.ini).',
    'not_linked' => 'No active system account is linked to that Google email yet.',
    'pending' => 'Your student registration is awaiting staff approval.',
    'inactive' => 'This account has been deactivated or blocked. Verify your identity via Forgot Password or contact academy staff.',
    'already_registered' => 'A system account already uses that Google email. Sign in with Google instead.',
    'state_mismatch' => 'Your Google sign-in session expired or the URL host did not match the configured redirect URI. Please try again.',
    'failed' => 'Google sign-in could not be completed.',
];
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Log In | Taekwondo Student Management System</title>
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="login.css">
</head>
<body class="login-page">
  <main class="login-card login-shell login-single">
    <div class="belt-strip-mini" aria-hidden="true">
      <span class="bs-white"></span><span class="bs-yellow"></span><span class="bs-green"></span>
      <span class="bs-blue"></span><span class="bs-red"></span><span class="bs-black"></span>
    </div>
    <div class="brand login-brand">TAEKWONDO<br><span>STUDENT MANAGEMENT SYSTEM</span></div>
    <div class="eyebrow">ACADEMY PORTAL</div>
    <h1>Welcome back</h1>
    <p class="muted">Sign in to manage records or view your Taekwondo progress.</p>

    <?php if (isset($_GET['reset'])): ?>
      <div class="notice notice-green" role="status">
        <strong>Password updated successfully.</strong>
        <?= $resetUnblocked ? ' Your account has also been unblocked.' : '' ?>
        Sign in below with your new password.
      </div>
    <?php elseif (isset($_GET['checkin']) || !empty($_SESSION['pending_class_checkin_token'])): ?>
      <div class="notice notice-green" role="status">Sign in with your student account to complete your training class QR attendance check-in.</div>
    <?php elseif (isset($_GET['blocked'])): ?>
      <div class="notice notice-red security-alert" role="alert">
        <div class="security-alert-title">&#9888; Account Blocked — Security Warning</div>
        <p>
          This account has been <strong>blocked</strong> after <strong><?= MAX_FAILED_LOGIN_ATTEMPTS ?> consecutive wrong password attempts</strong>.
        </p>
        <?php if ($blockedJustNow && $blockedEmailSent && $blockedEmailMasked !== ''): ?>
          <p class="security-alert-meta">A security warning email has been sent to <strong><?= e($blockedEmailMasked) ?></strong>.</p>
        <?php elseif ($blockedJustNow && !$blockedEmailSent && $blockedEmailMasked !== ''): ?>
          <p class="security-alert-meta">We tried to send a warning email to <strong><?= e($blockedEmailMasked) ?></strong>, but Gmail SMTP needs to be configured by an administrator.</p>
        <?php elseif ($blockedEmailMasked !== ''): ?>
          <p class="security-alert-meta">Account <strong><?= e($blockedEmailMasked) ?></strong> remains blocked for your security.</p>
        <?php endif; ?>
        <a class="btn btn-secondary btn-small security-alert-cta" href="<?= e($forgotHref) ?>">Verify Identity via Gmail OTP &amp; Reset Password &rarr;</a>
      </div>
    <?php elseif (isset($_GET['pending'])): ?>
      <div class="notice notice-yellow" role="status">Your student registration is awaiting staff approval.</div>
    <?php elseif (isset($_GET['inactive'])): ?>
      <div class="notice notice-yellow" role="alert">This account has been deactivated. Contact academy staff.</div>
    <?php elseif (isset($_GET['error'])): ?>
      <div class="notice notice-yellow login-error-notice" role="alert">
        <strong>Invalid email, student ID, or password.</strong>
        <?php if ($failedAttemptCount >= 1 && $failedAttemptCount < MAX_FAILED_LOGIN_ATTEMPTS): ?>
          <div class="attempt-meter-row">
            <span>Failed attempt <strong><?= $failedAttemptCount ?> of <?= MAX_FAILED_LOGIN_ATTEMPTS ?></strong> &middot; <?= $remainingAttempts ?> <?= $remainingAttempts === 1 ? 'try' : 'tries' ?> before account block</span>
            <div class="attempt-dots" aria-hidden="true">
              <?php for ($i = 1; $i <= MAX_FAILED_LOGIN_ATTEMPTS; $i++): ?>
                <span class="attempt-dot<?= $i <= $failedAttemptCount ? ($failedAttemptCount >= 4 ? ' is-danger' : ' is-used') : '' ?>"></span>
              <?php endfor; ?>
            </div>
          </div>
        <?php endif; ?>
      </div>
      <div class="forgot-prompt-card">
        <div>
          <strong>Forgot your password?</strong>
          <span>Verify your identity with a 6-digit Gmail OTP to reset it safely.</span>
        </div>
        <a class="btn btn-secondary btn-small" href="<?= e($forgotHref) ?>">Reset via Gmail OTP &rarr;</a>
      </div>
    <?php elseif ($googleErrorCode !== '' && isset($googleMessages[$googleErrorCode])): ?>
      <div class="notice notice-yellow" role="alert">
        <strong><?= e($googleMessages[$googleErrorCode]) ?></strong>
        <?php if ($googleErrorCode === 'not_linked'): ?>
          <br>
          <?php if ($googleUnlinkedEmail !== ''): ?>
            Signed in as <strong><?= e($googleUnlinkedEmail) ?></strong>.
          <?php endif; ?>
          <a href="google_login.php?mode=register" style="text-decoration:underline;font-weight:700">Register this Google account as a student &rarr;</a>
        <?php elseif ($googleErrorDetail !== ''): ?>
          <br><small><?= e($googleErrorDetail) ?></small>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <form method="post" action="authenticate.php">
      <div class="field">
        <label for="identifier">Email, student ID, or username</label>
        <input id="identifier" name="identifier" required autocomplete="username" autofocus value="<?= e($lastIdentifier) ?>" placeholder="Enter your email, student ID, or username">
      </div>
      <div class="field">
        <div class="field-label-row">
          <label for="password">Password</label>
          <?php if ($showForgotPrompt || isset($_GET['error']) || isset($_GET['blocked'])): ?>
            <a class="forgot-inline-link" href="<?= e($forgotHref) ?>">Forgot password?</a>
          <?php endif; ?>
        </div>
        <div class="password-control">
          <input id="password" name="password" type="password" minlength="8" maxlength="72" required autocomplete="current-password" placeholder="Enter your password">
          <button class="password-toggle" type="button" aria-controls="password" aria-pressed="false">Show</button>
        </div>
      </div>
      <button class="btn btn-primary" type="submit">Log In</button>
    </form>

    <div class="google-signin-divider"><span>or</span></div>
    <a class="google-signin-button" href="google_login.php">
      <svg class="google-signin-icon" viewBox="0 0 48 48" aria-hidden="true">
        <path fill="#4285F4" d="M43.6 24.5c0-1.4-.1-2.8-.4-4.1H24v7.8h11a9.4 9.4 0 0 1-4.1 6.2v5.1h6.7c3.9-3.6 6-8.8 6-15Z"/>
        <path fill="#34A853" d="M24 44c5.5 0 10.1-1.8 13.5-4.9l-6.7-5.1c-1.8 1.2-4 1.9-6.8 1.9-5.2 0-9.6-3.5-11.2-8.2H5.9v5.2A20 20 0 0 0 24 44Z"/>
        <path fill="#FBBC05" d="M12.8 27.7a12 12 0 0 1 0-7.4v-5.2H5.9a20 20 0 0 0 0 17.8l6.9-5.2Z"/>
        <path fill="#EA4335" d="M24 12.1c3 0 5.7 1 7.8 3.1l5.8-5.8A19.4 19.4 0 0 0 24 4 20 20 0 0 0 5.9 15.1l6.9 5.2c1.6-4.7 6-8.2 11.2-8.2Z"/>
      </svg>
      <span>Continue with Google</span>
    </a>
    <p class="google-signin-note">
      <?php if ($googleConfig['configured']): ?>
        Sign in with a linked Google account, or <a href="google_login.php?mode=register" style="text-decoration:underline;font-weight:700">register with Google</a> as a new student.
      <?php else: ?>
        Admins can enable Google Sign-In in <strong>Account Settings</strong> or <code>google.local.ini</code>.
      <?php endif; ?>
    </p>

    <div class="login-account-help">
      <strong>Don't have a student account?</strong>
      <p><a href="register.php">Register here</a>. New student accounts require staff approval before sign-in.</p>
      <p class="login-recovery-tip">Need to recover your account? <a href="<?= e($forgotHref) ?>">Reset password via Gmail OTP</a>.</p>
      <span>Admin and coach accounts are created by system administrators.</span>
    </div>
  </main>
  <script>
    document.addEventListener('DOMContentLoaded', () => {
      const password = document.getElementById('password');
      const toggle = document.querySelector('.password-toggle');
      if (password && toggle) {
        toggle.addEventListener('click', () => {
          const showPassword = password.type === 'password';
          password.type = showPassword ? 'text' : 'password';
          toggle.textContent = showPassword ? 'Hide' : 'Show';
          toggle.setAttribute('aria-pressed', String(showPassword));
        });
      }

      const form = document.querySelector('form[action="authenticate.php"]');
      const submit = form && form.querySelector('button[type="submit"]');
      if (form && submit) {
        form.addEventListener('submit', event => {
          if (form.dataset.submitting === 'true') {
            event.preventDefault();
            return;
          }
          form.dataset.submitting = 'true';
          submit.disabled = true;
          submit.textContent = 'Signing in...';
          submit.setAttribute('aria-busy', 'true');
        });
      }
    });
  </script>
</body>
</html>
