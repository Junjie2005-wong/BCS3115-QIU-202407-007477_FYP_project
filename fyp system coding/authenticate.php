<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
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
    ensure_student_account_links($pdo);
    $stmt = $pdo->prepare(
        'SELECT u.id, u.username, u.password_hash, u.role, u.student_id, u.status
         FROM app_users u
         LEFT JOIN students s ON s.id = u.student_id
         WHERE u.username = ?
            OR (u.role = \'student\' AND (
                s.student_code = ?
                OR (s.email = ? AND (
                    SELECT COUNT(*) FROM students email_match WHERE email_match.email = s.email
                ) = 1)
            ))
         ORDER BY CASE
             WHEN u.username = ? THEN 0
             WHEN s.student_code = ? THEN 1
             ELSE 2
         END
         LIMIT 1'
    );
    $stmt->execute([$identifier, $identifier, $identifier, $identifier, $identifier]);
    $user = $stmt->fetch();
} catch (Throwable $exception) {
    http_response_code(503);
    exit('Sign-in is temporarily unavailable. Please try again later.');
}

$validRoles = ['admin', 'coach', 'student'];
if (!$user || !password_verify($password, $user['password_hash']) || !in_array($user['role'], $validRoles, true)) {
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

$studentId = $user['student_id'] === null ? null : (int) $user['student_id'];
if ($user['role'] === 'student' && $studentId === null) {
    $studentLookup = $pdo->prepare('SELECT id FROM students WHERE student_code = ? LIMIT 1');
    $studentLookup->execute([$identifier]);
    $linkedStudent = $studentLookup->fetchColumn();
    if ($linkedStudent === false) {
        $studentLookup = $pdo->prepare('SELECT MIN(id) FROM students WHERE email = ? HAVING COUNT(*) = 1');
        $studentLookup->execute([$identifier]);
        $linkedStudent = $studentLookup->fetchColumn();
    }
    if ($linkedStudent !== false) {
        $studentId = (int) $linkedStudent;
        $linkAccount = $pdo->prepare('UPDATE app_users SET student_id = ? WHERE id = ? AND student_id IS NULL');
        $linkAccount->execute([$studentId, (int) $user['id']]);
    }
}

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
unset($_SESSION['qr_attendance_claim']);
header('Location: ' . ($user['role'] === 'student' ? 'student_dashboard.php' : 'admin_dashboard.php'));
exit;
