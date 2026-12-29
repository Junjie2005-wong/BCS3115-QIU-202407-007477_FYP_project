<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/registration_email.php';
start_app_session();

if (!empty($_SESSION['user'])) {
    $role = (string) ($_SESSION['user']['role'] ?? '');
    header('Location: ' . ($role === 'student' ? 'student_dashboard.php' : 'admin_dashboard.php'));
    exit;
}

$csrfToken = csrf_token();
$error = '';
$notice = '';
$smtpConfig = smtp_mail_config();

$identifierInput = trim((string) ($_GET['identifier'] ?? ($_SESSION['last_login_identifier'] ?? '')));

if (isset($_GET['restart'])) {
    unset($_SESSION['password_reset_pending'], $_SESSION['password_reset_verified']);
    header('Location: forgot_password.php' . ($identifierInput !== '' ? '?identifier=' . rawurlencode($identifierInput) : ''));
    exit;
}

$issueOtpForUser = static function (PDO $pdo, array $user, string $accountEmail, string $identifier): array {
    ensure_login_security_schema($pdo);

    $invalidate = $pdo->prepare('UPDATE password_reset_otps SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL');
    $invalidate->execute([(int) $user['id']]);

    $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $otpHash = password_hash($otp, PASSWORD_DEFAULT);
    $expiresAt = date('Y-m-d H:i:s', time() + (OTP_EXPIRY_MINUTES * 60));

    $insert = $pdo->prepare(
        'INSERT INTO password_reset_otps (user_id, email, otp_hash, attempts, expires_at) VALUES (?, ?, ?, 0, ?)'
    );
    $insert->execute([(int) $user['id'], $accountEmail, $otpHash, $expiresAt]);
    $otpId = (int) $pdo->lastInsertId();

    $displayName = trim((string) ($user['student_full_name'] ?? '')) ?: (string) $user['username'];

    try {
        send_password_reset_otp_email($accountEmail, $displayName, $otp, OTP_EXPIRY_MINUTES);
    } catch (Throwable $mailException) {
        $cleanup = $pdo->prepare('DELETE FROM password_reset_otps WHERE id = ?');
        $cleanup->execute([$otpId]);
        error_log('Password reset OTP email failed: ' . $mailException->getMessage());
        throw new RuntimeException(
            'Could not send the OTP verification email right now. Please verify that Gmail SMTP is configured in Account Settings (Admin) and try again.'
        );
    }

    return [
        'user_id' => (int) $user['id'],
        'otp_id' => $otpId,
        'identifier' => $identifier,
        'email' => $accountEmail,
        'email_masked' => mask_email_address($accountEmail),
        'display_name' => $displayName,
        'expires_ts' => time() + (OTP_EXPIRY_MINUTES * 60),
        'sent_at' => time(),
    ];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = 'Your session form expired. Please reload and try again.';
    } else {
        try {
            $pdo = db();
            ensure_login_security_schema($pdo);

            if ($action === 'request_otp') {
                $identifierInput = trim((string) ($_POST['identifier'] ?? ''));
                if ($identifierInput === '') {
                    throw new InvalidArgumentException('Enter your registered email, student ID, or username.');
                }

                $user = find_user_for_auth($pdo, $identifierInput);
                if (!$user) {
                    throw new InvalidArgumentException('No account matched that email, student ID, or username.');
                }

                $isManuallyDeactivated = $user['status'] === 'inactive'
                    && $user['locked_at'] === null
                    && (int) $user['failed_login_attempts'] < MAX_FAILED_LOGIN_ATTEMPTS;
                if ($isManuallyDeactivated) {
                    throw new InvalidArgumentException(
                        'This account was deactivated by academy staff. Please contact an administrator to reactivate it.'
                    );
                }

                $accountEmail = resolve_account_email($user);
                if ($accountEmail === null) {
                    throw new InvalidArgumentException(
                        'This account does not have an email address linked for Gmail OTP verification. Please ask an administrator to reset your password in Staff Accounts.'
                    );
                }

                $smtpConfig = smtp_mail_config($pdo);
                if (!$smtpConfig['configured']) {
                    throw new InvalidArgumentException(
                        'Gmail OTP delivery is not configured yet. Ask an administrator to add the Gmail SMTP sender & App Password in Account Settings.'
                    );
                }

                $_SESSION['password_reset_pending'] = $issueOtpForUser($pdo, $user, $accountEmail, $identifierInput);
                unset($_SESSION['password_reset_verified']);
                header('Location: forgot_password.php?step=verify&sent=1');
                exit;
            } elseif ($action === 'resend_otp') {
                $pending = $_SESSION['password_reset_pending'] ?? null;
                if (!is_array($pending) || empty($pending['user_id'])) {
                    header('Location: forgot_password.php');
                    exit;
                }

                $elapsed = time() - (int) ($pending['sent_at'] ?? 0);
                if ($elapsed < 30) {
                    $wait = 30 - $elapsed;
                    throw new InvalidArgumentException("Please wait {$wait} seconds before requesting another OTP code.");
                }

                $user = find_user_for_auth($pdo, (string) ($pending['identifier'] ?? $pending['email'] ?? ''));
                if (!$user || (int) $user['id'] !== (int) $pending['user_id']) {
                    unset($_SESSION['password_reset_pending']);
                    throw new InvalidArgumentException('Unable to locate the account. Please start again.');
                }

                $accountEmail = resolve_account_email($user);
                if ($accountEmail === null) {
                    unset($_SESSION['password_reset_pending']);
                    throw new InvalidArgumentException('No email address is linked to this account.');
                }

                $_SESSION['password_reset_pending'] = $issueOtpForUser($pdo, $user, $accountEmail, (string) $pending['identifier']);
                header('Location: forgot_password.php?step=verify&resent=1');
                exit;
            } elseif ($action === 'verify_otp') {
                $pending = $_SESSION['password_reset_pending'] ?? null;
                if (!is_array($pending) || empty($pending['otp_id']) || empty($pending['user_id'])) {
                    throw new InvalidArgumentException('Your verification session expired. Please request a new OTP code.');
                }

                $rawOtp = preg_replace('/\D+/', '', (string) ($_POST['otp_code'] ?? ''));
                if (!is_string($rawOtp) || strlen($rawOtp) !== 6) {
                    throw new InvalidArgumentException('Enter the 6-digit numeric OTP code sent to your Gmail account.');
                }

                $stmt = $pdo->prepare(
                    'SELECT id, otp_hash, attempts, expires_at, used_at
                     FROM password_reset_otps
                     WHERE id = ? AND user_id = ?
                     LIMIT 1'
                );
                $stmt->execute([(int) $pending['otp_id'], (int) $pending['user_id']]);
                $otpRow = $stmt->fetch();

                if (!$otpRow || $otpRow['used_at'] !== null) {
                    unset($_SESSION['password_reset_pending']);
                    throw new InvalidArgumentException('This OTP code is no longer valid. Please request a new code.');
                }

                if (strtotime((string) $otpRow['expires_at']) < time()) {
                    $pdo->prepare('UPDATE password_reset_otps SET used_at = NOW() WHERE id = ?')->execute([(int) $otpRow['id']]);
                    unset($_SESSION['password_reset_pending']);
                    throw new InvalidArgumentException('This OTP code has expired. Please request a fresh verification code.');
                }

                if ((int) $otpRow['attempts'] >= 5) {
                    $pdo->prepare('UPDATE password_reset_otps SET used_at = NOW() WHERE id = ?')->execute([(int) $otpRow['id']]);
                    unset($_SESSION['password_reset_pending']);
                    throw new InvalidArgumentException('Too many incorrect OTP entries. Please request a new verification code.');
                }

                if (!password_verify($rawOtp, (string) $otpRow['otp_hash'])) {
                    $nextAttempts = (int) $otpRow['attempts'] + 1;
                    if ($nextAttempts >= 5) {
                        $pdo->prepare('UPDATE password_reset_otps SET attempts = ?, used_at = NOW() WHERE id = ?')
                            ->execute([$nextAttempts, (int) $otpRow['id']]);
                        unset($_SESSION['password_reset_pending']);
                        throw new InvalidArgumentException('Too many incorrect OTP entries. This code has been invalidated — please request a new one.');
                    }
                    $pdo->prepare('UPDATE password_reset_otps SET attempts = ? WHERE id = ?')
                        ->execute([$nextAttempts, (int) $otpRow['id']]);
                    $remaining = 5 - $nextAttempts;
                    throw new InvalidArgumentException("Incorrect OTP code. {$remaining} verification " . ($remaining === 1 ? 'attempt' : 'attempts') . ' remaining.');
                }

                $pdo->prepare('UPDATE password_reset_otps SET used_at = NOW() WHERE id = ?')
                    ->execute([(int) $otpRow['id']]);

                $_SESSION['password_reset_verified'] = [
                    'user_id' => (int) $pending['user_id'],
                    'email' => (string) $pending['email'],
                    'email_masked' => (string) $pending['email_masked'],
                    'display_name' => (string) $pending['display_name'],
                    'expires_ts' => time() + 600,
                ];
                unset($_SESSION['password_reset_pending']);
                header('Location: forgot_password.php?step=reset');
                exit;
            } elseif ($action === 'reset_password') {
                $verified = $_SESSION['password_reset_verified'] ?? null;
                if (!is_array($verified) || empty($verified['user_id']) || (int) ($verified['expires_ts'] ?? 0) < time()) {
                    unset($_SESSION['password_reset_verified']);
                    throw new InvalidArgumentException('Your verification session expired. Please verify a new OTP code.');
                }

                $newPassword = (string) ($_POST['new_password'] ?? '');
                $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
                $charCount = preg_match_all('/./us', $newPassword, $matches);

                if ($charCount === false || $charCount <= 8 || strlen($newPassword) > 72) {
                    throw new InvalidArgumentException('Your new password must be more than 8 characters and no more than 72 bytes.');
                }
                if (!preg_match('/\p{L}/u', $newPassword) || !preg_match('/[^\p{L}\p{N}\s]/u', $newPassword)) {
                    throw new InvalidArgumentException('Your new password must include at least one letter and one special symbol (e.g., ! or #).');
                }
                if ($newPassword !== $confirmPassword) {
                    throw new InvalidArgumentException('The new passwords do not match.');
                }

                $acctStmt = $pdo->prepare(
                    'SELECT u.id, u.role, u.status, u.locked_at, u.failed_login_attempts, s.account_status AS student_account_status
                     FROM app_users u
                     LEFT JOIN students s ON s.id = u.student_id
                     WHERE u.id = ?
                     LIMIT 1'
                );
                $acctStmt->execute([(int) $verified['user_id']]);
                $account = $acctStmt->fetch();
                if (!$account) {
                    unset($_SESSION['password_reset_verified']);
                    throw new InvalidArgumentException('Account not found.');
                }

                $wasBlocked = $account['status'] === 'inactive'
                    && ($account['locked_at'] !== null || (int) $account['failed_login_attempts'] >= MAX_FAILED_LOGIN_ATTEMPTS);

                $targetStatus = (string) $account['status'];
                if ($wasBlocked) {
                    $isPendingStudent = $account['role'] === 'student' && (string) ($account['student_account_status'] ?? '') === 'pending';
                    $targetStatus = $isPendingStudent ? 'pending' : 'active';
                }

                $upd = $pdo->prepare(
                    'UPDATE app_users
                     SET password_hash = ?, status = ?, failed_login_attempts = 0, locked_at = NULL, last_failed_login_at = NULL
                     WHERE id = ?'
                );
                $upd->execute([password_hash($newPassword, PASSWORD_DEFAULT), $targetStatus, (int) $account['id']]);

                try {
                    send_password_changed_email((string) $verified['email'], (string) $verified['display_name']);
                } catch (Throwable $mailException) {
                    error_log('Password changed notification email failed: ' . $mailException->getMessage());
                }

                unset(
                    $_SESSION['password_reset_verified'],
                    $_SESSION['password_reset_pending'],
                    $_SESSION['failed_attempt_count'],
                    $_SESSION['show_forgot_password'],
                    $_SESSION['blocked_email_masked'],
                    $_SESSION['blocked_email_sent'],
                    $_SESSION['blocked_just_now']
                );
                $_SESSION['password_reset_unblocked'] = $wasBlocked;
                header('Location: Login.php?reset=1');
                exit;
            }
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            error_log('Forgot password error: ' . $exception->getMessage());
            $error = 'Password recovery is temporarily unavailable. Please try again later.';
        }
    }
}

$pending = $_SESSION['password_reset_pending'] ?? null;
$verified = $_SESSION['password_reset_verified'] ?? null;
if (is_array($verified) && (int) ($verified['expires_ts'] ?? 0) < time()) {
    unset($_SESSION['password_reset_verified']);
    $verified = null;
}

$step = 'identify';
if (is_array($verified) && !empty($verified['user_id'])) {
    $step = 'reset';
} elseif (is_array($pending) && !empty($pending['otp_id'])) {
    $step = 'verify';
}

if (isset($_GET['sent']) && $step === 'verify') {
    $notice = 'A 6-digit verification code (OTP) has been sent to ' . ($pending['email_masked'] ?? 'your Gmail account') . '. Check your inbox or spam folder.';
} elseif (isset($_GET['resent']) && $step === 'verify') {
    $notice = 'A fresh 6-digit OTP code has been sent to ' . ($pending['email_masked'] ?? 'your Gmail account') . '.';
}

$secondsLeft = $step === 'verify' ? max(0, (int) ($pending['expires_ts'] ?? 0) - time()) : 0;
$resendCooldown = $step === 'verify' ? max(0, 30 - (time() - (int) ($pending['sent_at'] ?? 0))) : 0;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Reset Password | Taekwondo Student Management System</title>
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="login.css">
</head>
<body class="login-page">
  <main class="login-card login-shell login-single">
    <div class="belt-strip-mini" aria-hidden="true">
      <span class="bs-white"></span><span class="bs-yellow"></span><span class="bs-green"></span>
      <span class="bs-blue"></span><span class="bs-red"></span><span class="bs-black"></span>
    </div>
    <a class="login-back" href="Login.php">&larr; Back to log in</a>
    <div class="brand login-brand">TAEKWONDO<br><span>STUDENT MANAGEMENT SYSTEM</span></div>
    <div class="eyebrow">ACCOUNT RECOVERY</div>
    <h1>
      <?php if ($step === 'verify'): ?>
        Verify your Gmail OTP
      <?php elseif ($step === 'reset'): ?>
        Create a new password
      <?php else: ?>
        Forgot your password?
      <?php endif; ?>
    </h1>
    <p class="muted">
      <?php if ($step === 'verify'): ?>
        Confirm your identity using the 6-digit verification code sent to your Gmail account.
      <?php elseif ($step === 'reset'): ?>
        Your identity is verified. Choose a strong new password to regain access.
      <?php else: ?>
        Enter your account email or student ID and we will send a 6-digit OTP to your Gmail address.
      <?php endif; ?>
    </p>

    <ol class="otp-stepper" aria-label="Password reset steps">
      <li class="<?= $step === 'identify' ? 'is-active' : 'is-done' ?>">
        <span class="otp-step-dot"><?= $step === 'identify' ? '1' : '&#10003;' ?></span>
        <span>Find Account</span>
      </li>
      <li class="<?= $step === 'verify' ? 'is-active' : ($step === 'reset' ? 'is-done' : '') ?>">
        <span class="otp-step-dot"><?= $step === 'reset' ? '&#10003;' : '2' ?></span>
        <span>Gmail OTP</span>
      </li>
      <li class="<?= $step === 'reset' ? 'is-active' : '' ?>">
        <span class="otp-step-dot">3</span>
        <span>New Password</span>
      </li>
    </ol>

    <?php if ($notice !== ''): ?>
      <div class="notice notice-green" role="status" style="margin-bottom:14px"><?= e($notice) ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
      <div class="notice notice-red" role="alert" style="margin-bottom:14px"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($step === 'identify'): ?>
      <?php if (!$smtpConfig['configured']): ?>
        <div class="notice notice-yellow" role="status" style="margin-bottom:14px">
          <strong>Gmail SMTP setup required:</strong> Ask an administrator to configure the Gmail sender &amp; App Password in <strong>Account Settings</strong> (or <code>smtp.local.ini</code>) to deliver OTP codes.
        </div>
      <?php endif; ?>

      <form method="post" action="forgot_password.php">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="action" value="request_otp">
        <div class="field">
          <label for="identifier">Registered Gmail, student ID, or username</label>
          <input
            id="identifier"
            name="identifier"
            required
            autocomplete="username"
            autofocus
            value="<?= e($identifierInput) ?>"
            placeholder="e.g. yourname@gmail.com or TKD-..."
          >
        </div>
        <button class="btn btn-primary" type="submit">Send 6-Digit OTP to Gmail</button>
      </form>

    <?php elseif ($step === 'verify'): ?>
      <div class="otp-target-pill">
        <span>Code sent to</span>
        <strong><?= e((string) ($pending['email_masked'] ?? '')) ?></strong>
        <span class="otp-countdown" id="otp-countdown" data-seconds="<?= $secondsLeft ?>">
          <?= sprintf('%d:%02d', intdiv($secondsLeft, 60), $secondsLeft % 60) ?>
        </span>
      </div>

      <form method="post" action="forgot_password.php">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="action" value="verify_otp">
        <div class="field">
          <label for="otp_code">6-Digit Verification Code (OTP)</label>
          <input
            id="otp_code"
            name="otp_code"
            class="otp-code-input"
            type="text"
            inputmode="numeric"
            pattern="[0-9]{6}"
            maxlength="6"
            required
            autofocus
            autocomplete="one-time-code"
            placeholder="000000"
          >
          <small class="field-hint">Enter the 6-digit code from your Gmail inbox to confirm you are the account owner.</small>
        </div>
        <button class="btn btn-primary" type="submit">Verify Identity &amp; Continue</button>
      </form>

      <div class="otp-secondary-actions">
        <form method="post" action="forgot_password.php">
          <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
          <input type="hidden" name="action" value="resend_otp">
          <button
            class="btn btn-secondary btn-small"
            id="resend-otp-btn"
            type="submit"
            data-cooldown="<?= $resendCooldown ?>"
            <?= $resendCooldown > 0 ? 'disabled' : '' ?>
          >
            <?= $resendCooldown > 0 ? "Resend OTP ({$resendCooldown}s)" : 'Resend OTP' ?>
          </button>
        </form>
        <a class="forgot-inline-link" href="forgot_password.php?restart=1">Use a different account</a>
      </div>

    <?php elseif ($step === 'reset'): ?>
      <div class="otp-target-pill otp-target-verified">
        <span>&#10003; Identity verified for</span>
        <strong><?= e((string) ($verified['email_masked'] ?? '')) ?></strong>
      </div>

      <form method="post" action="forgot_password.php">
        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="action" value="reset_password">
        <div class="field">
          <label for="new_password">New password <span class="field-hint">(more than 8 characters)</span></label>
          <div class="password-control">
            <input id="new_password" name="new_password" type="password" minlength="9" maxlength="72" required autofocus autocomplete="new-password" placeholder="Create a strong new password">
            <button class="password-toggle" type="button" aria-controls="new_password" aria-pressed="false">Show</button>
          </div>
          <div class="pw-strength" id="pw-strength" aria-live="polite">
            <div class="pw-strength-bar"><span id="pw-strength-fill"></span></div>
            <small id="pw-strength-text">Include more than 8 characters, at least one letter, and one special symbol (e.g., ! or #).</small>
          </div>
        </div>
        <div class="field">
          <label for="confirm_password">Confirm new password</label>
          <div class="password-control">
            <input id="confirm_password" name="confirm_password" type="password" minlength="9" maxlength="72" required autocomplete="new-password" placeholder="Re-enter your new password">
            <button class="password-toggle" type="button" aria-controls="confirm_password" aria-pressed="false">Show</button>
          </div>
        </div>
        <button class="btn btn-primary" type="submit">Save New Password &amp; Unlock Account</button>
      </form>
    <?php endif; ?>

    <div class="login-account-help">
      <strong>Security protection</strong>
      <p>Accounts are automatically blocked after 5 consecutive wrong password attempts and notified by email. Completing Gmail OTP verification restores your access safely.</p>
    </div>
  </main>

  <script>
    document.addEventListener('DOMContentLoaded', () => {
      document.querySelectorAll('.password-toggle').forEach(toggle => {
        toggle.addEventListener('click', () => {
          const input = document.getElementById(toggle.getAttribute('aria-controls'));
          if (!input) return;
          const show = input.type === 'password';
          input.type = show ? 'text' : 'password';
          toggle.textContent = show ? 'Hide' : 'Show';
          toggle.setAttribute('aria-pressed', String(show));
        });
      });

      const otpInput = document.getElementById('otp_code');
      if (otpInput) {
        otpInput.addEventListener('input', () => {
          otpInput.value = otpInput.value.replace(/\D+/g, '').slice(0, 6);
        });
      }

      const countdownEl = document.getElementById('otp-countdown');
      if (countdownEl) {
        let secs = parseInt(countdownEl.dataset.seconds || '0', 10);
        const timer = setInterval(() => {
          if (secs <= 0) {
            countdownEl.textContent = 'Expired';
            countdownEl.classList.add('is-expired');
            clearInterval(timer);
            return;
          }
          secs -= 1;
          const m = Math.floor(secs / 60);
          const s = String(secs % 60).padStart(2, '0');
          countdownEl.textContent = `${m}:${s}`;
        }, 1000);
      }

      const resendBtn = document.getElementById('resend-otp-btn');
      if (resendBtn) {
        let wait = parseInt(resendBtn.dataset.cooldown || '0', 10);
        if (wait > 0) {
          const cdTimer = setInterval(() => {
            wait -= 1;
            if (wait <= 0) {
              resendBtn.disabled = false;
              resendBtn.textContent = 'Resend OTP';
              clearInterval(cdTimer);
            } else {
              resendBtn.textContent = `Resend OTP (${wait}s)`;
            }
          }, 1000);
        }
      }

      const newPw = document.getElementById('new_password');
      const confirmPw = document.getElementById('confirm_password');
      const fill = document.getElementById('pw-strength-fill');
      const label = document.getElementById('pw-strength-text');
      if (newPw && fill && label) {
        const updateStrength = () => {
          const val = newPw.value;
          const hasLen = [...val].length > 8;
          const hasLetter = /\p{L}/u.test(val);
          const hasSymbol = /[^\p{L}\p{N}\s]/u.test(val);
          const hasNum = /\d/.test(val);
          let score = 0;
          if (hasLen) score += 1;
          if (hasLetter) score += 1;
          if (hasSymbol) score += 1;
          if (hasNum && [...val].length >= 12) score += 1;

          const widths = ['0%', '28%', '55%', '82%', '100%'];
          const classes = ['', 'pw-weak', 'pw-fair', 'pw-good', 'pw-strong'];
          const texts = [
            'Include more than 8 characters, at least one letter, and one special symbol (e.g., ! or #).',
            'Weak — add more characters, a letter, and a special symbol.',
            'Fair — make sure it has >8 characters, a letter, and a symbol.',
            'Strong password — meets all academy security rules.',
            'Very strong password — ready to save.'
          ];
          fill.style.width = val ? widths[score] : '0%';
          fill.className = val ? classes[score] : '';
          label.textContent = val ? texts[score] : texts[0];

          newPw.setCustomValidity(
            val && (!hasLen || !hasLetter || !hasSymbol)
              ? 'Use more than 8 characters, including one letter and one special symbol.'
              : ''
          );
          if (confirmPw) {
            confirmPw.setCustomValidity(
              confirmPw.value && confirmPw.value !== val ? 'The passwords do not match.' : ''
            );
          }
        };
        newPw.addEventListener('input', updateStrength);
        if (confirmPw) {
          confirmPw.addEventListener('input', updateStrength);
        }
      }
    });
  </script>
</body>
</html>
