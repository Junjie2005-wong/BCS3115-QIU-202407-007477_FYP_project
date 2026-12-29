<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/random_forest.php';
start_app_session();
require_login();

$isStaff = in_array((string) $_SESSION['user']['role'], ['admin', 'coach'], true);
$csrfToken = csrf_token();
$message = '';
$error = '';
$photoNotice = $_SESSION['id_photo_flash'] ?? null;
unset($_SESSION['id_photo_flash']);

$students = [];
$pendingRegistrations = [];
$selectedStudent = null;
$selectedStudentAccount = null;
$selectedStudentActivity = [
    'attendance' => [],
    'achievements' => [],
    'gradings' => [],
    'prediction' => null,
    'training_attended' => 0,
    'training_total' => 0,
];
$totalActiveStudents = 0;
$totalInactiveStudents = 0;
$studentResultCount = 0;
$studentSearch = $isStaff ? trim((string) ($_GET['q'] ?? '')) : '';
$statusFilter = $isStaff && in_array((string) ($_GET['status'] ?? ''), ['active', 'inactive'], true)
    ? (string) $_GET['status']
    : 'active';
$showAllStudents = $isStaff && (
    ($_GET['view'] ?? '') === 'all'
    || $statusFilter === 'inactive'
    || $studentSearch === ''
);
$selectedStudentId = $isStaff ? filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT) : false;
$showAddStudentForm = false;

function student_valid_date(string $value): bool
{
    if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value)) {
        return false;
    }
    [$year, $month, $day] = array_map('intval', explode('-', $value));
    return checkdate($month, $day, $year);
}

try {
    if (strlen($studentSearch) > 100) {
        throw new InvalidArgumentException('Search text must be 100 characters or fewer.');
    }
    $pdo = db();
    ensure_student_account_links($pdo);
    ensure_id_photo_columns($pdo);
    ensure_student_qr_tokens($pdo);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        require_roles(['admin', 'coach']);
        if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
            throw new InvalidArgumentException('Your form expired. Reload the page and try again.');
        }

        $action = (string) ($_POST['action'] ?? 'create_student');
        $showAddStudentForm = $action === 'create_student';

        if ($action === 'approve_registration') {
            $accountId = filter_var($_POST['account_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$accountId) {
                throw new InvalidArgumentException('Select a valid student registration.');
            }
            $pdo->beginTransaction();
            try {
                $approveAccount = $pdo->prepare(
                    "UPDATE app_users SET status = 'active'
                     WHERE id = ? AND role = 'student' AND status = 'pending'"
                );
                $approveAccount->execute([$accountId]);
                if ($approveAccount->rowCount() !== 1) {
                    throw new InvalidArgumentException('This registration is no longer pending.');
                }
                $approveStudent = $pdo->prepare(
                    "UPDATE students SET account_status = 'active'
                     WHERE id = (SELECT student_id FROM app_users WHERE id = ?) AND account_status = 'pending'"
                );
                $approveStudent->execute([$accountId]);
                if ($approveStudent->rowCount() !== 1) {
                    throw new InvalidArgumentException('The student profile could not be activated.');
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                $pdo->rollBack();
                throw $exception;
            }
            $message = 'Registration approved. The student can now sign in.';
        } elseif ($action === 'reject_registration') {
            $accountId = filter_var($_POST['account_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$accountId) {
                throw new InvalidArgumentException('Select a valid student registration.');
            }
            $pdo->beginTransaction();
            try {
                $lookup = $pdo->prepare(
                    "SELECT u.student_id, s.id_photo_path
                     FROM app_users u
                     JOIN students s ON s.id = u.student_id
                     WHERE u.id = ? AND u.role = 'student' AND u.status = 'pending' AND s.account_status = 'pending'
                     FOR UPDATE"
                );
                $lookup->execute([$accountId]);
                $pending = $lookup->fetch();
                if (!$pending) {
                    throw new InvalidArgumentException('This registration is no longer pending.');
                }
                $deleteUser = $pdo->prepare("DELETE FROM app_users WHERE id = ? AND role = 'student' AND status = 'pending'");
                $deleteUser->execute([$accountId]);
                $deleteStudent = $pdo->prepare("DELETE FROM students WHERE id = ? AND account_status = 'pending'");
                $deleteStudent->execute([(int) $pending['student_id']]);
                $pdo->commit();
                if (!empty($pending['id_photo_path'])) {
                    delete_id_photo((string) $pending['id_photo_path']);
                }
            } catch (Throwable $exception) {
                $pdo->rollBack();
                throw $exception;
            }
            $message = 'Pending registration rejected and removed.';
        } elseif ($action === 'update_student') {
            $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$studentId || $studentId < 1) {
                throw new InvalidArgumentException('Select a valid student profile.');
            }
            $selectedStudentId = (int) $studentId;
            $name = trim((string) ($_POST['full_name'] ?? ''));
            $code = trim((string) ($_POST['student_code'] ?? ''));
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $phone = trim((string) ($_POST['phone'] ?? ''));
            $emergency = trim((string) ($_POST['emergency_contact'] ?? ''));
            $belt = trim((string) ($_POST['belt_level'] ?? ''));
            $dob = trim((string) ($_POST['date_of_birth'] ?? ''));
            $accountStatus = (string) ($_POST['account_status'] ?? 'active');

            if ($name === '' || strlen($name) > 150) {
                throw new InvalidArgumentException('Full name is required (max 150 characters).');
            }
            if ($code === '' || strlen($code) > 50) {
                throw new InvalidArgumentException('Student code is required (max 50 characters).');
            }
            if ($email !== '' && (strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
                throw new InvalidArgumentException('Enter a valid email address.');
            }
            if ($belt !== '' && !in_array($belt, BELT_LEVELS, true)) {
                throw new InvalidArgumentException('Select a valid belt level.');
            }
            if ($dob !== '' && !student_valid_date($dob)) {
                throw new InvalidArgumentException('Enter a valid date of birth.');
            }
            if (!in_array($accountStatus, ['active', 'inactive'], true)) {
                throw new InvalidArgumentException('Select a valid account status.');
            }

            $pdo->beginTransaction();
            try {
                $update = $pdo->prepare(
                    'UPDATE students
                     SET full_name = ?, student_code = ?, email = ?, phone = ?, emergency_contact = ?,
                         belt_level = ?, date_of_birth = ?, account_status = ?
                     WHERE id = ?'
                );
                $update->execute([
                    $name,
                    $code,
                    $email ?: null,
                    $phone ?: null,
                    $emergency ?: null,
                    $belt ?: null,
                    $dob ?: null,
                    $accountStatus,
                    $studentId,
                ]);
                if ($accountStatus === 'active') {
                    ensure_login_security_schema($pdo);
                    $syncUser = $pdo->prepare(
                        "UPDATE app_users
                         SET status = 'active', failed_login_attempts = 0, locked_at = NULL, last_failed_login_at = NULL
                         WHERE student_id = ? AND role = 'student' AND status IN ('active', 'inactive')"
                    );
                    $syncUser->execute([$studentId]);
                } else {
                    $syncUser = $pdo->prepare(
                        "UPDATE app_users SET status = ? WHERE student_id = ? AND role = 'student' AND status IN ('active', 'inactive')"
                    );
                    $syncUser->execute([$accountStatus, $studentId]);
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                $pdo->rollBack();
                throw $exception;
            }
            $message = 'Student profile updated successfully.';
        } elseif ($action === 'save_student_login') {
            $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$studentId || $studentId < 1) {
                throw new InvalidArgumentException('Select a valid student profile.');
            }
            $selectedStudentId = (int) $studentId;
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            if ($username === '' || strlen($username) > 150 || preg_match('/\s/u', $username) !== 0) {
                throw new InvalidArgumentException('Student login usernames must be 150 characters or fewer and cannot contain spaces.');
            }
            if (strlen($password) < 8 || strlen($password) > 72) {
                throw new InvalidArgumentException('Passwords must be between 8 and 72 characters.');
            }

            $studentLookup = $pdo->prepare('SELECT id, account_status FROM students WHERE id = ?');
            $studentLookup->execute([$studentId]);
            $studentRecord = $studentLookup->fetch();
            if (!$studentRecord) {
                throw new InvalidArgumentException('Student profile not found.');
            }
            $existingAccount = $pdo->prepare("SELECT id FROM app_users WHERE student_id = ? AND role = 'student'");
            $existingAccount->execute([$studentId]);
            $accountRowId = $existingAccount->fetchColumn();
            $targetStatus = in_array((string) $studentRecord['account_status'], ['active', 'inactive'], true)
                ? (string) $studentRecord['account_status']
                : 'active';

            if ($accountRowId) {
                ensure_login_security_schema($pdo);
                $upd = $pdo->prepare(
                    'UPDATE app_users
                     SET username = ?, password_hash = ?, status = ?,
                         failed_login_attempts = 0, locked_at = NULL, last_failed_login_at = NULL
                     WHERE id = ?'
                );
                $upd->execute([$username, password_hash($password, PASSWORD_DEFAULT), $targetStatus, (int) $accountRowId]);
                $message = 'Student login credentials updated.';
            } else {
                $ins = $pdo->prepare(
                    "INSERT INTO app_users (username, password_hash, role, student_id, status) VALUES (?, ?, 'student', ?, ?)"
                );
                $ins->execute([$username, password_hash($password, PASSWORD_DEFAULT), $studentId, $targetStatus]);
                $message = 'Student login account created.';
            }
        } elseif ($action === 'delete_student') {
            $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$studentId || $studentId < 1) {
                throw new InvalidArgumentException('Select a valid student to delete.');
            }
            $pdo->beginTransaction();
            try {
                $lookup = $pdo->prepare('SELECT id_photo_path FROM students WHERE id = ? FOR UPDATE');
                $lookup->execute([$studentId]);
                $studentRow = $lookup->fetch();
                if (!$studentRow) {
                    throw new InvalidArgumentException('The selected student no longer exists.');
                }
                $deleteUser = $pdo->prepare("DELETE FROM app_users WHERE student_id = ? AND role = 'student'");
                $deleteUser->execute([$studentId]);
                $deleteStudent = $pdo->prepare('DELETE FROM students WHERE id = ?');
                $deleteStudent->execute([$studentId]);
                $pdo->commit();
                if (!empty($studentRow['id_photo_path'])) {
                    delete_id_photo((string) $studentRow['id_photo_path']);
                }
            } catch (Throwable $exception) {
                $pdo->rollBack();
                throw $exception;
            }
            $selectedStudentId = false;
            $message = 'Student profile and linked records deleted.';
        } else {
            $name = trim((string) ($_POST['full_name'] ?? ''));
            $code = trim((string) ($_POST['student_code'] ?? ''));
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $belt = trim((string) ($_POST['belt_level'] ?? ''));
            $dob = trim((string) ($_POST['date_of_birth'] ?? ''));

            if ($name === '' || $code === '' || $username === '') {
                throw new InvalidArgumentException('Full name, student code, and login username are required.');
            }
            if (strlen($username) > 150 || preg_match('/\s/u', $username) !== 0) {
                throw new InvalidArgumentException('Student login usernames must be 150 characters or fewer and cannot contain spaces.');
            }
            if (strlen($password) < 8 || strlen($password) > 72) {
                throw new InvalidArgumentException('Student passwords must be between 8 and 72 characters.');
            }
            if ($email !== '' && (strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
                throw new InvalidArgumentException('Enter a valid email address.');
            }
            if ($belt !== '' && !in_array($belt, BELT_LEVELS, true)) {
                throw new InvalidArgumentException('Select a valid belt level.');
            }
            if ($dob !== '' && !student_valid_date($dob)) {
                throw new InvalidArgumentException('Enter a valid date of birth.');
            }

            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare(
                    "INSERT INTO students
                        (full_name, student_code, email, phone, emergency_contact, belt_level, date_of_birth, qr_token, account_status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active')"
                );
                $stmt->execute([
                    $name,
                    $code,
                    $email ?: null,
                    trim((string) ($_POST['phone'] ?? '')) ?: null,
                    trim((string) ($_POST['emergency_contact'] ?? '')) ?: null,
                    $belt ?: null,
                    $dob ?: null,
                    bin2hex(random_bytes(32)),
                ]);
                $studentId = (int) $pdo->lastInsertId();
                $account = $pdo->prepare(
                    "INSERT INTO app_users (username, password_hash, role, student_id, status)
                     VALUES (?, ?, 'student', ?, 'active')"
                );
                $account->execute([$username, password_hash($password, PASSWORD_DEFAULT), $studentId]);
                $pdo->commit();
            } catch (Throwable $exception) {
                $pdo->rollBack();
                throw $exception;
            }
            $message = 'Student saved. Student sign-in credentials have been created.';
            $showAddStudentForm = false;
        }
    }

    if ($isStaff) {
        try {
            ensure_prediction_feature_columns($pdo);
        } catch (Throwable $ignored) {
        }
        $totalActiveStudents = (int) $pdo->query(
            "SELECT COUNT(*) FROM students WHERE account_status = 'active'"
        )->fetchColumn();
        $totalInactiveStudents = (int) $pdo->query(
            "SELECT COUNT(*) FROM students WHERE account_status = 'inactive'"
        )->fetchColumn();

        if ($selectedStudentId && $selectedStudentId > 0) {
            $detailStmt = $pdo->prepare(
                'SELECT id, full_name, student_code, email, phone, emergency_contact,
                        account_status, belt_level, date_of_birth, qr_token, id_photo_path, created_at
                 FROM students WHERE id = ?'
            );
            $detailStmt->execute([$selectedStudentId]);
            $selectedStudent = $detailStmt->fetch() ?: null;
            if (!$selectedStudent) {
                $error = 'The requested student profile could not be found.';
            } else {
                $accStmt = $pdo->prepare("SELECT id, username, status FROM app_users WHERE student_id = ? AND role = 'student'");
                $accStmt->execute([$selectedStudentId]);
                $selectedStudentAccount = $accStmt->fetch() ?: null;
            }
        }

        if ($studentSearch !== '') {
            $searchPattern = '%' . $studentSearch . '%';
            $searchWhere = "account_status IN ('active', 'inactive')
                AND (full_name LIKE ? OR student_code LIKE ? OR email LIKE ? OR phone LIKE ?)";
            $countStmt = $pdo->prepare("SELECT COUNT(*) FROM students WHERE {$searchWhere}");
            $countStmt->execute(array_fill(0, 4, $searchPattern));
            $studentResultCount = (int) $countStmt->fetchColumn();

            $studentStmt = $pdo->prepare(
                "SELECT s.id, s.full_name, s.student_code, s.email, s.phone, s.emergency_contact,
                        s.account_status, s.belt_level, s.date_of_birth, s.qr_token, s.id_photo_path, s.created_at,
                        mp.predicted_level, mp.performance_score, mp.risk_level
                 FROM students s
                 LEFT JOIN (
                     SELECT p.student_id, p.predicted_level, p.performance_score, p.risk_level
                     FROM model_predictions p
                     JOIN (SELECT student_id, MAX(id) AS latest_id FROM model_predictions GROUP BY student_id) latest
                       ON latest.latest_id = p.id
                 ) mp ON mp.student_id = s.id
                 WHERE {$searchWhere}
                 ORDER BY s.full_name ASC, s.id ASC LIMIT 25"
            );
            $studentStmt->execute(array_fill(0, 4, $searchPattern));
            $students = $studentStmt->fetchAll();
        } elseif ($showAllStudents) {
            $studentResultCount = $statusFilter === 'inactive' ? $totalInactiveStudents : $totalActiveStudents;
            $listStmt = $pdo->prepare(
                "SELECT s.id, s.full_name, s.student_code, s.email, s.phone, s.emergency_contact,
                        s.account_status, s.belt_level, s.date_of_birth, s.created_at,
                        mp.predicted_level, mp.performance_score, mp.risk_level
                 FROM students s
                 LEFT JOIN (
                     SELECT p.student_id, p.predicted_level, p.performance_score, p.risk_level
                     FROM model_predictions p
                     JOIN (SELECT student_id, MAX(id) AS latest_id FROM model_predictions GROUP BY student_id) latest
                       ON latest.latest_id = p.id
                 ) mp ON mp.student_id = s.id
                 WHERE s.account_status = ?
                 ORDER BY s.full_name ASC, s.id ASC"
            );
            $listStmt->execute([$statusFilter]);
            $students = $listStmt->fetchAll();
        } else {
            $studentResultCount = min(1, $totalActiveStudents);
            $students = $pdo->query(
                "SELECT s.id, s.full_name, s.student_code, s.email, s.phone, s.emergency_contact,
                        s.account_status, s.belt_level, s.date_of_birth, s.qr_token, s.id_photo_path, s.created_at,
                        mp.predicted_level, mp.performance_score, mp.risk_level
                 FROM students s
                 LEFT JOIN (
                     SELECT p.student_id, p.predicted_level, p.performance_score, p.risk_level
                     FROM model_predictions p
                     JOIN (SELECT student_id, MAX(id) AS latest_id FROM model_predictions GROUP BY student_id) latest
                       ON latest.latest_id = p.id
                 ) mp ON mp.student_id = s.id
                 WHERE s.account_status = 'active'
                 ORDER BY s.created_at DESC, s.id DESC LIMIT 1"
            )->fetchAll();
        }

        $pendingRegistrations = $pdo->query(
            "SELECT u.id AS account_id, s.full_name, s.student_code, s.email, s.phone,
                    s.emergency_contact, u.created_at
             FROM app_users u
             JOIN students s ON s.id = u.student_id
             WHERE u.role = 'student' AND u.status = 'pending'
             ORDER BY u.created_at ASC"
        )->fetchAll();
    } elseif (!empty($_SESSION['user']['student_id'])) {
        $myStudentId = (int) $_SESSION['user']['student_id'];
        $studentStmt = $pdo->prepare(
            "SELECT id, full_name, student_code, email, phone, emergency_contact,
                    belt_level, date_of_birth, qr_token, id_photo_path, created_at
             FROM students WHERE id = ? AND account_status = 'active'"
        );
        $studentStmt->execute([$myStudentId]);
        $students = $studentStmt->fetchAll();
        $selectedStudent = $students[0] ?? null;
    }

    $activityTargetId = $selectedStudent ? (int) $selectedStudent['id'] : 0;
    if ($activityTargetId > 0) {
        $selectedStudentActivity['training_total'] = (int) $pdo->query('SELECT COUNT(*) FROM training_sessions')->fetchColumn();
        $trainedStmt = $pdo->prepare(
            'SELECT COUNT(DISTINCT ts.id)
             FROM training_sessions ts
             JOIN (' . combined_training_attendance_sql() . ') combined
               ON combined.session_date = ts.session_date
              AND combined.status = \'Present\'
             WHERE combined.student_id = ?'
        );
        $trainedStmt->execute([$activityTargetId]);
        $selectedStudentActivity['training_attended'] = (int) $trainedStmt->fetchColumn();

        $attStmt = $pdo->prepare(
            'SELECT combined.activity, combined.attendance_status, combined.attended_on
             FROM (
                 SELECT a.student_id, a.activity, \'Present\' AS attendance_status, a.attended_on, a.created_at
                 FROM attendance a
                 UNION ALL
                 SELECT h.student_id, \'Training\' AS activity, h.status AS attendance_status, h.session_date AS attended_on, h.created_at
                 FROM attendance_history h
                 WHERE h.status IN (\'Present\', \'Absent\')
                   AND NOT EXISTS (
                       SELECT 1 FROM attendance a
                       WHERE a.student_id = h.student_id
                         AND a.activity = \'Training\'
                         AND a.attended_on = h.session_date
                   )
             ) combined
             WHERE combined.student_id = ?
             ORDER BY combined.attended_on DESC, combined.created_at DESC
             LIMIT 8'
        );
        $attStmt->execute([$activityTargetId]);
        $selectedStudentActivity['attendance'] = $attStmt->fetchAll();

        $achStmt = $pdo->prepare(
            'SELECT title, achievement_type, achieved_on FROM achievements WHERE student_id = ? ORDER BY achieved_on DESC, created_at DESC LIMIT 6'
        );
        $achStmt->execute([$activityTargetId]);
        $selectedStudentActivity['achievements'] = $achStmt->fetchAll();

        $gradStmt = $pdo->prepare(
            'SELECT belt_level, result, grading_date FROM belt_gradings WHERE student_id = ? ORDER BY grading_date DESC, created_at DESC LIMIT 6'
        );
        $gradStmt->execute([$activityTargetId]);
        $selectedStudentActivity['gradings'] = $gradStmt->fetchAll();

        try {
            ensure_prediction_feature_columns($pdo);
            $predStmt = $pdo->prepare(
                'SELECT * FROM model_predictions WHERE student_id = ? ORDER BY generated_at DESC, id DESC LIMIT 1'
            );
            $predStmt->execute([$activityTargetId]);
            $predRow = $predStmt->fetch() ?: null;
            $selectedStudentActivity['prediction'] = $predRow;
            if ($predRow) {
                $selectedStudentActivity['prediction_eval'] = rf_build_detailed_evaluation(
                    $predRow,
                    (string) $predRow['predicted_level'],
                    (float) $predRow['vote_share'],
                    rf_extract_row_vote_percentages($predRow),
                    rf_extract_row_specialists($predRow),
                    null
                );
            }
        } catch (Throwable $ignored) {
            $selectedStudentActivity['prediction'] = null;
        }
    }
} catch (InvalidArgumentException | PDOException $exception) {
    $error = $exception instanceof PDOException && (int) ($exception->errorInfo[1] ?? 0) === 1062
        ? 'That student code, email, or login username is already in use.'
        : $exception->getMessage();
} catch (Throwable $exception) {
    $error = 'Database connection is not ready. Import database.sql and check config.php.';
    $students = [];
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Students | Taekwondo Student Management</title>
  <link rel="stylesheet" href="styles.css">
</head>
<body class="page-students" data-page="students">
  <div class="app">
    <?php render_sidebar('students'); ?>
    <main class="main">
      <header class="topbar">
        <div class="topbar-title"><div class="eyebrow">ACADEMY PORTAL</div><h1>Students</h1></div>
        <div class="user"><?= e(ucfirst((string) $_SESSION['user']['role'])) ?></div>
      </header>
      <section class="content">
        <div class="container">
          <div class="page-intro">
            <div>
              <h2><?= $isStaff ? 'Student management' : 'My student profile' ?></h2>
              <p class="muted"><?= $isStaff ? 'Add, approve, search, and edit Taekwondo student profiles.' : 'Review your student profile, ID QR code, and academy milestones.' ?></p>
            </div>
            <?php if ($isStaff): ?>
              <div class="student-toolbar">
                <a class="btn btn-secondary btn-small" href="students.php?view=all">All active (<?= $totalActiveStudents ?>)</a>
                <?php if ($totalInactiveStudents > 0): ?>
                  <a class="btn btn-secondary btn-small" href="students.php?view=all&amp;status=inactive">Inactive (<?= $totalInactiveStudents ?>)</a>
                <?php endif; ?>
                <button
                  class="btn btn-primary btn-small"
                  id="toggle-add-student"
                  type="button"
                  aria-controls="add-student-panel"
                  aria-expanded="<?= $showAddStudentForm ? 'true' : 'false' ?>"
                ><?= $showAddStudentForm ? 'Close form' : '+ Add student' ?></button>
              </div>
            <?php endif; ?>
          </div>

          <?php if ($message): ?><div class="notice notice-green section-gap"><?= e($message) ?></div><?php endif; ?>
          <?php if ($error): ?><div class="notice notice-yellow section-gap" role="alert"><?= e($error) ?></div><?php endif; ?>
          <?php if (is_array($photoNotice)): ?><div class="notice <?= ($photoNotice['type'] ?? '') === 'success' ? 'notice-green' : 'notice-yellow' ?> section-gap" role="status"><?= e((string) ($photoNotice['message'] ?? '')) ?></div><?php endif; ?>

          <?php if ($isStaff && $pendingRegistrations): ?>
            <div class="card section-gap">
              <div class="section-head">
                <div><div class="card-title">Pending student registrations</div><p class="muted">Review these details before activating student access.</p></div>
                <span class="notice notice-yellow"><?= count($pendingRegistrations) ?> awaiting review</span>
              </div>
              <div class="student-list">
                <?php foreach ($pendingRegistrations as $registration): ?>
                  <div class="student-row">
                    <strong><?= e($registration['full_name']) ?></strong>
                    <span><?= e($registration['student_code']) ?> · <?= e($registration['email']) ?></span>
                    <small>Phone: <?= e((string) $registration['phone']) ?><?= $registration['emergency_contact'] ? ' · Emergency: ' . e($registration['emergency_contact']) : '' ?></small>
                    <div class="student-action-row">
                      <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="action" value="approve_registration">
                        <input type="hidden" name="account_id" value="<?= (int) $registration['account_id'] ?>">
                        <button class="btn btn-primary btn-small" type="submit">Approve student</button>
                      </form>
                      <form method="post" onsubmit="return confirm('Reject and delete this pending registration?');">
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="action" value="reject_registration">
                        <input type="hidden" name="account_id" value="<?= (int) $registration['account_id'] ?>">
                        <button class="btn btn-danger btn-small" type="submit">Reject</button>
                      </form>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>

          <?php if ($isStaff && $selectedStudent): ?>
            <div class="card section-gap">
              <div class="section-head">
                <div>
                  <div class="card-title">Student profile: <?= e((string) $selectedStudent['full_name']) ?></div>
                  <p class="muted">Code: <?= e((string) $selectedStudent['student_code']) ?> · <span class="status-pill <?= $selectedStudent['account_status'] === 'active' ? 'status-active' : 'status-inactive' ?>"><?= e((string) $selectedStudent['account_status']) ?></span></p>
                </div>
                <a class="btn btn-secondary btn-small" href="students.php?view=all">Back to directory</a>
              </div>

              <div class="student-row student-profile-card">
                <?php if (!empty($selectedStudent['id_photo_path'])): ?>
                  <img class="student-id-photo" src="id_photo.php?student_id=<?= (int) $selectedStudent['id'] ?>" alt="ID photo of <?= e((string) $selectedStudent['full_name']) ?>">
                <?php else: ?>
                  <div class="student-id-photo-placeholder" role="img" aria-label="No ID photo uploaded">No photo</div>
                <?php endif; ?>
                <div class="student-profile-details">
                  <strong><?= e((string) $selectedStudent['full_name']) ?></strong>
                  <span><?= e((string) $selectedStudent['student_code']) ?><?= $selectedStudent['belt_level'] ? ' · ' . e((string) $selectedStudent['belt_level']) : '' ?></span>
                  <?php if (!empty($selectedStudent['date_of_birth'])): ?><small>Date of birth: <?= e((string) $selectedStudent['date_of_birth']) ?></small><?php endif; ?>
                  <?php if (!empty($selectedStudent['email'])): ?><small>Email: <?= e((string) $selectedStudent['email']) ?></small><?php endif; ?>
                  <?php if (!empty($selectedStudent['phone']) || !empty($selectedStudent['emergency_contact'])): ?>
                    <small>Phone: <?= e((string) ($selectedStudent['phone'] ?? '—')) ?><?= !empty($selectedStudent['emergency_contact']) ? ' · Emergency: ' . e((string) $selectedStudent['emergency_contact']) : '' ?></small>
                  <?php endif; ?>
                  <?php if ($selectedStudentActivity['prediction'] && !empty($selectedStudentActivity['prediction_eval'])): ?>
                    <?php $stuEv = $selectedStudentActivity['prediction_eval']; ?>
                    <small>
                      Latest evaluation: <strong><?= e((string) $stuEv['predicted_level']) ?></strong>
                      (<strong><?= number_format((float) $stuEv['performance_score'], 1) ?>/100</strong> · <?= e((string) $stuEv['performance_band']) ?> · <?= e((string) $stuEv['risk_level']) ?>)
                    </small>
                  <?php endif; ?>
                </div>
                <form class="id-photo-upload" action="upload_id_photo.php" method="post" enctype="multipart/form-data">
                  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                  <input type="hidden" name="target" value="student">
                  <input type="hidden" name="student_id" value="<?= (int) $selectedStudent['id'] ?>">
                  <input type="hidden" name="return_to" value="students.php?id=<?= (int) $selectedStudent['id'] ?>">
                  <label for="detail-photo-<?= (int) $selectedStudent['id'] ?>">Upload or replace face photo</label>
                  <input id="detail-photo-<?= (int) $selectedStudent['id'] ?>" type="file" name="photo" accept="image/jpeg,image/png,image/webp" required>
                  <small>JPEG, PNG, or WebP; max 5 MB.</small>
                  <button class="btn btn-primary btn-small" type="submit">Save ID photo</button>
                </form>
                <div class="student-qr-card">
                  <span class="student-qr-label">Student ID QR</span>
                  <div class="student-qr" data-qr-token="<?= e((string) $selectedStudent['qr_token']) ?>" role="img" aria-label="<?= e('QR code for student ID ' . $selectedStudent['student_code']) ?>"></div>
                  <small>Scans as student ID: <?= e((string) $selectedStudent['student_code']) ?></small>
                </div>
              </div>

              <?php if (!empty($selectedStudentActivity['prediction']) && !empty($selectedStudentActivity['prediction_eval'])): ?>
                <?php
                  $ev = $selectedStudentActivity['prediction_eval'];
                  $evVp = $ev['vote_percentages'];
                  $evLvlClass = strtolower((string) $ev['predicted_level']);
                  $evRiskClass = $ev['risk_level'] === 'High Risk' ? 'risk-high' : ($ev['risk_level'] === 'Moderate Risk' ? 'risk-moderate' : 'risk-low');
                  $evGradClass = $ev['grading_readiness'] === 'Ready for Grading' ? 'risk-low' : ($ev['grading_readiness'] === 'Conditional' ? 'risk-moderate' : 'risk-high');
                ?>
                <div class="card section-gap">
                  <div class="section-head">
                    <div>
                      <div class="eyebrow">RANDOM FOREST PERFORMANCE ANALYTICS</div>
                      <div class="card-title">Detailed Performance Evaluation</div>
                      <p class="muted">Evaluated <?= e((string) $selectedStudentActivity['prediction']['generated_at']) ?> · <?= e((string) $ev['certainty_label']) ?> (<?= number_format((float) $ev['vote_share'], 1) ?>%)</p>
                    </div>
                    <div class="inline-actions" style="margin-top:0">
                      <span class="rf-score-badge"><strong><?= number_format((float) $ev['performance_score'], 1) ?></strong><span>/ 100</span></span>
                      <span class="prediction-level prediction-level-<?= e($evLvlClass) ?>"><?= e((string) $ev['predicted_level']) ?> · <?= e((string) $ev['performance_band']) ?></span>
                      <a class="btn btn-secondary btn-small" href="module.php?type=reports&amp;report_type=performance_predictions&amp;student_id=<?= (int) $selectedStudent['id'] ?>">Full Report / PDF</a>
                    </div>
                  </div>
                  <div class="rf-readiness-strip">
                    <span class="rf-meta-pill <?= e($evRiskClass) ?>"><?= e((string) $ev['risk_level']) ?></span>
                    <span class="rf-meta-pill <?= e($evGradClass) ?>">Grading: <?= e((string) $ev['grading_readiness']) ?></span>
                    <span class="rf-meta-pill rf-pill-neutral">Competition: <?= e((string) $ev['competition_readiness']) ?></span>
                    <span class="rf-meta-pill rf-pill-neutral">H <?= number_format((float) $evVp['High'], 0) ?>% / M <?= number_format((float) $evVp['Medium'], 0) ?>% / L <?= number_format((float) $evVp['Low'], 0) ?>%</span>
                  </div>
                  <div class="rf-domain-grid section-gap">
                    <?php foreach ($ev['domains'] as $dInfo): ?>
                      <div class="rf-domain-card">
                        <div class="rf-domain-head">
                          <span><?= e((string) $dInfo['label']) ?></span>
                          <strong><?= number_format((float) $dInfo['score'], 0) ?>/100</strong>
                        </div>
                        <div class="importance-bar" style="height:6px;margin:5px 0">
                          <span class="rf-bar-<?= $dInfo['status'] === 'Strong' ? 'high' : ($dInfo['status'] === 'Moderate' ? 'medium' : 'low') ?>" style="width:<?= min(100, max(0, (float) $dInfo['score'])) ?>%"></span>
                        </div>
                        <div class="rf-domain-metric"><?= e((string) $dInfo['primary_metric']) ?> · DT: <strong><?= e((string) $dInfo['dt_level']) ?></strong></div>
                        <small class="muted"><?= e((string) $dInfo['secondary_detail']) ?></small>
                      </div>
                    <?php endforeach; ?>
                  </div>
                  <div class="rf-explain-box section-gap">
                    <strong>Decision Summary:</strong>
                    <p><?= e((string) $ev['decision_explanation']) ?></p>
                  </div>
                  <div class="rf-sw-grid">
                    <div class="rf-sw-col rf-sw-strengths">
                      <strong>Key Strengths</strong>
                      <ul><?php foreach ($ev['strengths'] as $st): ?><li><?= e($st) ?></li><?php endforeach; ?></ul>
                    </div>
                    <div class="rf-sw-col rf-sw-gaps">
                      <strong>Areas to Improve</strong>
                      <ul><?php foreach ($ev['weaknesses'] as $wk): ?><li><?= e($wk) ?></li><?php endforeach; ?></ul>
                    </div>
                  </div>
                  <div class="rf-targets-box section-gap">
                    <strong>Measurable Targets — <?= e((string) $ev['next_level_goal']) ?></strong>
                    <ol><?php foreach ($ev['improvement_targets'] as $tgt): ?><li><?= e($tgt) ?></li><?php endforeach; ?></ol>
                  </div>
                </div>
              <?php endif; ?>

              <div class="profile-subgrid">
                <div class="card">
                  <div class="card-title">Edit student details</div>
                  <form method="post" action="students.php?id=<?= (int) $selectedStudent['id'] ?>">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="update_student">
                    <input type="hidden" name="student_id" value="<?= (int) $selectedStudent['id'] ?>">
                    <div class="field"><label for="edit_full_name">Full name</label><input id="edit_full_name" name="full_name" value="<?= e((string) $selectedStudent['full_name']) ?>" maxlength="150" required></div>
                    <div class="field"><label for="edit_student_code">Student code</label><input id="edit_student_code" name="student_code" value="<?= e((string) $selectedStudent['student_code']) ?>" maxlength="50" required></div>
                    <div class="field"><label for="edit_email">Email</label><input id="edit_email" name="email" type="email" value="<?= e((string) ($selectedStudent['email'] ?? '')) ?>" maxlength="150"></div>
                    <div class="field"><label for="edit_phone">Phone</label><input id="edit_phone" name="phone" value="<?= e((string) ($selectedStudent['phone'] ?? '')) ?>" maxlength="40"></div>
                    <div class="field"><label for="edit_emergency">Emergency contact</label><input id="edit_emergency" name="emergency_contact" value="<?= e((string) ($selectedStudent['emergency_contact'] ?? '')) ?>" maxlength="80"></div>
                    <div class="field">
                      <label for="edit_belt">Belt level</label>
                      <select id="edit_belt" name="belt_level">
                        <option value="">Not set</option>
                        <?php foreach (BELT_LEVELS as $beltOpt): ?>
                          <option value="<?= e($beltOpt) ?>"<?= $selectedStudent['belt_level'] === $beltOpt ? ' selected' : '' ?>><?= e($beltOpt) ?></option>
                        <?php endforeach; ?>
                        <?php if (!empty($selectedStudent['belt_level']) && !in_array($selectedStudent['belt_level'], BELT_LEVELS, true)): ?>
                          <option value="<?= e((string) $selectedStudent['belt_level']) ?>" selected><?= e((string) $selectedStudent['belt_level']) ?></option>
                        <?php endif; ?>
                      </select>
                    </div>
                    <div class="field"><label for="edit_dob">Date of birth</label><input id="edit_dob" name="date_of_birth" type="date" value="<?= e((string) ($selectedStudent['date_of_birth'] ?? '')) ?>"></div>
                    <div class="field">
                      <label for="edit_status">Account status</label>
                      <select id="edit_status" name="account_status">
                        <option value="active"<?= $selectedStudent['account_status'] === 'active' ? ' selected' : '' ?>>Active</option>
                        <option value="inactive"<?= $selectedStudent['account_status'] === 'inactive' ? ' selected' : '' ?>>Inactive</option>
                      </select>
                    </div>
                    <button class="btn btn-primary" type="submit">Save changes</button>
                  </form>
                </div>

                <div class="card">
                  <div class="card-title">Login credentials &amp; activity</div>
                  <p class="muted">
                    <?= $selectedStudentAccount
                        ? 'Linked login username: ' . e((string) $selectedStudentAccount['username']) . ' (' . e((string) $selectedStudentAccount['status']) . ')'
                        : 'This student does not have a login account yet (e.g., imported profile).' ?>
                  </p>
                  <form method="post" action="students.php?id=<?= (int) $selectedStudent['id'] ?>">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="save_student_login">
                    <input type="hidden" name="student_id" value="<?= (int) $selectedStudent['id'] ?>">
                    <div class="field"><label for="login_username">Login username (no spaces)</label><input id="login_username" name="username" value="<?= e((string) ($selectedStudentAccount['username'] ?? ($selectedStudent['email'] ?: $selectedStudent['student_code']))) ?>" maxlength="150" pattern="\S+" required></div>
                    <div class="field"><label for="login_password"><?= $selectedStudentAccount ? 'New password (8–72 chars)' : 'Temporary password (8–72 chars)' ?></label><input id="login_password" name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required></div>
                    <button class="btn btn-secondary" type="submit"><?= $selectedStudentAccount ? 'Reset student password' : 'Create student login' ?></button>
                  </form>

                  <hr style="margin:18px 0;border:0;border-top:1px solid var(--border)">
                  <div class="card-title" style="font-size:14px">Activity summary</div>
                  <p class="muted">Training sessions attended: <strong><?= $selectedStudentActivity['training_attended'] ?></strong> / <?= $selectedStudentActivity['training_total'] ?></p>
                  <?php if ($selectedStudentActivity['gradings']): ?>
                    <small class="muted">Latest gradings:</small>
                    <ul style="margin:6px 0 12px 18px;padding:0">
                      <?php foreach ($selectedStudentActivity['gradings'] as $g): ?>
                        <li><?= e((string) $g['belt_level']) ?> — <?= e((string) ($g['result'] ?? 'Pending')) ?> <?= !empty($g['grading_date']) ? '(' . e((string) $g['grading_date']) . ')' : '' ?></li>
                      <?php endforeach; ?>
                    </ul>
                  <?php endif; ?>
                  <?php if ($selectedStudentActivity['achievements']): ?>
                    <small class="muted">Recent achievements:</small>
                    <ul style="margin:6px 0 12px 18px;padding:0">
                      <?php foreach ($selectedStudentActivity['achievements'] as $a): ?>
                        <li><?= e((string) $a['title']) ?> (<?= e((string) $a['achievement_type']) ?>)</li>
                      <?php endforeach; ?>
                    </ul>
                  <?php endif; ?>

                  <form method="post" onsubmit="return confirm('Permanently delete this student and all their attendance, achievement, grading, and prediction records?');">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="delete_student">
                    <input type="hidden" name="student_id" value="<?= (int) $selectedStudent['id'] ?>">
                    <button class="btn btn-danger btn-small" type="submit">Delete student permanently</button>
                  </form>
                </div>
              </div>
            </div>
          <?php endif; ?>

          <div class="grid grid-2 section-gap student-management-grid">
            <?php if ($isStaff): ?>
              <div class="card student-add-card" id="add-student-panel" <?= $showAddStudentForm ? '' : 'hidden' ?>>
                <div class="card-title">Add a student</div>
                <p class="muted">Create a profile and sign-in for a new student.</p>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                  <input type="hidden" name="action" value="create_student">
                  <div class="form-grid-2">
                    <div class="field"><label for="full_name">Full name</label><input id="full_name" name="full_name" required></div>
                    <div class="field"><label for="student_code">Student code</label><input id="student_code" name="student_code" required></div>
                    <div class="field"><label for="username">Student login username (no spaces)</label><input id="username" name="username" maxlength="150" pattern="\S+" title="Username cannot contain spaces." autocomplete="off" required></div>
                    <div class="field"><label for="password">Temporary password (8–72 characters)</label><input id="password" name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required></div>
                    <div class="field"><label for="email">Email</label><input id="email" name="email" type="email"></div>
                    <div class="field"><label for="phone">Phone</label><input id="phone" name="phone"></div>
                    <div class="field"><label for="emergency_contact">Emergency contact</label><input id="emergency_contact" name="emergency_contact"></div>
                    <div class="field">
                      <label for="belt_level">Belt level</label>
                      <select id="belt_level" name="belt_level">
                        <option value="">Select belt level (optional)</option>
                        <?php foreach (BELT_LEVELS as $beltOpt): ?>
                          <option value="<?= e($beltOpt) ?>"><?= e($beltOpt) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                    <div class="field"><label for="date_of_birth">Date of birth</label><input id="date_of_birth" name="date_of_birth" type="date"></div>
                  </div>
                  <button class="btn btn-primary" type="submit">Save student</button>
                </form>
              </div>
            <?php endif; ?>

            <div class="card student-directory<?= $isStaff ? '' : ' section-gap' ?>">
              <div class="section-head">
                <div>
                  <div class="card-title"><?= $isStaff && $studentSearch !== '' ? 'Student search results' : ($showAllStudents ? ($statusFilter === 'inactive' ? 'Inactive student profiles' : 'All active student profiles') : ($isStaff ? 'Latest student profile' : 'My student profile')) ?></div>
                  <p class="muted"><?= $isStaff && $studentSearch !== '' ? 'Matching student records from the database.' : ($showAllStudents ? 'Click any student to edit details, upload a photo, or view their QR ID card.' : ($isStaff ? 'One profile is shown by default; search or click All active to view all students.' : 'Your linked profile, QR code, and activity summary.')) ?></p>
                </div>
                <?php if ($isStaff): ?><span class="student-count"><?= $totalActiveStudents ?> active</span><?php endif; ?>
              </div>

              <?php if ($isStaff): ?>
                <form class="student-search" method="get" action="students.php" role="search" data-live-form>
                  <label class="sr-only" for="student-search">Search by student name, ID, email, or phone</label>
                  <input
                    id="student-search"
                    name="q"
                    type="search"
                    value="<?= e($studentSearch) ?>"
                    placeholder="Search by name, student ID, email, or phone"
                    maxlength="100"
                  >
                  <?php if ($showAllStudents): ?><input type="hidden" name="view" value="all"><?php endif; ?>
                  <button class="btn btn-primary" type="submit">Search</button>
                  <?php if ($studentSearch !== ''): ?><a class="btn btn-secondary" href="<?= $showAllStudents ? 'students.php?view=all' : 'students.php' ?>">Clear</a><?php endif; ?>
                </form>
                <p class="student-search-summary" aria-live="polite">
                  <?php if ($studentSearch !== ''): ?>
                    <?= $studentResultCount ?> match<?= $studentResultCount === 1 ? '' : 'es' ?> for “<?= e($studentSearch) ?>”.
                    <?php if ($studentResultCount > count($students)): ?> Showing the first <?= count($students) ?> results; refine your search for more.<?php endif; ?>
                  <?php elseif ($showAllStudents): ?>
                    Showing <?= $studentResultCount ?> <?= e($statusFilter) ?> student<?= $studentResultCount === 1 ? '' : 's' ?>.
                  <?php else: ?>
                    Showing the latest student from <?= $totalActiveStudents ?> active students.
                  <?php endif; ?>
                </p>
              <?php endif; ?>

              <?php if (!$students): ?>
                <div class="empty-state large">
                  <div class="empty-icon">&#9827;</div>
                  <strong><?= $studentSearch !== '' ? 'No matching students found' : 'No student profiles found' ?></strong>
                  <span><?= $studentSearch !== '' ? 'Try another name, student ID, email, or phone.' : 'Student records added by an administrator will appear here.' ?></span>
                </div>
              <?php else: ?>
                <?php if ($showAllStudents && $studentSearch === ''): ?>
                  <div class="student-table-wrap">
                    <table class="student-table">
                      <thead>
                        <tr>
                          <th>Name</th>
                          <th>Student ID</th>
                          <th>Email</th>
                          <th>Phone</th>
                          <th>Belt level</th>
                          <th>Performance</th>
                          <th>Status</th>
                          <th>Action</th>
                        </tr>
                      </thead>
                      <tbody>
                        <?php foreach ($students as $student): ?>
                          <tr>
                            <td><strong><?= e($student['full_name']) ?></strong></td>
                            <td><?= e($student['student_code']) ?></td>
                            <td><?= e((string) ($student['email'] ?? '')) ?></td>
                            <td><?= e((string) ($student['phone'] ?? '')) ?></td>
                            <td><?= e((string) ($student['belt_level'] ?? '')) ?></td>
                            <td>
                              <?php if (!empty($student['predicted_level'])): ?>
                                <span class="prediction-level prediction-level-<?= e(strtolower((string) $student['predicted_level'])) ?>">
                                  <?= e((string) $student['predicted_level']) ?><?= $student['performance_score'] !== null ? ' · ' . number_format((float) $student['performance_score'], 0) : '' ?>
                                </span>
                              <?php else: ?>
                                <span class="muted">—</span>
                              <?php endif; ?>
                            </td>
                            <td><span class="status-pill <?= $student['account_status'] === 'active' ? 'status-active' : 'status-inactive' ?>"><?= e((string) $student['account_status']) ?></span></td>
                            <td><a class="btn btn-secondary btn-small" href="students.php?id=<?= (int) $student['id'] ?>">View / Edit</a></td>
                          </tr>
                        <?php endforeach; ?>
                      </tbody>
                    </table>
                  </div>
                <?php else: ?>
                  <div class="student-list">
                    <?php foreach ($students as $student): ?>
                      <div class="student-row student-profile-card">
                        <?php if (!empty($student['id_photo_path'])): ?>
                          <img class="student-id-photo" src="id_photo.php?student_id=<?= (int) $student['id'] ?>" alt="ID photo of <?= e((string) $student['full_name']) ?>">
                        <?php else: ?>
                          <div class="student-id-photo-placeholder" role="img" aria-label="No ID photo uploaded">No photo</div>
                        <?php endif; ?>
                        <div class="student-profile-details">
                          <strong><?= e($student['full_name']) ?></strong>
                          <span><?= e($student['student_code']) ?><?= $student['belt_level'] ? ' · ' . e($student['belt_level']) : '' ?></span>
                          <?php if (!empty($student['predicted_level'])): ?>
                            <div style="margin:4px 0">
                              <span class="prediction-level prediction-level-<?= e(strtolower((string) $student['predicted_level'])) ?>">
                                <?= e((string) $student['predicted_level']) ?><?= $student['performance_score'] !== null ? ' · ' . number_format((float) $student['performance_score'], 0) . '/100' : '' ?>
                              </span>
                            </div>
                          <?php endif; ?>
                          <?php if (!empty($student['date_of_birth'])): ?><small>Date of birth: <?= e((string) $student['date_of_birth']) ?></small><?php endif; ?>
                          <?php if (!empty($student['email'])): ?><small><?= e((string) $student['email']) ?></small><?php endif; ?>
                          <?php if (!empty($student['phone']) || !empty($student['emergency_contact'])): ?><small>Phone: <?= e((string) ($student['phone'] ?? '')) ?><?= !empty($student['emergency_contact']) ? ' · Emergency: ' . e($student['emergency_contact']) : '' ?></small><?php endif; ?>
                          <?php if ($isStaff): ?>
                            <div class="student-action-row">
                              <a class="btn btn-secondary btn-small" href="students.php?id=<?= (int) $student['id'] ?>">Edit &amp; details</a>
                            </div>
                          <?php endif; ?>
                        </div>
                        <?php if ($isStaff || (int) $student['id'] === (int) ($_SESSION['user']['student_id'] ?? 0)): ?>
                          <form class="id-photo-upload" action="upload_id_photo.php" method="post" enctype="multipart/form-data">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="target" value="student">
                            <input type="hidden" name="student_id" value="<?= (int) $student['id'] ?>">
                            <input type="hidden" name="return_to" value="students.php">
                            <label for="student-photo-<?= (int) $student['id'] ?>">Upload or replace face photo</label>
                            <input id="student-photo-<?= (int) $student['id'] ?>" type="file" name="photo" accept="image/jpeg,image/png,image/webp" required>
                            <small>JPEG, PNG, or WebP; maximum 5 MB.</small>
                            <button class="btn btn-primary" type="submit">Save ID photo</button>
                          </form>
                        <?php endif; ?>
                        <?php if (!empty($student['qr_token'])): ?>
                          <div class="student-qr-card">
                            <span class="student-qr-label">Student ID QR</span>
                            <div
                              class="student-qr"
                              data-qr-token="<?= e($student['qr_token']) ?>"
                              role="img"
                              aria-label="<?= e('QR code for student ID ' . $student['student_code']) ?>"
                            ></div>
                            <small>Scans as student ID: <?= e($student['student_code']) ?></small>
                          </div>
                        <?php endif; ?>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          </div>

          <?php if (!$isStaff && $selectedStudent): ?>
            <?php if (!empty($selectedStudentActivity['prediction']) && !empty($selectedStudentActivity['prediction_eval'])): ?>
              <?php
                $ev = $selectedStudentActivity['prediction_eval'];
                $evLvlClass = strtolower((string) $ev['predicted_level']);
                $evGradClass = $ev['grading_readiness'] === 'Ready for Grading' ? 'risk-low' : ($ev['grading_readiness'] === 'Conditional' ? 'risk-moderate' : 'risk-high');
              ?>
              <div class="card section-gap">
                <div class="section-head">
                  <div>
                    <div class="eyebrow">MY PERFORMANCE INSIGHTS</div>
                    <div class="card-title">Taekwondo Progress &amp; Coaching Roadmap</div>
                    <p class="muted">Updated <?= e((string) $selectedStudentActivity['prediction']['generated_at']) ?></p>
                  </div>
                  <div class="prediction-outcome">
                    <span class="rf-score-badge"><strong><?= number_format((float) $ev['performance_score'], 1) ?></strong><span>/ 100</span></span>
                    <span class="prediction-level prediction-level-<?= e($evLvlClass) ?>"><?= e((string) $ev['predicted_level']) ?> · <?= e((string) $ev['performance_band']) ?></span>
                  </div>
                </div>
                <div class="rf-readiness-strip">
                  <span class="rf-meta-pill <?= e($evGradClass) ?>">Grading: <?= e((string) $ev['grading_readiness']) ?></span>
                  <span class="rf-meta-pill rf-pill-neutral">Competition: <?= e((string) $ev['competition_readiness']) ?></span>
                  <span class="rf-meta-pill rf-pill-neutral">Momentum: <?= e((string) $ev['momentum']) ?></span>
                </div>
                <div class="rf-domain-grid section-gap">
                  <?php foreach ($ev['domains'] as $dInfo): ?>
                    <div class="rf-domain-card">
                      <div class="rf-domain-head">
                        <span><?= e((string) $dInfo['label']) ?></span>
                        <strong><?= number_format((float) $dInfo['score'], 0) ?>/100</strong>
                      </div>
                      <div class="importance-bar" style="height:6px;margin:5px 0">
                        <span class="rf-bar-<?= $dInfo['status'] === 'Strong' ? 'high' : ($dInfo['status'] === 'Moderate' ? 'medium' : 'low') ?>" style="width:<?= min(100, max(0, (float) $dInfo['score'])) ?>%"></span>
                      </div>
                      <div class="rf-domain-metric"><?= e((string) $dInfo['primary_metric']) ?></div>
                      <small class="muted"><?= e((string) $dInfo['secondary_detail']) ?></small>
                    </div>
                  <?php endforeach; ?>
                </div>
                <div class="rf-sw-grid section-gap">
                  <div class="rf-sw-col rf-sw-strengths">
                    <strong>Your Strengths</strong>
                    <ul><?php foreach ($ev['strengths'] as $st): ?><li><?= e($st) ?></li><?php endforeach; ?></ul>
                  </div>
                  <div class="rf-targets-box">
                    <strong>Your Next Milestones (<?= e((string) $ev['next_level_goal']) ?>)</strong>
                    <ol><?php foreach ($ev['improvement_targets'] as $tgt): ?><li><?= e($tgt) ?></li><?php endforeach; ?></ol>
                  </div>
                </div>
              </div>
            <?php endif; ?>

            <div class="profile-subgrid">
              <div class="card">
                <div class="card-title">My recent attendance</div>
                <p class="muted">Training sessions attended: <strong><?= $selectedStudentActivity['training_attended'] ?></strong> / <?= $selectedStudentActivity['training_total'] ?></p>
                <?php if (!$selectedStudentActivity['attendance']): ?>
                  <p class="muted">No attendance records yet.</p>
                <?php else: ?>
                  <div class="student-list">
                    <?php foreach ($selectedStudentActivity['attendance'] as $att): ?>
                      <div class="student-row"><strong><?= e((string) $att['activity']) ?> — <?= e((string) $att['attendance_status']) ?></strong><small><?= e((string) $att['attended_on']) ?></small></div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>
              <div class="card">
                <div class="card-title">My gradings &amp; achievements</div>
                <?php if (!$selectedStudentActivity['gradings'] && !$selectedStudentActivity['achievements']): ?>
                  <p class="muted">No grading or achievement records yet.</p>
                <?php else: ?>
                  <div class="student-list">
                    <?php foreach ($selectedStudentActivity['gradings'] as $g): ?>
                      <div class="student-row"><strong>Belt Grading: <?= e((string) $g['belt_level']) ?> (<?= e((string) ($g['result'] ?? 'Pending')) ?>)</strong><small><?= e((string) ($g['grading_date'] ?? 'Date TBA')) ?></small></div>
                    <?php endforeach; ?>
                    <?php foreach ($selectedStudentActivity['achievements'] as $a): ?>
                      <div class="student-row"><strong>Achievement: <?= e((string) $a['title']) ?> (<?= e((string) $a['achievement_type']) ?>)</strong><small><?= e((string) ($a['achieved_on'] ?? '')) ?></small></div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </section>
    </main>
  </div>
  <script src="app.js"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
  <script>
    document.addEventListener('DOMContentLoaded', () => {
      document.body.classList.add('page-students');
      const addStudentToggle = document.getElementById('toggle-add-student');
      const addStudentPanel = document.getElementById('add-student-panel');
      if (addStudentToggle && addStudentPanel) {
        addStudentToggle.addEventListener('click', () => {
          addStudentPanel.hidden = !addStudentPanel.hidden;
          const isOpen = !addStudentPanel.hidden;
          addStudentToggle.setAttribute('aria-expanded', String(isOpen));
          addStudentToggle.textContent = isOpen ? 'Close form' : '+ Add student';
          if (isOpen) {
            const firstInput = addStudentPanel.querySelector('input:not([type="hidden"])');
            if (firstInput) firstInput.focus();
          }
        });
      }

      document.querySelectorAll('[data-qr-token]').forEach(element => {
        const qrToken = element.dataset.qrToken;
        if (!window.QRCode) {
          element.textContent = 'QR code could not be generated. Check your internet connection and reload.';
          element.setAttribute('role', 'status');
          return;
        }
        if (!qrToken) {
          element.textContent = 'Student QR credential is missing.';
          element.setAttribute('role', 'status');
          return;
        }
        try {
          new QRCode(element, { text: qrToken, width: 144, height: 144 });
        } catch (error) {
          console.error('Unable to generate the student ID QR code.', error);
          element.textContent = 'QR code could not be generated.';
          element.setAttribute('role', 'status');
        }
      });
    });
  </script>
</body>
</html>
