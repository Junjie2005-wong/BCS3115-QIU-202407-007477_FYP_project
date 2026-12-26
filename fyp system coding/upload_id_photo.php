<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
start_app_session();
require_login();

function redirect_after_photo_upload(string $page, string $type, string $message): void
{
    $_SESSION['id_photo_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ' . $page);
    exit;
}

$rawReturnTo = (string) ($_POST['return_to'] ?? '');
if ($rawReturnTo === 'students.php' || preg_match('/\Astudents\.php\?id=[1-9]\d*\z/', $rawReturnTo)) {
    $returnTo = $rawReturnTo;
} else {
    $returnTo = 'index.php';
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Use the photo upload form to continue.');
}

try {
    $postedToken = $_POST['csrf_token'] ?? '';
    if (empty($_SESSION['csrf_token'])
        || !is_string($postedToken)
        || !hash_equals((string) $_SESSION['csrf_token'], $postedToken)) {
        throw new InvalidArgumentException('Your form expired. Reload the page and try again.');
    }

    $role = (string) ($_SESSION['user']['role'] ?? '');
    $isStaff = in_array($role, ['admin', 'coach'], true);
    $target = $_POST['target'] ?? '';
    if (!is_string($target)) {
        throw new InvalidArgumentException('Choose a valid ID photo target.');
    }
    if ($target === 'account') {
        if (!$isStaff) {
            http_response_code(403);
            exit('Only staff can upload staff ID photos.');
        }
        $table = 'app_users';
        $targetId = (int) ($_SESSION['user']['id'] ?? 0);
        if ($targetId < 1) {
            throw new InvalidArgumentException('Your account could not be identified. Sign in again.');
        }
    } elseif ($target === 'student') {
        $targetId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$targetId || (!$isStaff && $targetId !== (int) ($_SESSION['user']['student_id'] ?? 0))) {
            http_response_code(403);
            exit('You do not have permission to change this student photo.');
        }
        $table = 'students';
    } else {
        throw new InvalidArgumentException('Choose a valid ID photo target.');
    }

    $file = $_FILES['photo'] ?? null;
    if (!is_array($file)
        || !isset($file['error'], $file['tmp_name'])
        || !is_numeric($file['error'])
        || !is_string($file['tmp_name'])) {
        throw new InvalidArgumentException('Choose a photo to upload.');
    }
    if ((int) $file['error'] !== UPLOAD_ERR_OK) {
        $uploadError = in_array((int) $file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'The photo exceeds the server upload limit. Choose a smaller image.'
            : 'The photo upload failed. Please choose the image again.';
        throw new InvalidArgumentException($uploadError);
    }
    if (!is_uploaded_file((string) $file['tmp_name'])) {
        throw new InvalidArgumentException('The photo upload could not be verified. Please try again.');
    }

    $size = filesize((string) $file['tmp_name']);
    if ($size === false || $size < 1 || $size > 5 * 1024 * 1024) {
        throw new InvalidArgumentException('Choose an image no larger than 5 MB.');
    }

    $imageInfo = @getimagesize((string) $file['tmp_name']);
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file((string) $file['tmp_name']);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!$imageInfo || !isset($extensions[$mime]) || ($imageInfo['mime'] ?? '') !== $mime) {
        throw new InvalidArgumentException('Use a valid JPEG, PNG, or WebP photo.');
    }
    $width = (int) $imageInfo[0];
    $height = (int) $imageInfo[1];
    if ($width < 1 || $height < 1 || $width > 8000 || $height > 8000 || $width * $height > 20000000) {
        throw new InvalidArgumentException('The image dimensions are too large. Choose a smaller photo.');
    }

    $storageDirectory = id_photo_storage_dir();
    if (!is_dir($storageDirectory) && !@mkdir($storageDirectory, 0700, true) && !is_dir($storageDirectory)) {
        throw new RuntimeException('The private photo storage directory could not be created.');
    }
    $filename = bin2hex(random_bytes(24)) . '.' . $extensions[$mime];
    $newPath = id_photo_file_path($filename);
    if (!move_uploaded_file((string) $file['tmp_name'], $newPath)) {
        throw new RuntimeException('The uploaded photo could not be saved.');
    }

    try {
        $pdo = db();
        ensure_id_photo_columns($pdo);
        $pdo->beginTransaction();
        if (!$isStaff) {
            $ownership = $pdo->prepare(
                "SELECT u.id
                 FROM app_users u
                 JOIN students s ON s.id = u.student_id
                 WHERE u.id = ? AND u.student_id = ? AND u.role = 'student'
                   AND u.status = 'active' AND s.account_status = 'active'
                 FOR UPDATE"
            );
            $ownership->execute([
                (int) ($_SESSION['user']['id'] ?? 0),
                $targetId,
            ]);
            if ($ownership->fetchColumn() === false) {
                throw new InvalidArgumentException('Only an active student can update their own ID photo.');
            }
        }
        $lookup = $pdo->prepare("SELECT id_photo_path FROM `{$table}` WHERE id = ?");
        $lookup->execute([$targetId]);
        $oldPhoto = $lookup->fetchColumn();
        if ($oldPhoto === false) {
            throw new InvalidArgumentException('The selected ID card could not be found.');
        }
        $update = $pdo->prepare("UPDATE `{$table}` SET id_photo_path = ? WHERE id = ?");
        $update->execute([$filename, $targetId]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (is_file($newPath) && !@unlink($newPath)) {
            error_log('Unable to remove a photo after an unsuccessful ID photo update.');
        }
        throw $exception;
    }

    if (is_string($oldPhoto) && $oldPhoto !== '' && $oldPhoto !== $filename) {
        delete_id_photo($oldPhoto);
    }
    redirect_after_photo_upload($returnTo, 'success', 'ID photo updated.');
} catch (InvalidArgumentException $exception) {
    redirect_after_photo_upload($returnTo, 'error', $exception->getMessage());
} catch (Throwable $exception) {
    error_log('ID photo upload failed: ' . $exception->getMessage());
    redirect_after_photo_upload($returnTo, 'error', 'The photo could not be saved. Please try again.');
}
