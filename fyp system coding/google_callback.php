<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
start_app_session();

$expectedState = (string) ($_SESSION['google_oauth_state'] ?? '');
$mode = (string) ($_SESSION['google_oauth_mode'] ?? 'login');
$codeVerifier = (string) ($_SESSION['google_oauth_verifier'] ?? '');
unset($_SESSION['google_oauth_state'], $_SESSION['google_oauth_mode'], $_SESSION['google_oauth_verifier']);

if (isset($_GET['error'])) {
    $oauthError = trim((string) $_GET['error']);
    if ($oauthError === 'access_denied') {
        header('Location: Login.php?google_error=cancelled');
        exit;
    }
    $_SESSION['google_error_detail'] = 'Google returned error: ' . $oauthError
        . (!empty($_GET['error_description']) ? ' (' . trim((string) $_GET['error_description']) . ')' : '');
    header('Location: Login.php?google_error=failed');
    exit;
}

$receivedState = (string) ($_GET['state'] ?? '');
if (
    $expectedState === ''
    || $receivedState === ''
    || !hash_equals($expectedState, $receivedState)
    || !in_array($mode, ['login', 'register'], true)
) {
    $_SESSION['google_error_detail'] = 'Your sign-in session expired or the URL host did not match your Google Redirect URI. Try opening the app via the exact host configured in Google Cloud Console.';
    header('Location: Login.php?google_error=state_mismatch');
    exit;
}

$code = (string) ($_GET['code'] ?? '');
$googleConfig = google_oauth_config();
$clientId = $googleConfig['client_id'];
$clientSecret = $googleConfig['client_secret'];
$redirectUri = $googleConfig['redirect_uri'];
if ($code === '' || strlen($code) > 2048 || !$googleConfig['configured']) {
    $_SESSION['google_error_detail'] = 'Google OAuth configuration is incomplete or authorization code was missing.';
    header('Location: Login.php?google_error=not_configured');
    exit;
}

function google_find_ca_bundle(): ?string
{
    $candidates = [
        trim((string) ini_get('curl.cainfo')),
        trim((string) ini_get('openssl.cafile')),
        trim((string) (getenv('SSL_CERT_FILE') ?: '')),
        __DIR__ . DIRECTORY_SEPARATOR . 'cacert.pem',
        __DIR__ . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'ca-bundle' . DIRECTORY_SEPARATOR . 'res' . DIRECTORY_SEPARATOR . 'cacert.pem',
        'C:\\xampp\\apache\\bin\\curl-ca-bundle.crt',
        'C:\\xampp\\php\\extras\\ssl\\cacert.pem',
        'C:\\xampp\\perl\\vendor\\lib\\Mozilla\\CA\\cacert.pem',
    ];
    foreach ($candidates as $path) {
        if ($path !== '' && is_file($path) && is_readable($path)) {
            return $path;
        }
    }
    return null;
}

function google_http_request(string $url, string $method, array $headers, ?string $body = null): array
{
    $caBundle = google_find_ca_bundle();
    $statusCode = 0;
    $responseBody = false;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for Google sign-in.');
        }
        $curlOptions = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($caBundle !== null) {
            $curlOptions[CURLOPT_CAINFO] = $caBundle;
        }
        if ($body !== null) {
            $curlOptions[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $curlOptions);
        $responseBody = curl_exec($ch);
        $curlErrNo = curl_errno($ch);
        $curlErr = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($responseBody === false || $curlErrNo !== 0) {
            if (in_array($curlErrNo, [60, 77], true)) {
                throw new RuntimeException('SSL_CA_ERROR: PHP could not verify Google SSL certificate (' . $curlErr . ').');
            }
            throw new RuntimeException('Unable to reach Google servers: ' . ($curlErr ?: 'network error'));
        }
    } else {
        $sslOptions = [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ];
        if ($caBundle !== null) {
            $sslOptions['cafile'] = $caBundle;
        }
        $options = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'timeout' => 15,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
            'ssl' => $sslOptions,
        ];
        if ($body !== null) {
            $options['http']['content'] = $body;
        }

        $context = stream_context_create($options);
        set_error_handler(static function (int $severity, string $message): void {
            throw new RuntimeException('Google HTTPS request failed: ' . $message);
        });
        try {
            $responseBody = file_get_contents($url, false, $context);
        } finally {
            restore_error_handler();
        }

        $statusLine = $http_response_header[0] ?? '';
        if (preg_match('/\s(\d{3})\s/', $statusLine, $matches)) {
            $statusCode = (int) $matches[1];
        }
        if ($responseBody === false) {
            throw new RuntimeException('Google returned no response.');
        }
    }

    $decoded = json_decode((string) $responseBody, true);
    if ($statusCode < 200 || $statusCode >= 300) {
        $errCode = is_array($decoded) ? (string) ($decoded['error'] ?? '') : '';
        $errDesc = is_array($decoded) ? (string) ($decoded['error_description'] ?? '') : '';
        $detail = trim($errCode . ($errDesc !== '' ? ': ' . $errDesc : ''));
        throw new RuntimeException(
            'Google OAuth rejected the request (HTTP ' . $statusCode . ')'
            . ($detail !== '' ? ' — ' . $detail : '.')
        );
    }

    if (!is_array($decoded)) {
        throw new RuntimeException('Google returned an invalid JSON response.');
    }
    return $decoded;
}

try {
    $tokenPayload = [
        'code' => $code,
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri' => $redirectUri,
        'grant_type' => 'authorization_code',
    ];
    if ($codeVerifier !== '') {
        $tokenPayload['code_verifier'] = $codeVerifier;
    }

    $tokens = google_http_request(
        'https://oauth2.googleapis.com/token',
        'POST',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query($tokenPayload)
    );
    $accessToken = $tokens['access_token'] ?? null;
    if (!is_string($accessToken) || $accessToken === '') {
        throw new RuntimeException('Google did not return an access token.');
    }

    $identity = google_http_request(
        'https://openidconnect.googleapis.com/v1/userinfo',
        'GET',
        ['Authorization: Bearer ' . $accessToken, 'Accept: application/json']
    );
    $email = strtolower(trim((string) ($identity['email'] ?? '')));
    if (
        !is_string($identity['sub'] ?? null) || $identity['sub'] === ''
        || ($identity['email_verified'] ?? false) !== true
        || strlen($email) > 150
        || !filter_var($email, FILTER_VALIDATE_EMAIL)
    ) {
        $_SESSION['google_error_detail'] = 'Google did not provide a verified email address for this account.';
        header('Location: Login.php?google_error=failed');
        exit;
    }

    $pdo = db();
    ensure_student_account_links($pdo);
    $accountLookup = $pdo->prepare(
        'SELECT u.id, u.username, u.role, u.student_id, u.status, s.account_status AS student_account_status
         FROM app_users u
         LEFT JOIN students s ON s.id = u.student_id
         WHERE LOWER(u.username) = LOWER(?)
            OR (u.role = \'student\' AND LOWER(s.email) = LOWER(?))
         LIMIT 2'
    );
    $accountLookup->execute([$email, $email]);
    $matches = $accountLookup->fetchAll();

    if ($mode === 'register') {
        $existingStudent = $pdo->prepare(
            'SELECT COUNT(*) FROM students WHERE LOWER(email) = LOWER(?)'
        );
        $existingStudent->execute([$email]);
        if ($matches || (int) $existingStudent->fetchColumn() > 0) {
            header('Location: Login.php?google_error=already_registered');
            exit;
        }

        $fullName = trim((string) ($identity['name'] ?? ''));
        if ($fullName === '') {
            $fullName = ucfirst(strstr($email, '@', true) ?: 'Student');
        }
        if (!preg_match('/\A.{1,150}\z/us', $fullName)) {
            $fullName = mb_substr($fullName, 0, 150, 'UTF-8');
        }

        ensure_student_qr_tokens($pdo);
        $studentCode = 'TKD-' . strtoupper(bin2hex(random_bytes(6)));
        $pdo->beginTransaction();
        try {
            $studentInsert = $pdo->prepare(
                "INSERT INTO students
                    (full_name, student_code, email, phone, emergency_contact, account_status, qr_token)
                 VALUES (?, ?, ?, NULL, NULL, 'pending', ?)"
            );
            $studentInsert->execute([
                $fullName,
                $studentCode,
                $email,
                bin2hex(random_bytes(32)),
            ]);
            $studentId = (int) $pdo->lastInsertId();

            $accountInsert = $pdo->prepare(
                "INSERT INTO app_users (username, password_hash, role, student_id, status)
                 VALUES (?, ?, 'student', ?, 'pending')"
            );
            $accountInsert->execute([
                $email,
                password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                $studentId,
            ]);
            $pdo->commit();
        } catch (Throwable $exception) {
            $pdo->rollBack();
            throw $exception;
        }

        $emailSent = false;
        try {
            require_once __DIR__ . '/registration_email.php';
            send_registration_pending_email($email, $fullName);
            $emailSent = true;
        } catch (Throwable $exception) {
            error_log('Google student registration confirmation email failed: ' . $exception->getMessage());
        }

        $_SESSION['registration_complete'] = [
            'student_code' => $studentCode,
            'email_sent' => $emailSent,
        ];
        header('Location: register.php?submitted=1');
        exit;
    }

    // If no app_users match yet, check if a unique active student profile already has this verified email.
    if (count($matches) === 0) {
        $studentByEmail = $pdo->prepare(
            "SELECT id, account_status FROM students WHERE LOWER(email) = LOWER(?) LIMIT 2"
        );
        $studentByEmail->execute([$email]);
        $studentMatches = $studentByEmail->fetchAll();
        if (count($studentMatches) === 1 && $studentMatches[0]['account_status'] === 'active') {
            $linkedStudentId = (int) $studentMatches[0]['id'];
            $createUser = $pdo->prepare(
                "INSERT INTO app_users (username, password_hash, role, student_id, status)
                 VALUES (?, ?, 'student', ?, 'active')"
            );
            $createUser->execute([
                $email,
                password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
                $linkedStudentId,
            ]);
            $matches = [[
                'id' => (int) $pdo->lastInsertId(),
                'username' => $email,
                'role' => 'student',
                'student_id' => $linkedStudentId,
                'status' => 'active',
                'student_account_status' => 'active',
            ]];
        }
    }

    if (count($matches) !== 1) {
        $_SESSION['google_unlinked_email'] = $email;
        header('Location: Login.php?google_error=not_linked');
        exit;
    }

    $user = $matches[0];
    if (
        $user['status'] === 'inactive'
        || ($user['role'] === 'student' && $user['student_account_status'] === 'inactive')
    ) {
        header('Location: Login.php?google_error=inactive');
        exit;
    }
    if (
        $user['status'] !== 'active'
        || ($user['role'] === 'student' && $user['student_account_status'] !== 'active')
    ) {
        header('Location: Login.php?google_error=pending');
        exit;
    }
    if (!in_array($user['role'], ['admin', 'coach', 'student'], true)) {
        header('Location: Login.php?google_error=failed');
        exit;
    }

    $studentId = $user['student_id'] === null ? null : (int) $user['student_id'];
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
    unset($_SESSION['qr_attendance_claim'], $_SESSION['google_error_detail'], $_SESSION['google_unlinked_email']);
    $pendingClassToken = (string) ($_SESSION['pending_class_checkin_token'] ?? '');
    unset($_SESSION['pending_class_checkin_token']);
    if ($user['role'] === 'student' && $pendingClassToken !== '') {
        header('Location: class-checkin.php?token=' . rawurlencode($pendingClassToken));
        exit;
    }
    header('Location: ' . ($user['role'] === 'student' ? 'student_dashboard.php' : 'admin_dashboard.php'));
    exit;
} catch (Throwable $exception) {
    $rawMessage = $exception->getMessage();
    error_log('Google sign-in failed: ' . $rawMessage);
    if (str_contains($rawMessage, 'redirect_uri_mismatch')) {
        $_SESSION['google_error_detail'] = 'Redirect URI mismatch. Add this exact URL in Google Cloud Console > Authorized redirect URIs: ' . $redirectUri;
    } elseif (str_contains($rawMessage, 'invalid_client')) {
        $_SESSION['google_error_detail'] = 'Invalid Google OAuth Client ID or Client Secret. Check your credentials in Account Settings or google.local.ini.';
    } elseif (str_contains($rawMessage, 'SSL_CA_ERROR') || stripos($rawMessage, 'SSL') !== false || stripos($rawMessage, 'certificate') !== false) {
        $_SESSION['google_error_detail'] = 'PHP SSL certificate bundle is missing or outdated. Set curl.cainfo / openssl.cafile in php.ini to cacert.pem.';
    } else {
        $_SESSION['google_error_detail'] = $rawMessage;
    }
    header('Location: Login.php?google_error=failed');
    exit;
}
