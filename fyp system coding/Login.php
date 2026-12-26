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

$googleMessages = [
    'cancelled' => 'Google sign-in was cancelled.',
    'not_configured' => 'Google sign-in is not configured yet. Sign in as an administrator and add your Google OAuth Client ID and Client Secret in Account Settings (or google.local.ini).',
    'not_linked' => 'No active system account is linked to that Google email yet.',
    'pending' => 'Your student registration is awaiting staff approval.',
    'inactive' => 'This account has been deactivated. Contact academy staff.',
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
    <div class="brand login-brand">TAEKWONDO<br><span>STUDENT MANAGEMENT SYSTEM</span></div>
    <div class="eyebrow">ACADEMY PORTAL</div>
    <h1>Welcome back</h1>
    <p class="muted">Sign in to manage records or view your Taekwondo progress.</p>

    <?php if (isset($_GET['pending'])): ?>
      <div class="notice notice-yellow" role="status">Your student registration is awaiting staff approval.</div>
    <?php elseif (isset($_GET['inactive'])): ?>
      <div class="notice notice-yellow" role="alert">This account has been deactivated. Contact academy staff.</div>
    <?php elseif (isset($_GET['error'])): ?>
      <div class="notice notice-yellow" role="alert">Invalid email, student ID, or password.</div>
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
        <input id="identifier" name="identifier" required autocomplete="username" autofocus placeholder="Enter your email, student ID, or username">
      </div>
      <div class="field">
        <label for="password">Password</label>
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
