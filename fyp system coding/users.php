<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
start_app_session();
require_roles(['admin', 'coach']);

$csrfToken = csrf_token();
$message = '';
$error = '';
$staffUsers = [];
$currentUserId = (int) ($_SESSION['user']['id'] ?? 0);
$isAdmin = (string) ($_SESSION['user']['role'] ?? '') === 'admin';

try {
    $pdo = db();
    ensure_student_account_links($pdo);
    ensure_login_security_schema($pdo);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
            throw new InvalidArgumentException('Your form expired. Reload the page and try again.');
        }

        $action = (string) ($_POST['action'] ?? 'create_staff');
        if ($action === 'create_staff') {
            $username = trim((string) ($_POST['username'] ?? ''));
            $role = (string) ($_POST['role'] ?? 'coach');
            $password = (string) ($_POST['password'] ?? '');
            if ($username === '' || strlen($username) > 150 || preg_match('/\s/u', $username) !== 0) {
                throw new InvalidArgumentException('Usernames must be 150 characters or fewer and cannot contain spaces.');
            }
            if (!in_array($role, ['coach', 'admin'], true)) {
                throw new InvalidArgumentException('Select coach or admin as the staff role.');
            }
            if (!$isAdmin && $role === 'admin') {
                throw new InvalidArgumentException('Coaches can create coach accounts but cannot create administrator accounts.');
            }
            if (strlen($password) < 8 || strlen($password) > 72) {
                throw new InvalidArgumentException('Passwords must be between 8 and 72 characters.');
            }
            $stmt = $pdo->prepare(
                "INSERT INTO app_users (username, password_hash, role, status) VALUES (?, ?, ?, 'active')"
            );
            $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $role]);
            $message = ucfirst($role) . ' account created for ' . $username . '.';
        } elseif ($action === 'toggle_status') {
            $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            $newStatus = (string) ($_POST['status'] ?? '');
            if (!$userId || !in_array($newStatus, ['active', 'inactive'], true)) {
                throw new InvalidArgumentException('Select a valid account and status.');
            }
            if ($userId === $currentUserId && $newStatus !== 'active') {
                throw new InvalidArgumentException('You cannot deactivate your own currently signed-in account.');
            }
            if ($newStatus === 'active') {
                $stmt = $pdo->prepare(
                    "UPDATE app_users
                     SET status = 'active', failed_login_attempts = 0, locked_at = NULL, last_failed_login_at = NULL
                     WHERE id = ? AND role IN ('admin', 'coach')"
                );
                $stmt->execute([$userId]);
                $message = 'Staff account activated and login lockout cleared.';
            } else {
                $stmt = $pdo->prepare("UPDATE app_users SET status = ? WHERE id = ? AND role IN ('admin', 'coach')");
                $stmt->execute([$newStatus, $userId]);
                $message = 'Staff account status updated to ' . $newStatus . '.';
            }
        } elseif ($action === 'reset_password') {
            $userId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            $password = (string) ($_POST['password'] ?? '');
            if (!$userId || strlen($password) < 8 || strlen($password) > 72) {
                throw new InvalidArgumentException('Enter a valid password between 8 and 72 characters.');
            }
            $stmt = $pdo->prepare(
                "UPDATE app_users
                 SET password_hash = ?,
                     status = CASE WHEN locked_at IS NOT NULL THEN 'active' ELSE status END,
                     failed_login_attempts = 0,
                     locked_at = NULL,
                     last_failed_login_at = NULL
                 WHERE id = ? AND role IN ('admin', 'coach')"
            );
            $stmt->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
            $message = 'Staff password updated and any login lock cleared.';
        }
    }

    $staffUsers = $pdo->query(
        "SELECT id, username, role, status, failed_login_attempts, locked_at, created_at
         FROM app_users
         WHERE role IN ('admin', 'coach')
         ORDER BY FIELD(role, 'admin', 'coach'), username ASC"
    )->fetchAll();
} catch (InvalidArgumentException | PDOException $exception) {
    $error = $exception instanceof PDOException && (int) ($exception->errorInfo[1] ?? 0) === 1062
        ? 'That username is already in use.'
        : $exception->getMessage();
} catch (Throwable $exception) {
    $error = 'Unable to load staff accounts: ' . $exception->getMessage();
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Staff Accounts | Taekwondo Student Management</title>
  <link rel="stylesheet" href="styles.css">
</head>
<body class="page-module" data-page="users">
  <div class="app">
    <?php render_sidebar('users'); ?>
    <main class="main">
      <header class="topbar">
        <div class="topbar-title"><div class="eyebrow">ACADEMY PORTAL</div><h1>Staff Accounts</h1></div>
        <div class="user"><?= e(ucfirst((string) $_SESSION['user']['role'])) ?></div>
      </header>
      <section class="content">
        <div class="container">
          <div class="page-intro">
            <div>
              <h2>Administrator &amp; coach access</h2>
              <p class="muted"><?= $isAdmin ? 'Create coach or administrator logins and manage staff access.' : 'Create coach logins and manage staff access. Coaches cannot create administrator accounts.' ?></p>
            </div>
          </div>
          <?php if ($message): ?><div class="notice notice-green section-gap"><?= e($message) ?></div><?php endif; ?>
          <?php if ($error): ?><div class="notice notice-yellow section-gap" role="alert"><?= e($error) ?></div><?php endif; ?>

          <div class="grid grid-2 section-gap">
            <div class="card">
              <div class="card-title">Create staff account</div>
              <p class="muted">Staff accounts can record attendance, manage students, and run performance predictions.</p>
              <form method="post">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action" value="create_staff">
                <div class="field">
                  <label for="username">Username or email (no spaces)</label>
                  <input id="username" name="username" maxlength="150" pattern="\S+" title="Username cannot contain spaces." autocomplete="off" required>
                </div>
                <div class="field">
                  <label for="role">Role</label>
                  <?php if ($isAdmin): ?>
                    <select id="role" name="role" required>
                      <option value="coach">Coach</option>
                      <option value="admin">Administrator</option>
                    </select>
                  <?php else: ?>
                    <input id="role" type="text" value="Coach" disabled>
                    <input type="hidden" name="role" value="coach">
                  <?php endif; ?>
                </div>
                <div class="field">
                  <label for="password">Password (8–72 characters)</label>
                  <input id="password" name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
                </div>
                <button class="btn btn-primary" type="submit">Create staff account</button>
              </form>
            </div>

            <div class="card">
              <div class="card-title">Existing staff accounts</div>
              <?php if (!$staffUsers): ?>
                <div class="empty-state"><strong>No staff accounts found</strong></div>
              <?php else: ?>
                <div class="student-list">
                  <?php foreach ($staffUsers as $staff): ?>
                    <?php $isBlocked = $staff['status'] === 'inactive' && !empty($staff['locked_at']); ?>
                    <div class="student-row">
                      <div>
                        <strong><?= e((string) $staff['username']) ?></strong>
                        <?php if ($isBlocked): ?>
                          <span class="status-pill status-blocked">Blocked &middot; <?= (int) $staff['failed_login_attempts'] ?> failed logins</span>
                        <?php else: ?>
                          <span class="status-pill <?= $staff['status'] === 'active' ? 'status-active' : 'status-inactive' ?>"><?= e((string) $staff['status']) ?></span>
                        <?php endif; ?>
                      </div>
                      <small>Role: <?= e(ucfirst((string) $staff['role'])) ?> · Created <?= e(substr((string) $staff['created_at'], 0, 10)) ?><?= $isBlocked ? ' · Blocked ' . e((string) $staff['locked_at']) : '' ?></small>
                      <details class="event-editor">
                        <summary>Manage access / reset password</summary>
                        <?php if ((int) $staff['id'] !== $currentUserId): ?>
                          <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="action" value="toggle_status">
                            <input type="hidden" name="user_id" value="<?= (int) $staff['id'] ?>">
                            <input type="hidden" name="status" value="<?= $staff['status'] === 'active' ? 'inactive' : 'active' ?>">
                            <button class="btn btn-secondary btn-small" type="submit"><?= $staff['status'] === 'active' ? 'Deactivate account' : ($isBlocked ? 'Unblock account' : 'Activate account') ?></button>
                          </form>
                        <?php endif; ?>
                        <form method="post">
                          <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                          <input type="hidden" name="action" value="reset_password">
                          <input type="hidden" name="user_id" value="<?= (int) $staff['id'] ?>">
                          <div class="field"><label for="pw-<?= (int) $staff['id'] ?>">New password (8–72 chars)</label><input id="pw-<?= (int) $staff['id'] ?>" name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required></div>
                          <button class="btn btn-primary btn-small" type="submit">Update password</button>
                        </form>
                      </details>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </section>
    </main>
  </div>
  <script src="app.js"></script>
</body>
</html>
