<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
start_app_session();

if (!empty($_SESSION['user'])) {
    if ((string) ($_SESSION['user']['role'] ?? '') === 'student') {
        http_response_code(403);
        exit('Student accounts are read-only.');
    }
    header('Location: admin_dashboard.php');
    exit;
}

$message = '';
$error = '';
$userCount = null;
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

try {
    $pdo = db();
    $userCount = (int) $pdo->query('SELECT COUNT(*) FROM app_users')->fetchColumn();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
            throw new InvalidArgumentException('Your form expired. Reload the page and try again.');
        }
        if ($userCount > 0) {
            $error = 'Accounts already exist. First-time setup is only available before creating system accounts.';
        } else {
            $username = (string) ($_POST['username'] ?? '');
            $password = (string) ($_POST['password'] ?? '');
            if ($username === '' || strlen($username) > 150 || preg_match('/\s/u', $username) !== 0 || strlen($password) < 8 || strlen($password) > 72) {
                throw new InvalidArgumentException('Use a username of up to 150 characters without spaces and a password between 8 and 72 characters.');
            }
            $stmt = $pdo->prepare("INSERT INTO app_users (username, password_hash, role) VALUES (?, ?, 'admin')");
            $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);
            $message = 'Administrator created. You can now sign in.';
            $userCount = 1;
        }
    }
} catch (InvalidArgumentException $exception) {
    $error = $exception->getMessage();
} catch (PDOException $exception) {
    $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
    $driverCode = (int) ($exception->errorInfo[1] ?? 0);
    $rawMessage = $exception->getMessage();
    if ($driverCode === 1062) {
        $error = 'That username is already in use. Choose another username.';
    } elseif ($driverCode === 1049) {
        $error = 'Database "taekwondo_management" does not exist yet. Open database.sql in MySQL Workbench 8.0 CE and execute it first.';
    } elseif ($driverCode === 1045) {
        $error = 'MySQL rejected the username or password. Set your MySQL Workbench password in db.local.ini (copied from db.local.ini.example) or config.php.';
    } elseif ($driverCode === 2002 || $driverCode === 2003) {
        $error = 'Cannot reach MySQL Server on the configured host/port. Make sure your MySQL 8.0 service is running and check the port in config.php or db.local.ini.';
    } elseif (stripos($rawMessage, 'caching_sha2_password') !== false) {
        $error = 'Your PHP version does not support MySQL 8 caching_sha2_password. Use PHP 8.x or alter your MySQL user to mysql_native_password.';
    } else {
        error_log('Administrator setup database operation failed (' . $sqlState . '/' . $driverCode . ').');
        $error = 'Database access failed. Verify MySQL 8.0 is running, execute database.sql in MySQL Workbench, and check config.php or db.local.ini.';
    }
} catch (Throwable $exception) {
    error_log('Administrator setup failed.');
    $error = 'Administrator setup failed. Check the PHP server error log.';
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>First-time setup | Taekwondo Management</title><link rel="stylesheet" href="styles.css"><link rel="stylesheet" href="login.css"></head>
<body class="login-page"><main class="login-card"><div class="eyebrow">FIRST-TIME SETUP</div><h1>Create administrator</h1><p class="muted">This creates the first administrator login. No student or activity records are added.</p><?php if ($message): ?><div class="notice notice-green" role="status"><?= e($message) ?> <a href="Login.php">Sign in</a></div><?php elseif ($error): ?><div class="notice notice-yellow" role="alert"><?= e($error) ?></div><?php endif; ?><?php if ($userCount === 0 && !$message): ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><div class="field"><label for="username">Username (no spaces)</label><input id="username" name="username" maxlength="150" pattern="\S+" title="Username cannot contain spaces." autocomplete="username" required></div><div class="field"><label for="password">Password (8–72 characters)</label><input id="password" name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required></div><button class="btn btn-primary" type="submit">Create administrator</button></form><?php endif; ?></main></body></html>
