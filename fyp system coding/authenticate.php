<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/registration_email.php';
start_app_session();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Use the sign-in form to continue.');
}

$identifier = trim((string) ($_POST['identifier'] ?? ''));
$password = (string) ($_POST['password'] ?? '');
if ($identifier === '' || $password === '') {
    header('Location: Login.php?error=1');
    exit;
}

try {
    $pdo = db();
    $user = find_user_for_auth($pdo, $identifier);
} catch (Throwable $exception) {
    error_log('Sign-in lookup error: ' . $exception->getMessage());
    http_response_code(503);
    exit('Sign-in is temporarily unavailable. Please try again later.');
}

$validRoles = ['admin', 'coach', 'student'];

if (!$user || !in_array($user['role'], $validRoles, true)) {
    $_SESSION['last_login_identifier'] = $identifier;
    $_SESSION['show_forgot_password'] = true;
    $_SESSION['failed_attempt_count'] = 1;
    header('Location: Login.php?error=1');
    exit;
}

$isLockedBlock = $user['status'] === 'inactive'
    && ($user['locked_at'] !== null || (int) $user['failed_login_attempts'] >= MAX_FAILED_LOGIN_ATTEMPTS);

if ($isLockedBlock) {
    $accountEmail = resolve_account_email($user);
    $_SESSION['last_login_identifier'] = $identifier;
    $_SESSION['show_forgot_password'] = true;
    $_SESSION['failed_attempt_count'] = MAX_FAILED_LOGIN_ATTEMPTS;
    $_SESSION['blocked_email_masked'] = $accountEmail !== null ? mask_email_address($accountEmail) : '';
    $_SESSION['blocked_email_sent'] = false;
    $_SESSION['blocked_just_now'] = false;
    header('Location: Login.php?blocked=1');
    exit;
}

if (!password_verify($password, (string) $user['password_hash'])) {
    $newAttempts = (int) $user['failed_login_attempts'] + 1;
    $_SESSION['last_login_identifier'] = $identifier;
    $_SESSION['show_forgot_password'] = true;
    $_SESSION['failed_attempt_count'] = $newAttempts;

    if ($newAttempts >= MAX_FAILED_LOGIN_ATTEMPTS) {
        try {
            $blockStmt = $pdo->prepare(
                "UPDATE app_users
                 SET failed_login_attempts = ?, status = 'inactive', locked_at = NOW(), last_failed_login_at = NOW()
                 WHERE id = ?"
            );
            $blockStmt->execute([$newAttempts, (int) $user['id']]);
        } catch (Throwable $exception) {
            error_log('Failed to block account after max attempts: ' . $exception->getMessage());
        }

        $accountEmail = resolve_account_email($user);
        $emailSent = false;
        if ($accountEmail !== null) {
            $displayName = trim((string) ($user['student_full_name'] ?? '')) ?: (string) $user['username'];
            $ipAddress = trim((string) ($_SERVER['REMOTE_ADDR'] ?? 'Unknown'));
            $blockedAt = date('Y-m-d H:i:s');
            try {
                send_account_blocked_warning_email(
                    $accountEmail,
                    $displayName,
                    (string) $user['username'],
                    $ipAddress,
                    $blockedAt
                );
                $emailSent = true;
            } catch (Throwable $mailException) {
                error_log('Account blocked warning email failed: ' . $mailException->getMessage());
            }
        }

        $_SESSION['blocked_email_masked'] = $accountEmail !== null ? mask_email_address($accountEmail) : '';
        $_SESSION['blocked_email_sent'] = $emailSent;
        $_SESSION['blocked_just_now'] = true;
        header('Location: Login.php?blocked=1');
        exit;
    }

    try {
        $incStmt = $pdo->prepare(
            'UPDATE app_users SET failed_login_attempts = ?, last_failed_login_at = NOW() WHERE id = ?'
        );
        $incStmt->execute([$newAttempts, (int) $user['id']]);
    } catch (Throwable $exception) {
        error_log('Failed to increment login attempts: ' . $exception->getMessage());
    }

    header('Location: Login.php?error=1');
    exit;
}

if ($user['status'] === 'inactive') {
    header('Location: Login.php?inactive=1');
    exit;
}
if ($user['status'] !== 'active') {
    header('Location: Login.php?pending=1');
    exit;
}

if ((int) $user['failed_login_attempts'] > 0 || $user['locked_at'] !== null) {
    try {
        $resetStmt = $pdo->prepare(
            'UPDATE app_users SET failed_login_attempts = 0, locked_at = NULL, last_failed_login_at = NULL WHERE id = ?'
        );
        $resetStmt->execute([(int) $user['id']]);
    } catch (Throwable $exception) {
        error_log('Failed to reset login attempts on success: ' . $exception->getMessage());
    }
}

$studentId = $user['student_id'] === null ? null : (int) $user['student_id'];
if ($user['role'] === 'student' && $studentId === null) {
    $studentLookup = $pdo->prepare('SELECT id FROM students WHERE LOWER(student_code) = LOWER(?) LIMIT 1');
    $studentLookup->execute([$identifier]);
    $linkedStudent = $studentLookup->fetchColumn();
    if ($linkedStudent === false) {
        $studentLookup = $pdo->prepare('SELECT MIN(id) FROM students WHERE LOWER(email) = LOWER(?) HAVING COUNT(*) = 1');
        $studentLookup->execute([$identifier]);
        $linkedStudent = $studentLookup->fetchColumn();
    }
    if ($linkedStudent !== false) {
        $studentId = (int) $linkedStudent;
        $linkAccount = $pdo->prepare('UPDATE app_users SET student_id = ? WHERE id = ? AND student_id IS NULL');
        $linkAccount->execute([$studentId, (int) $user['id']]);
    }
}

unset(
    $_SESSION['last_login_identifier'],
    $_SESSION['show_forgot_password'],
    $_SESSION['failed_attempt_count'],
    $_SESSION['blocked_email_masked'],
    $_SESSION['blocked_email_sent'],
    $_SESSION['blocked_just_now'],
    $_SESSION['password_reset_pending'],
    $_SESSION['password_reset_verified'],
    $_SESSION['qr_attendance_claim']
);

session_regenerate_id(true);
$_SESSION['user_id'] = (int) $user['id'];
$_SESSION['role'] = (string) $user['role'];
$_SESSION['student_id'] = $studentId;
$_SESSION['user'] = [
    'id' => (int) $user['id'],
    'username' => (string) $user['username'],
    'role' => (string) $user['role'],
    'student_id' => $studentId,
];

$pendingClassToken = (string) ($_SESSION['pending_class_checkin_token'] ?? '');
unset($_SESSION['pending_class_checkin_token']);
if ($user['role'] === 'student' && $pendingClassToken !== '') {
    header('Location: class-checkin.php?token=' . rawurlencode($pendingClassToken));
    exit;
}
header('Location: ' . ($user['role'] === 'student' ? 'student_dashboard.php' : 'admin_dashboard.php'));
exit;
