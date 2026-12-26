<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
start_app_session();
require_login();

function id_photo_not_found(): void
{
    http_response_code(404);
    exit;
}

try {
    $pdo = db();
    ensure_id_photo_columns($pdo);
    $role = (string) ($_SESSION['user']['role'] ?? '');
    $isStaff = in_array($role, ['admin', 'coach'], true);

    if (isset($_GET['student_id'])) {
        $studentId = filter_var($_GET['student_id'], FILTER_VALIDATE_INT);
        if (!$studentId || (!$isStaff && $studentId !== (int) ($_SESSION['user']['student_id'] ?? 0))) {
            http_response_code(403);
            exit;
        }
        $lookup = $pdo->prepare('SELECT id_photo_path FROM students WHERE id = ?');
        $lookup->execute([$studentId]);
    } elseif (($_GET['account'] ?? '') === 'self') {
        if (!$isStaff) {
            http_response_code(403);
            exit;
        }
        $accountId = (int) ($_SESSION['user']['id'] ?? 0);
        if ($accountId < 1) {
            http_response_code(403);
            exit;
        }
        $lookup = $pdo->prepare('SELECT id_photo_path FROM app_users WHERE id = ?');
        $lookup->execute([$accountId]);
    } else {
        http_response_code(400);
        exit;
    }

    $filename = $lookup->fetchColumn();
    if (!is_string($filename) || $filename === '') {
        id_photo_not_found();
    }
    $path = id_photo_file_path($filename);
    if (!is_file($path)) {
        id_photo_not_found();
    }

    $mimeTypes = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
    if (!isset($mimeTypes[$extension])) {
        id_photo_not_found();
    }
    $fileSize = filesize($path);
    if ($fileSize === false || !is_readable($path)) {
        error_log('Unable to read a stored Taekwondo ID photo.');
        http_response_code(500);
        exit;
    }

    header('Content-Type: ' . $mimeTypes[$extension]);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('Content-Length: ' . (string) $fileSize);
    readfile($path);
} catch (InvalidArgumentException $exception) {
    id_photo_not_found();
} catch (Throwable $exception) {
    error_log('ID photo display failed: ' . $exception->getMessage());
    http_response_code(500);
    exit;
}
