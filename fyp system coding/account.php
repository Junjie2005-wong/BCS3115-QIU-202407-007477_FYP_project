<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/registration_email.php';
start_app_session();
require_login();

$csrfToken = csrf_token();
$message = '';
$error = '';
$userId = (int) ($_SESSION['user']['id'] ?? 0);
$role = (string) ($_SESSION['user']['role'] ?? '');
$isStaff = in_array($role, ['admin', 'coach'], true);
$isAdmin = $role === 'admin';
$googleConfig = google_oauth_config();
$smtpConfig = smtp_mail_config();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isStaff) {
        http_response_code(403);
        exit('Student accounts are read-only. Contact academy staff for account changes.');
    }
    try {
        if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
            throw new InvalidArgumentException('Your form expired. Reload the page and try again.');
        }

        $action = (string) ($_POST['action'] ?? 'change_password');
        $pdo = db();

        if ($action === 'save_google_oauth') {
            if (!$isAdmin) {
                throw new InvalidArgumentException('Only administrators can configure Google Sign-In.');
            }
            $clientId = trim((string) ($_POST['google_client_id'] ?? ''));
            $clientSecret = trim((string) ($_POST['google_client_secret'] ?? ''));
            $redirectUri = trim((string) ($_POST['google_redirect_uri'] ?? ''));
            if ($clientSecret === '' && $googleConfig['source'] === 'database' && $googleConfig['client_secret'] !== '') {
                $clientSecret = $googleConfig['client_secret'];
            }
            save_google_oauth_settings($pdo, $clientId, $clientSecret, $redirectUri);
            $googleConfig = google_oauth_config($pdo);
            $message = 'Google Sign-In settings saved. Users can now sign in with Google.';
        } elseif ($action === 'clear_google_oauth') {
            if (!$isAdmin) {
                throw new InvalidArgumentException('Only administrators can modify Google Sign-In.');
            }
            clear_google_oauth_settings($pdo);
            $googleConfig = google_oauth_config($pdo);
            $message = 'Saved Google Sign-In database settings cleared.';
        } elseif ($action === 'save_smtp_mail') {
            if (!$isAdmin) {
                throw new InvalidArgumentException('Only administrators can configure Gmail SMTP.');
            }
            $smtpUser = trim((string) ($_POST['smtp_user'] ?? ''));
            $smtpPassword = trim((string) ($_POST['smtp_password'] ?? ''));
            if ($smtpPassword === '' && $smtpConfig['source'] === 'database' && $smtpConfig['password'] !== '') {
                $smtpPassword = $smtpConfig['password'];
            }
            save_smtp_mail_settings($pdo, $smtpUser, $smtpPassword);
            $smtpConfig = smtp_mail_config($pdo);
            $message = 'Gmail SMTP settings saved. Password reset OTPs and 5-attempt security warnings are now active.';
        } elseif ($action === 'clear_smtp_mail') {
            if (!$isAdmin) {
                throw new InvalidArgumentException('Only administrators can modify Gmail SMTP.');
            }
            clear_smtp_mail_settings($pdo);
            $smtpConfig = smtp_mail_config($pdo);
            $message = 'Saved Gmail SMTP database settings cleared.';
        } elseif ($action === 'test_smtp_mail') {
            if (!$isAdmin) {
                throw new InvalidArgumentException('Only administrators can test Gmail SMTP.');
            }
            $testRecipient = trim((string) ($_POST['test_email'] ?? ''));
            if ($testRecipient === '' || !filter_var($testRecipient, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Enter a valid email address to receive the test email.');
            }
            try {
                send_smtp_test_email($testRecipient);
                $message = 'Test email sent to ' . $testRecipient . '. Check your inbox (or spam folder).';
            } catch (Throwable $mailErr) {
                throw new InvalidArgumentException('SMTP test failed: ' . $mailErr->getMessage());
            }
        } else {
            $currentPassword = (string) ($_POST['current_password'] ?? '');
            $newPassword = (string) ($_POST['new_password'] ?? '');
            $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

            if ($currentPassword === '') {
                throw new InvalidArgumentException('Enter your current password.');
            }
            if (strlen($newPassword) < 8 || strlen($newPassword) > 72) {
                throw new InvalidArgumentException('Your new password must be between 8 and 72 characters.');
            }
            if ($newPassword !== $confirmPassword) {
                throw new InvalidArgumentException('The new passwords do not match.');
            }

            $stmt = $pdo->prepare('SELECT password_hash FROM app_users WHERE id = ?');
            $stmt->execute([$userId]);
            $hash = $stmt->fetchColumn();
            if (!is_string($hash) || !password_verify($currentPassword, $hash)) {
                throw new InvalidArgumentException('Your current password is incorrect.');
            }

            $upd = $pdo->prepare('UPDATE app_users SET password_hash = ? WHERE id = ?');
            $upd->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId]);
            $message = 'Your password has been updated.';
        }
    } catch (InvalidArgumentException $exception) {
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        error_log('Account settings error: ' . $exception->getMessage());
        $error = 'Unable to save your changes right now. Check the database connection and try again.';
    }
}

$curlAvailable = function_exists('curl_init');
$opensslAvailable = extension_loaded('openssl');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title><?= $isStaff ? 'Account Settings' : 'Account Details' ?> | Taekwondo Student Management</title>
  <link rel="stylesheet" href="styles.css">
</head>
<body class="page-module" data-page="account">
  <div class="app">
    <?php render_sidebar('account'); ?>
    <main class="main">
      <header class="topbar">
        <div class="topbar-title">
          <div class="eyebrow">ACADEMY PORTAL</div>
          <h1><?= $isStaff ? 'Account Settings' : 'Account Details' ?></h1>
        </div>
        <div class="user"><?= e(ucfirst($role)) ?></div>
      </header>
      <section class="content">
        <div class="container">
          <div class="page-intro">
            <div>
              <h2><?= $isStaff ? 'Security &amp; Integrations' : 'Read-only Account Information' ?></h2>
              <p class="muted"><?= $isStaff ? 'Manage your password and portal sign-in settings for ' : 'Review your account details for ' ?><strong><?= e((string) $_SESSION['user']['username']) ?></strong>.</p>
            </div>
          </div>
          <?php if ($message): ?><div class="notice notice-green section-gap" role="status"><?= e($message) ?></div><?php endif; ?>
          <?php if ($error): ?><div class="notice notice-yellow section-gap" role="alert"><?= e($error) ?></div><?php endif; ?>

          <div class="grid grid-2 section-gap">
            <?php if ($isStaff): ?>
              <div class="card">
                <div class="card-title">Change Password</div>
                <p class="muted">Use at least 8 characters to keep your academy account secure.</p>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                  <input type="hidden" name="action" value="change_password">
                  <div class="field">
                    <label for="current_password">Current password</label>
                    <input id="current_password" name="current_password" type="password" autocomplete="current-password" required>
                  </div>
                  <div class="field">
                    <label for="new_password">New password (8–72 characters)</label>
                    <input id="new_password" name="new_password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
                  </div>
                  <div class="field">
                    <label for="confirm_password">Confirm new password</label>
                    <input id="confirm_password" name="confirm_password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
                  </div>
                  <button class="btn btn-primary" type="submit">Update Password</button>
                </form>
              </div>
            <?php else: ?>
              <div class="card">
                <div class="card-title">Account Policy</div>
                <div class="notice notice-yellow section-gap">Account details and password changes are read-only for students. You may update your ID card photo from your Dashboard.</div>
              </div>
            <?php endif; ?>

            <div class="card">
              <div class="card-title">Account Details</div>
              <div class="student-list section-gap">
                <div class="student-row"><strong>Username / Email</strong><small><?= e((string) $_SESSION['user']['username']) ?></small></div>
                <div class="student-row"><strong>Role</strong><small><?= e(ucfirst($role)) ?></small></div>
                <div class="student-row">
                  <strong>Google Sign-In Status</strong>
                  <small>
                    <span class="status-pill <?= $googleConfig['configured'] ? 'status-active' : 'status-inactive' ?>">
                      <?= $googleConfig['configured'] ? 'Enabled (' . e($googleConfig['source']) . ')' : 'Not configured' ?>
                    </span>
                  </small>
                </div>
                <div class="student-row">
                  <strong>Gmail OTP &amp; Security Alerts</strong>
                  <small>
                    <span class="status-pill <?= $smtpConfig['configured'] ? 'status-active' : 'status-inactive' ?>">
                      <?= $smtpConfig['configured'] ? 'Ready (' . e($smtpConfig['source']) . ')' : 'Not configured' ?>
                    </span>
                  </small>
                </div>
              </div>
            </div>
          </div>

          <?php if ($isAdmin): ?>
            <div class="card section-gap">
              <div class="section-head">
                <div>
                  <div class="card-title">Google Sign-In (OAuth 2.0) Configuration</div>
                  <p class="muted">Save your Google Cloud OAuth Web Client credentials once so Google login works every time without re-entering keys in PowerShell.</p>
                </div>
                <span class="status-pill <?= $googleConfig['configured'] ? 'status-active' : 'status-inactive' ?>">
                  <?= $googleConfig['configured'] ? 'Active · ' . e($googleConfig['source']) : 'Setup required' ?>
                </span>
              </div>

              <?php if (in_array($googleConfig['source'], ['environment', 'google.local.ini', 'db.local.ini'], true)): ?>
                <div class="notice notice-green" style="margin-bottom:14px">
                  Google OAuth is currently loaded from <strong><?= e($googleConfig['source']) ?></strong>, which takes priority over database settings.
                </div>
              <?php endif; ?>

              <div class="grid grid-2">
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                  <input type="hidden" name="action" value="save_google_oauth">
                  <div class="field">
                    <label for="google_client_id">Google OAuth Client ID</label>
                    <input id="google_client_id" name="google_client_id" type="text" value="<?= e($googleConfig['client_id']) ?>" placeholder="1234567890-xxxxx.apps.googleusercontent.com" autocomplete="off" required>
                  </div>
                  <div class="field">
                    <label for="google_client_secret">Google OAuth Client Secret <?= $googleConfig['source'] === 'database' ? '<span class="field-hint">(leave blank to keep saved secret)</span>' : '' ?></label>
                    <input id="google_client_secret" name="google_client_secret" type="password" placeholder="<?= $googleConfig['client_secret'] !== '' ? '••••••••••••••••••••••••' : 'GOCSPX-...' ?>" autocomplete="new-password"<?= $googleConfig['source'] === 'database' ? '' : ' required' ?>>
                  </div>
                  <div class="field">
                    <label for="google_redirect_uri">Authorized Redirect URI <span class="field-hint">(optional — blank auto-detects)</span></label>
                    <input id="google_redirect_uri" name="google_redirect_uri" type="url" value="<?= e($googleConfig['redirect_uri']) ?>" placeholder="<?= e($googleConfig['default_redirect_uri']) ?>">
                  </div>
                  <div class="inline-actions">
                    <button class="btn btn-primary" type="submit">Save Google Settings</button>
                    <?php if ($googleConfig['source'] === 'database'): ?>
                      <button class="btn btn-danger" type="submit" name="action" value="clear_google_oauth" formnovalidate onclick="return confirm('Clear saved Google OAuth credentials from the database?');">Clear Saved</button>
                    <?php endif; ?>
                  </div>
                </form>

                <div class="setup-checklist">
                  <div class="card-title" style="font-size:14px">Quick Setup Checklist</div>
                  <ol class="checklist-steps">
                    <li>Open <strong>Google Cloud Console &rarr; APIs &amp; Services &rarr; Credentials</strong> and create an <strong>OAuth 2.0 Client ID (Web application)</strong>.</li>
                    <li>Under <strong>Authorized redirect URIs</strong>, add this exact URL:
                      <div class="copy-uri-row">
                        <code id="google-callback-uri"><?= e($googleConfig['default_redirect_uri']) ?></code>
                        <button class="btn btn-secondary btn-small" type="button" data-copy-target="google-callback-uri">Copy</button>
                      </div>
                    </li>
                    <li>Under <strong>Google Auth Platform &rarr; Audience &rarr; Test users</strong>, add your Gmail address (e.g., <code><?= e((string) $_SESSION['user']['username']) ?></code>) while the app is in Testing mode.</li>
                    <li>Paste the <strong>Client ID</strong> and <strong>Client Secret</strong> here and click <strong>Save Google Settings</strong>.</li>
                  </ol>
                  <div class="env-status-row">
                    <span class="status-pill <?= $curlAvailable ? 'status-active' : 'status-inactive' ?>">cURL: <?= $curlAvailable ? 'Ready' : 'Missing' ?></span>
                    <span class="status-pill <?= $opensslAvailable ? 'status-active' : 'status-inactive' ?>">OpenSSL: <?= $opensslAvailable ? 'Ready' : 'Missing' ?></span>
                  </div>
                </div>
              </div>
            </div>

            <div class="card section-gap">
              <div class="section-head">
                <div>
                  <div class="card-title">Gmail SMTP (OTP &amp; Security Warning Emails)</div>
                  <p class="muted">Configure a Gmail account with an App Password so Forgot Password OTP codes and 5-attempt block alerts are delivered automatically.</p>
                </div>
                <span class="status-pill <?= $smtpConfig['configured'] ? 'status-active' : 'status-inactive' ?>">
                  <?= $smtpConfig['configured'] ? 'Ready · ' . e($smtpConfig['source']) : 'Setup required' ?>
                </span>
              </div>

              <?php if (in_array($smtpConfig['source'], ['environment', 'smtp.local.ini', 'google.local.ini'], true)): ?>
                <div class="notice notice-green" style="margin-bottom:14px">
                  Gmail SMTP is currently loaded from <strong><?= e($smtpConfig['source']) ?></strong>, which takes priority over database settings.
                </div>
              <?php endif; ?>

              <div class="grid grid-2">
                <div>
                  <form method="post">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="save_smtp_mail">
                    <div class="field">
                      <label for="smtp_user">Sender Gmail Address</label>
                      <input id="smtp_user" name="smtp_user" type="email" value="<?= e($smtpConfig['user']) ?>" placeholder="academy.portal@gmail.com" autocomplete="off" required>
                    </div>
                    <div class="field">
                      <label for="smtp_password">Gmail App Password (16 characters) <?= $smtpConfig['source'] === 'database' ? '<span class="field-hint">(leave blank to keep saved password)</span>' : '' ?></label>
                      <input id="smtp_password" name="smtp_password" type="password" placeholder="<?= $smtpConfig['password'] !== '' ? '••••••••••••••••' : 'xxxx xxxx xxxx xxxx' ?>" autocomplete="new-password"<?= $smtpConfig['source'] === 'database' ? '' : ' required' ?>>
                    </div>
                    <div class="inline-actions">
                      <button class="btn btn-primary" type="submit">Save Gmail SMTP</button>
                      <?php if ($smtpConfig['source'] === 'database'): ?>
                        <button class="btn btn-danger" type="submit" name="action" value="clear_smtp_mail" formnovalidate onclick="return confirm('Clear saved Gmail SMTP credentials from the database?');">Clear Saved</button>
                      <?php endif; ?>
                    </div>
                  </form>

                  <?php if ($smtpConfig['configured']): ?>
                    <form method="post" style="margin-top:16px;padding-top:14px;border-top:1px solid var(--border)">
                      <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                      <input type="hidden" name="action" value="test_smtp_mail">
                      <div class="field" style="margin-top:0">
                        <label for="test_email">Send a Test Verification Email</label>
                        <div class="location-input-row">
                          <input id="test_email" name="test_email" type="email" value="<?= e(filter_var((string) $_SESSION['user']['username'], FILTER_VALIDATE_EMAIL) ? (string) $_SESSION['user']['username'] : $smtpConfig['user']) ?>" placeholder="recipient@gmail.com" required>
                          <button class="btn btn-secondary location-map-toggle" type="submit">Send Test</button>
                        </div>
                      </div>
                    </form>
                  <?php endif; ?>
                </div>

                <div class="setup-checklist">
                  <div class="card-title" style="font-size:14px">How to Get a Gmail App Password</div>
                  <ol class="checklist-steps">
                    <li>Open <strong>Google Account &rarr; Security</strong> for the Gmail address that will send OTPs and warning emails.</li>
                    <li>Enable <strong>2-Step Verification</strong> if it is not already turned on.</li>
                    <li>Search for <strong>App passwords</strong>, create one named <code>Taekwondo Portal</code>, and copy the 16-character code.</li>
                    <li>Paste your Gmail address and the 16-character App Password here, click <strong>Save Gmail SMTP</strong>, and test delivery.</li>
                  </ol>
                </div>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </section>
    </main>
  </div>
  <script src="app.js"></script>
  <script>
    document.querySelectorAll('[data-copy-target]').forEach(btn => {
      btn.addEventListener('click', () => {
        const el = document.getElementById(btn.dataset.copyTarget);
        if (!el || !navigator.clipboard) return;
        navigator.clipboard.writeText(el.textContent.trim()).then(() => {
          const prev = btn.textContent;
          btn.textContent = 'Copied!';
          setTimeout(() => { btn.textContent = prev; }, 1600);
        });
      });
    });
  </script>
</body>
</html>
