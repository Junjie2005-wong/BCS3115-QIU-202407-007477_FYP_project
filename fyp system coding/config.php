<?php
declare(strict_types=1);

// Copy these values to your local PHP/MySQL setup, or set matching environment variables.
const DB_HOST = '127.0.0.1';
const DB_PORT = '3306';
const DB_NAME = 'taekwondo_management';
const DB_USER = 'root';
const DB_PASS = '';

function start_app_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443)
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function parse_local_ini_file(string $filename): array
{
    $file = __DIR__ . DIRECTORY_SEPARATOR . $filename;
    if (!is_file($file) || !is_readable($file)) {
        return [];
    }

    $settings = [];
    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return [];
    }
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || $trimmed[0] === ';' || $trimmed[0] === '#') {
            continue;
        }
        $parts = explode('=', $trimmed, 2);
        if (count($parts) !== 2) {
            continue;
        }
        $key = strtolower(trim($parts[0]));
        $value = trim($parts[1]);
        if (strlen($value) >= 2 && (
            ($value[0] === '"' && $value[strlen($value) - 1] === '"')
            || ($value[0] === "'" && $value[strlen($value) - 1] === "'")
        )) {
            $value = substr($value, 1, -1);
        }
        $settings[$key] = $value;
    }
    return $settings;
}

function local_db_settings(): array
{
    return parse_local_ini_file('db.local.ini');
}

function google_maps_api_key(): string
{
    $key = getenv('TAEKWONDO_GOOGLE_MAPS_API_KEY');
    if (is_string($key) && trim($key) !== '') {
        return trim($key);
    }
    $local = parse_local_ini_file('google.local.ini');
    if (!empty($local['google_maps_api_key'])) {
        return trim((string) $local['google_maps_api_key']);
    }
    return '';
}

function ensure_app_settings_table(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS app_settings (
            setting_key VARCHAR(80) PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB"
    );
    $ensured = true;
}

function app_base_url(): string
{
    if (PHP_SAPI === 'cli') {
        return 'http://localhost:8000';
    }
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443)
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    $scheme = $isHttps ? 'https' : 'http';
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost:8000'));
    if ($host === '') {
        $host = 'localhost:8000';
    }
    $scriptDir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')));
    if (preg_match('/^[a-zA-Z]:\//', $scriptDir) || $scriptDir === '/' || $scriptDir === '.' || $scriptDir === '') {
        $basePath = '';
    } else {
        $basePath = '/' . trim($scriptDir, '/');
    }
    return $scheme . '://' . $host . $basePath;
}

function default_google_redirect_uri(): string
{
    return app_base_url() . '/google_callback.php';
}

function ensure_class_qr_infrastructure(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS app_secrets (
            secret_name VARCHAR(80) PRIMARY KEY,
            secret_value CHAR(64) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS class_qr_sessions (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            session_token CHAR(32) NOT NULL UNIQUE,
            activity VARCHAR(80) NOT NULL DEFAULT 'Training',
            session_date DATE NOT NULL,
            training_type ENUM('Regular', 'Online', 'Special') NOT NULL DEFAULT 'Regular',
            created_by INT UNSIGNED NULL,
            expires_at DATETIME NOT NULL,
            revoked_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_class_qr_active (session_date, revoked_at, expires_at)
        ) ENGINE=InnoDB"
    );
    $ensured = true;
}

function class_qr_signing_secret(PDO $pdo): string
{
    ensure_class_qr_infrastructure($pdo);
    $stmt = $pdo->prepare("SELECT secret_value FROM app_secrets WHERE secret_name = 'class_qr_signing_key'");
    $stmt->execute();
    $secret = $stmt->fetchColumn();
    if (is_string($secret) && preg_match('/\A[a-f0-9]{64}\z/i', $secret)) {
        return $secret;
    }
    $newSecret = bin2hex(random_bytes(32));
    $insert = $pdo->prepare(
        "INSERT IGNORE INTO app_secrets (secret_name, secret_value) VALUES ('class_qr_signing_key', ?)"
    );
    $insert->execute([$newSecret]);
    $stmt->execute();
    $stored = $stmt->fetchColumn();
    return is_string($stored) && $stored !== '' ? $stored : $newSecret;
}

function sign_class_qr_token(PDO $pdo, string $sessionToken): string
{
    $secret = class_qr_signing_secret($pdo);
    $sig = substr(hash_hmac('sha256', $sessionToken, $secret), 0, 24);
    return $sessionToken . '.' . $sig;
}

function verify_signed_class_qr_token(PDO $pdo, string $signedToken): ?string
{
    $trimmed = trim($signedToken);
    if (!preg_match('/\A([a-f0-9]{32})\.([a-f0-9]{24})\z/i', $trimmed, $matches)) {
        return null;
    }
    $sessionToken = strtolower($matches[1]);
    $providedSig = strtolower($matches[2]);
    $secret = class_qr_signing_secret($pdo);
    $expectedSig = substr(hash_hmac('sha256', $sessionToken, $secret), 0, 24);
    if (!hash_equals($expectedSig, $providedSig)) {
        return null;
    }
    return $sessionToken;
}

function extract_class_qr_token_from_input(string $rawInput): string
{
    $value = trim($rawInput);
    if ($value === '') {
        return '';
    }
    if (preg_match('/\A[a-f0-9]{32}\.[a-f0-9]{24}\z/i', $value)) {
        return $value;
    }
    $query = parse_url($value, PHP_URL_QUERY);
    if (is_string($query) && $query !== '') {
        parse_str($query, $params);
        if (!empty($params['token']) && is_string($params['token'])) {
            return trim($params['token']);
        }
    }
    if (preg_match('/([a-f0-9]{32}\.[a-f0-9]{24})/i', $value, $matches)) {
        return $matches[1];
    }
    return $value;
}

function is_valid_google_redirect_uri(string $redirectUri): bool
{
    $redirectParts = parse_url($redirectUri);
    if (!is_array($redirectParts) || empty($redirectParts['host']) || !empty($redirectParts['user']) || !empty($redirectParts['pass'])) {
        return false;
    }
    $scheme = strtolower((string) ($redirectParts['scheme'] ?? ''));
    $host = strtolower((string) ($redirectParts['host'] ?? ''));
    return $scheme === 'https'
        || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true));
}

function google_oauth_config(?PDO $pdo = null): array
{
    $defaultRedirect = default_google_redirect_uri();

    $envClientId = trim((string) (getenv('TAEKWONDO_GOOGLE_CLIENT_ID') ?: ''));
    $envClientSecret = trim((string) (getenv('TAEKWONDO_GOOGLE_CLIENT_SECRET') ?: ''));
    $envRedirectUri = trim((string) (getenv('TAEKWONDO_GOOGLE_REDIRECT_URI') ?: ''));

    $googleIni = parse_local_ini_file('google.local.ini');
    $dbIni = local_db_settings();

    $dbSettings = [];
    try {
        $conn = $pdo instanceof PDO ? $pdo : db();
        ensure_app_settings_table($conn);
        $rows = $conn->query(
            "SELECT setting_key, setting_value FROM app_settings
             WHERE setting_key IN ('google_client_id', 'google_client_secret', 'google_redirect_uri')"
        )->fetchAll();
        foreach ($rows as $row) {
            $dbSettings[(string) $row['setting_key']] = trim((string) $row['setting_value']);
        }
    } catch (Throwable $exception) {
        // Database may not be configured yet on first run; fall back to env/ini.
    }

    $source = 'none';
    $clientId = '';
    $clientSecret = '';
    $redirectUri = '';

    if ($envClientId !== '' && $envClientSecret !== '') {
        $source = 'environment';
        $clientId = $envClientId;
        $clientSecret = $envClientSecret;
        $redirectUri = $envRedirectUri;
    } elseif (
        !empty($googleIni['client_id'] ?? $googleIni['google_client_id'] ?? '')
        && !empty($googleIni['client_secret'] ?? $googleIni['google_client_secret'] ?? '')
    ) {
        $source = 'google.local.ini';
        $clientId = trim((string) ($googleIni['client_id'] ?? $googleIni['google_client_id'] ?? ''));
        $clientSecret = trim((string) ($googleIni['client_secret'] ?? $googleIni['google_client_secret'] ?? ''));
        $redirectUri = trim((string) ($googleIni['redirect_uri'] ?? $googleIni['google_redirect_uri'] ?? ''));
    } elseif (!empty($dbIni['google_client_id'] ?? '') && !empty($dbIni['google_client_secret'] ?? '')) {
        $source = 'db.local.ini';
        $clientId = trim((string) $dbIni['google_client_id']);
        $clientSecret = trim((string) $dbIni['google_client_secret']);
        $redirectUri = trim((string) ($dbIni['google_redirect_uri'] ?? ''));
    } elseif (!empty($dbSettings['google_client_id']) && !empty($dbSettings['google_client_secret'])) {
        $source = 'database';
        $clientId = $dbSettings['google_client_id'];
        $clientSecret = $dbSettings['google_client_secret'];
        $redirectUri = $dbSettings['google_redirect_uri'] ?? '';
    }

    if ($redirectUri === '') {
        $redirectUri = $defaultRedirect;
    }

    $configured = $clientId !== '' && $clientSecret !== '' && is_valid_google_redirect_uri($redirectUri);

    return [
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri' => $redirectUri,
        'default_redirect_uri' => $defaultRedirect,
        'configured' => $configured,
        'source' => $source,
    ];
}

function save_google_oauth_settings(PDO $pdo, string $clientId, string $clientSecret, string $redirectUri = ''): void
{
    ensure_app_settings_table($pdo);
    $clientId = trim($clientId);
    $clientSecret = trim($clientSecret);
    $redirectUri = trim($redirectUri);

    if ($clientId === '' || $clientSecret === '') {
        throw new InvalidArgumentException('Both Google OAuth Client ID and Client Secret are required.');
    }
    if ($redirectUri !== '' && !is_valid_google_redirect_uri($redirectUri)) {
        throw new InvalidArgumentException('Redirect URI must use https:// (or http://localhost / http://127.0.0.1 for local testing).');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $stmt->execute(['google_client_id', $clientId]);
    $stmt->execute(['google_client_secret', $clientSecret]);
    $stmt->execute(['google_redirect_uri', $redirectUri]);
}

function clear_google_oauth_settings(PDO $pdo): void
{
    ensure_app_settings_table($pdo);
    $pdo->exec(
        "DELETE FROM app_settings WHERE setting_key IN ('google_client_id', 'google_client_secret', 'google_redirect_uri')"
    );
}

const MAX_FAILED_LOGIN_ATTEMPTS = 5;
const OTP_EXPIRY_MINUTES = 10;

function smtp_mail_config(?PDO $pdo = null): array
{
    $envUser = trim((string) (getenv('TAEKWONDO_SMTP_USER') ?: ''));
    $envPass = preg_replace('/\s+/', '', trim((string) (getenv('TAEKWONDO_SMTP_PASSWORD') ?: '')));

    $smtpIni = parse_local_ini_file('smtp.local.ini');
    $googleIni = parse_local_ini_file('google.local.ini');

    $dbSettings = [];
    try {
        $conn = $pdo instanceof PDO ? $pdo : db();
        ensure_app_settings_table($conn);
        $rows = $conn->query(
            "SELECT setting_key, setting_value FROM app_settings
             WHERE setting_key IN ('smtp_user', 'smtp_password')"
        )->fetchAll();
        foreach ($rows as $row) {
            $dbSettings[(string) $row['setting_key']] = trim((string) $row['setting_value']);
        }
    } catch (Throwable $ignored) {
        // Fallback to env/ini if DB is not ready.
    }

    $source = 'none';
    $user = '';
    $password = '';

    if ($envUser !== '' && $envPass !== '') {
        $source = 'environment';
        $user = $envUser;
        $password = (string) $envPass;
    } elseif (!empty($smtpIni['smtp_user'] ?? '') && !empty($smtpIni['smtp_password'] ?? '')) {
        $source = 'smtp.local.ini';
        $user = trim((string) $smtpIni['smtp_user']);
        $password = (string) preg_replace('/\s+/', '', trim((string) $smtpIni['smtp_password']));
    } elseif (!empty($googleIni['smtp_user'] ?? '') && !empty($googleIni['smtp_password'] ?? '')) {
        $source = 'google.local.ini';
        $user = trim((string) $googleIni['smtp_user']);
        $password = (string) preg_replace('/\s+/', '', trim((string) $googleIni['smtp_password']));
    } elseif (!empty($dbSettings['smtp_user'] ?? '') && !empty($dbSettings['smtp_password'] ?? '')) {
        $source = 'database';
        $user = trim((string) $dbSettings['smtp_user']);
        $password = (string) preg_replace('/\s+/', '', trim((string) $dbSettings['smtp_password']));
    }

    return [
        'user' => $user,
        'password' => $password,
        'configured' => $user !== '' && $password !== '' && (bool) filter_var($user, FILTER_VALIDATE_EMAIL),
        'source' => $source,
    ];
}

function save_smtp_mail_settings(PDO $pdo, string $user, string $password): void
{
    ensure_app_settings_table($pdo);
    $user = strtolower(trim($user));
    $password = (string) preg_replace('/\s+/', '', trim($password));

    if ($user === '' || !filter_var($user, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Enter a valid Gmail sender address.');
    }
    if ($password === '') {
        throw new InvalidArgumentException('Enter the Gmail App Password.');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $stmt->execute(['smtp_user', $user]);
    $stmt->execute(['smtp_password', $password]);
}

function clear_smtp_mail_settings(PDO $pdo): void
{
    ensure_app_settings_table($pdo);
    $pdo->exec("DELETE FROM app_settings WHERE setting_key IN ('smtp_user', 'smtp_password')");
}

function ensure_login_security_schema(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $columns = $pdo->query('SHOW COLUMNS FROM app_users')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('failed_login_attempts', $columns, true)) {
        $pdo->exec('ALTER TABLE app_users ADD COLUMN failed_login_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0');
    }
    if (!in_array('locked_at', $columns, true)) {
        $pdo->exec('ALTER TABLE app_users ADD COLUMN locked_at DATETIME NULL');
    }
    if (!in_array('last_failed_login_at', $columns, true)) {
        $pdo->exec('ALTER TABLE app_users ADD COLUMN last_failed_login_at DATETIME NULL');
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS password_reset_otps (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            email VARCHAR(150) NOT NULL,
            otp_hash VARCHAR(255) NOT NULL,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_password_reset_user_expires (user_id, expires_at),
            CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES app_users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $ensured = true;
}

function mask_email_address(string $email): string
{
    $parts = explode('@', trim($email), 2);
    if (count($parts) !== 2) {
        return '***';
    }
    [$local, $domain] = $parts;
    $len = strlen($local);
    if ($len <= 2) {
        $maskedLocal = substr($local, 0, 1) . '***';
    } else {
        $maskedLocal = substr($local, 0, 2) . str_repeat('*', min(5, $len - 2)) . substr($local, -1);
    }
    return $maskedLocal . '@' . $domain;
}

function resolve_account_email(array $user): ?string
{
    $username = trim((string) ($user['username'] ?? ''));
    if ($username !== '' && filter_var($username, FILTER_VALIDATE_EMAIL)) {
        return strtolower($username);
    }
    $studentEmail = trim((string) ($user['student_email'] ?? ''));
    if ($studentEmail !== '' && filter_var($studentEmail, FILTER_VALIDATE_EMAIL)) {
        return strtolower($studentEmail);
    }
    return null;
}

function find_user_for_auth(PDO $pdo, string $identifier): ?array
{
    $identifier = trim($identifier);
    if ($identifier === '') {
        return null;
    }
    ensure_student_account_links($pdo);
    ensure_login_security_schema($pdo);

    $stmt = $pdo->prepare(
        'SELECT u.id, u.username, u.password_hash, u.role, u.student_id, u.status,
                u.failed_login_attempts, u.locked_at, u.last_failed_login_at,
                s.email AS student_email, s.full_name AS student_full_name, s.student_code
         FROM app_users u
         LEFT JOIN students s ON s.id = u.student_id
         WHERE LOWER(u.username) = LOWER(?)
            OR (u.role = \'student\' AND (
                LOWER(s.student_code) = LOWER(?)
                OR (LOWER(s.email) = LOWER(?) AND (
                    SELECT COUNT(*) FROM students email_match WHERE LOWER(email_match.email) = LOWER(s.email)
                ) = 1)
            ))
         ORDER BY CASE
             WHEN LOWER(u.username) = LOWER(?) THEN 0
             WHEN LOWER(s.student_code) = LOWER(?) THEN 1
             ELSE 2
         END
         LIMIT 1'
    );
    $stmt->execute([$identifier, $identifier, $identifier, $identifier, $identifier]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function db(): PDO
{
    static $pdo;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $local = local_db_settings();
    $host = getenv('TAEKWONDO_DB_HOST') ?: ($local['host'] ?? DB_HOST);
    $port = getenv('TAEKWONDO_DB_PORT') ?: ($local['port'] ?? DB_PORT);
    $name = getenv('TAEKWONDO_DB_NAME') ?: ($local['name'] ?? DB_NAME);
    $user = getenv('TAEKWONDO_DB_USER') ?: ($local['user'] ?? DB_USER);
    $envPass = getenv('TAEKWONDO_DB_PASS');
    $pass = $envPass !== false ? $envPass : ($local['pass'] ?? DB_PASS);

    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    return $pdo;
}

function combined_training_attendance_sql(): string
{
    return "SELECT h.student_id, h.session_date,
                   CASE WHEN a.id IS NULL THEN h.status ELSE 'Present' END AS status,
                   h.created_at
            FROM attendance_history h
            LEFT JOIN attendance a
              ON a.student_id = h.student_id
             AND a.activity = 'Training'
             AND a.attended_on = h.session_date
            WHERE h.status IN ('Present', 'Absent')
            UNION ALL
            SELECT a.student_id, a.attended_on AS session_date, 'Present' AS status,
                   a.created_at
            FROM attendance a
            WHERE a.activity = 'Training'
              AND NOT EXISTS (
                  SELECT 1 FROM attendance_history h
                  WHERE h.student_id = a.student_id
                    AND h.session_date = a.attended_on
              )";
}

function ensure_student_qr_tokens(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $column = $pdo->query("SHOW COLUMNS FROM students LIKE 'qr_token'")->fetch();
    if (!$column) {
        $pdo->exec('ALTER TABLE students ADD COLUMN qr_token VARCHAR(64) NULL');
    }

    $students = $pdo->query('SELECT id, qr_token FROM students')->fetchAll();
    $update = $pdo->prepare('UPDATE students SET qr_token = ? WHERE id = ?');
    foreach ($students as $student) {
        if (!preg_match('/\A[a-f0-9]{64}\z/i', (string) ($student['qr_token'] ?? ''))) {
            $update->execute([bin2hex(random_bytes(32)), $student['id']]);
        }
    }

    $indexes = $pdo->query("SHOW INDEX FROM students WHERE Column_name = 'qr_token'")->fetchAll();
    $hasUniqueIndex = false;
    foreach ($indexes as $index) {
        if ((int) $index['Non_unique'] === 0) {
            $hasUniqueIndex = true;
            break;
        }
    }
    if (!$hasUniqueIndex) {
        $pdo->exec(
            'ALTER TABLE students MODIFY qr_token VARCHAR(64) NOT NULL, ' .
            'ADD UNIQUE KEY uq_students_qr_token (qr_token)'
        );
    }

    $ensured = true;
}

function ensure_student_account_links(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $column = $pdo->query("SHOW COLUMNS FROM app_users LIKE 'student_id'")->fetch();
    if (!$column) {
        $pdo->exec('ALTER TABLE app_users ADD COLUMN student_id INT UNSIGNED NULL');
    }

    $indexes = $pdo->query("SHOW INDEX FROM app_users WHERE Column_name = 'student_id'")->fetchAll();
    $hasUniqueIndex = false;
    foreach ($indexes as $index) {
        if ((int) $index['Non_unique'] === 0) {
            $hasUniqueIndex = true;
            break;
        }
    }
    if (!$hasUniqueIndex) {
        $pdo->exec('ALTER TABLE app_users ADD UNIQUE KEY uq_app_users_student_id (student_id)');
    }

    $foreignKey = $pdo->query(
        "SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'app_users'
           AND COLUMN_NAME = 'student_id'
           AND REFERENCED_TABLE_NAME = 'students'
         LIMIT 1"
    )->fetch();
    if (!$foreignKey) {
        $pdo->exec(
            'ALTER TABLE app_users ADD CONSTRAINT fk_app_users_student ' .
            'FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE SET NULL'
        );
    }

    $accountColumns = $pdo->query('SHOW COLUMNS FROM app_users')->fetchAll();
    $accountColumnNames = array_column($accountColumns, 'Field');
    if (!in_array('status', $accountColumnNames, true)) {
        $pdo->exec(
            "ALTER TABLE app_users ADD COLUMN status ENUM('pending', 'active', 'inactive') NOT NULL DEFAULT 'active'"
        );
    }
    foreach ($accountColumns as $column) {
        if ($column['Field'] === 'status' && stripos((string) $column['Type'], "'inactive'") === false) {
            $pdo->exec(
                "ALTER TABLE app_users MODIFY status ENUM('pending', 'active', 'inactive') NOT NULL DEFAULT 'active'"
            );
        }
        if ($column['Field'] === 'username' && preg_match('/varchar\((\d+)\)/i', (string) $column['Type'], $matches) && (int) $matches[1] < 150) {
            $pdo->exec('ALTER TABLE app_users MODIFY username VARCHAR(150) NOT NULL');
        }
    }

    $studentColumns = $pdo->query('SHOW COLUMNS FROM students')->fetchAll();
    $studentColumnNames = array_column($studentColumns, 'Field');
    if (!in_array('emergency_contact', $studentColumnNames, true)) {
        $pdo->exec('ALTER TABLE students ADD COLUMN emergency_contact VARCHAR(80) NULL AFTER phone');
    }
    if (!in_array('account_status', $studentColumnNames, true)) {
        $pdo->exec(
            "ALTER TABLE students ADD COLUMN account_status ENUM('pending', 'active', 'inactive') NOT NULL DEFAULT 'active' AFTER emergency_contact"
        );
    } else {
        foreach ($studentColumns as $column) {
            if ($column['Field'] === 'account_status' && stripos((string) $column['Type'], "'inactive'") === false) {
                $pdo->exec(
                    "ALTER TABLE students MODIFY account_status ENUM('pending', 'active', 'inactive') NOT NULL DEFAULT 'active'"
                );
                break;
            }
        }
    }

    $ensured = true;
}

function ensure_attendance_unique_key(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $index = $pdo->query(
        "SHOW INDEX FROM attendance WHERE Key_name = 'uq_attendance_student_activity_date'"
    )->fetch();
    if (!$index) {
        $duplicate = $pdo->query(
            'SELECT student_id, activity, attended_on
             FROM attendance
             GROUP BY student_id, activity, attended_on
             HAVING COUNT(*) > 1
             LIMIT 1'
        )->fetch();
        if ($duplicate) {
            throw new RuntimeException(
                'Attendance contains duplicate student/activity/date records. Resolve duplicates before enabling attendance uniqueness.'
            );
        }
        $pdo->exec(
            'ALTER TABLE attendance
             ADD UNIQUE KEY uq_attendance_student_activity_date (student_id, activity, attended_on)'
        );
    }

    $ensured = true;
}

function ensure_recurring_training_sessions(PDO $pdo): int
{
    static $sessionCount = null;
    if (is_int($sessionCount)) {
        return $sessionCount;
    }

    $startDate = new DateTimeImmutable('2021-01-01');
    $today = new DateTimeImmutable('today');
    $holidayDates = array_fill_keys(
        $pdo->query(
            "SELECT session_date FROM attendance_history WHERE status = 'Holiday'"
        )->fetchAll(PDO::FETCH_COLUMN),
        true
    );
    $pdo->exec(
        "DELETE ts FROM training_sessions ts
         JOIN attendance_history h ON h.session_date = ts.session_date
         WHERE h.status = 'Holiday'
           AND NOT EXISTS (
               SELECT 1 FROM attendance a
               WHERE a.activity = 'Training' AND a.attended_on = ts.session_date
           )"
    );
    $scheduledDates = [];
    for ($date = $startDate; $date <= $today; $date = $date->modify('+1 day')) {
        $sessionDate = $date->format('Y-m-d');
        if (
            in_array((int) $date->format('w'), [0, 4, 6], true)
            && !isset($holidayDates[$sessionDate])
        ) {
            $scheduledDates[] = $sessionDate;
        }
    }

    foreach (array_chunk($scheduledDates, 500) as $dateChunk) {
        $placeholders = implode(',', array_fill(0, count($dateChunk), '(?)'));
        $insert = $pdo->prepare(
            'INSERT IGNORE INTO training_sessions (session_date) VALUES ' . $placeholders
        );
        $insert->execute($dateChunk);
    }

    $sessionCount = count($scheduledDates);
    return $sessionCount;
}

function ensure_competition_date_columns(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $columns = $pdo->query('SHOW COLUMNS FROM competitions')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('end_date', $columns, true)) {
        $pdo->exec('ALTER TABLE competitions ADD COLUMN end_date DATE NULL AFTER event_date');
    }
    $ensured = true;
}

function format_competition_date_range(?string $startDate, ?string $endDate = null): string
{
    $start = trim((string) ($startDate ?? ''));
    $end = trim((string) ($endDate ?? ''));
    if ($start === '') {
        return 'Date TBA';
    }
    if ($end === '' || $end <= $start) {
        return $start;
    }
    try {
        $days = (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days + 1;
        return $start . ' to ' . $end . ' (' . $days . ' days)';
    } catch (Throwable $ignored) {
        return $start . ' to ' . $end;
    }
}

function competition_date_status(?string $startDate, ?string $endDate = null): ?array
{
    $start = trim((string) ($startDate ?? ''));
    if ($start === '') {
        return null;
    }
    $end = trim((string) ($endDate ?? ''));
    $effectiveEnd = ($end !== '' && $end >= $start) ? $end : $start;
    $today = date('Y-m-d');
    if ($today < $start) {
        return ['label' => 'Upcoming', 'class' => 'badge-upcoming'];
    }
    if ($today <= $effectiveEnd) {
        return ['label' => 'Ongoing', 'class' => 'badge-ongoing'];
    }
    return ['label' => 'Past', 'class' => 'badge-past'];
}

function ensure_attendance_prediction_table(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS attendance_predictions (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            student_id INT UNSIGNED NOT NULL,
            forecast_date DATE NOT NULL,
            predicted_status ENUM('Present', 'Absent') NOT NULL,
            vote_share DECIMAL(5,2) NOT NULL,
            training_sample_count INT UNSIGNED NOT NULL,
            validation_sample_count INT UNSIGNED NOT NULL,
            validation_accuracy DECIMAL(5,2) NOT NULL,
            baseline_accuracy DECIMAL(5,2) NOT NULL,
            generated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_attendance_prediction_student_date (student_id, forecast_date),
            CONSTRAINT fk_attendance_prediction_student
                FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
        ) ENGINE=InnoDB"
    );

    $ensured = true;
}

function ensure_prediction_feature_columns(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $columnsToAdd = [
        'training_sessions' => [
            'training_type' => "ENUM('Regular', 'Online', 'Special') NOT NULL DEFAULT 'Regular'",
        ],
        'belt_gradings' => [
            'previous_belt' => 'VARCHAR(50) NULL',
        ],
        'performance_assessments' => [
            'period_length' => 'INT UNSIGNED NULL',
            'training_type' => 'VARCHAR(20) NULL',
            'attended_sessions' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'eligible_sessions' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'recent_30d_attendance_rate' => 'DECIMAL(5,2) NOT NULL DEFAULT 0.00',
            'max_consecutive_absences' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'competition_wins' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'competition_losses' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'competition_win_rate' => 'DECIMAL(5,2) NOT NULL DEFAULT 0.00',
            'competition_outcome' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            'competition_result_score' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'achievement_type_code' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            'gold_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'silver_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'bronze_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'general_achievement_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'current_belt' => 'VARCHAR(50) NULL',
            'previous_belt' => 'VARCHAR(50) NULL',
            'current_belt_rank' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            'previous_belt_rank' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            'belt_change' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            'grading_attempts' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'grading_pass_rate' => 'DECIMAL(5,2) NOT NULL DEFAULT 0.00',
        ],
        'model_predictions' => [
            'period_length' => 'INT UNSIGNED NULL',
            'training_type' => 'VARCHAR(20) NULL',
            'attended_sessions' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'eligible_sessions' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'recent_30d_attendance_rate' => 'DECIMAL(5,2) NOT NULL DEFAULT 0.00',
            'max_consecutive_absences' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'competition_wins' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'competition_losses' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'competition_win_rate' => 'DECIMAL(5,2) NOT NULL DEFAULT 0.00',
            'competition_outcome' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            'competition_result_score' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'achievement_type_code' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            'gold_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'silver_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'bronze_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'general_achievement_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'current_belt' => 'VARCHAR(50) NULL',
            'previous_belt' => 'VARCHAR(50) NULL',
            'current_belt_rank' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            'previous_belt_rank' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            'belt_change' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            'grading_attempts' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'grading_pass_rate' => 'DECIMAL(5,2) NOT NULL DEFAULT 0.00',
            'attendance_dt_level' => "ENUM('Low', 'Medium', 'High') NULL",
            'competition_dt_level' => "ENUM('Low', 'Medium', 'High') NULL",
            'achievement_dt_level' => "ENUM('Low', 'Medium', 'High') NULL",
            'belt_dt_level' => "ENUM('Low', 'Medium', 'High') NULL",
            'vote_high_pct' => 'DECIMAL(5,2) NULL',
            'vote_medium_pct' => 'DECIMAL(5,2) NULL',
            'vote_low_pct' => 'DECIMAL(5,2) NULL',
            'performance_score' => 'DECIMAL(5,2) NULL',
            'attendance_score' => 'DECIMAL(5,2) NULL',
            'competition_score' => 'DECIMAL(5,2) NULL',
            'achievement_score' => 'DECIMAL(5,2) NULL',
            'belt_score' => 'DECIMAL(5,2) NULL',
            'risk_level' => 'VARCHAR(30) NULL',
            'grading_readiness' => 'VARCHAR(40) NULL',
            'competition_readiness' => 'VARCHAR(40) NULL',
            'analysis_summary' => 'TEXT NULL',
        ],
        'achievements' => [
            'achievement_type' => "VARCHAR(50) NOT NULL DEFAULT 'General'",
        ],
    ];
    $addedColumns = [];

    foreach ($columnsToAdd as $table => $columns) {
        $existingColumns = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($columns as $column => $definition) {
            if (!in_array($column, $existingColumns, true)) {
                $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
                $addedColumns[$table][$column] = true;
            }
        }
    }

    $resultWeight = "CASE
        WHEN LOWER(a.achievement_type) IN ('champion (gold)', 'gold', 'champion')
             OR LOWER(a.title) LIKE '%gold%' OR LOWER(a.title) LIKE '%champion%' THEN 3
        WHEN LOWER(a.achievement_type) IN ('first runner-up (silver)', 'silver', 'first runner-up')
             OR LOWER(a.title) LIKE '%silver%' OR LOWER(a.title) LIKE '%first runner-up%' THEN 2
        WHEN LOWER(a.achievement_type) IN ('second runner-up (bronze)', 'bronze', 'second runner-up')
             OR LOWER(a.title) LIKE '%bronze%' OR LOWER(a.title) LIKE '%second runner-up%' THEN 1
        ELSE 0
    END";
    $outcomeRank = "CASE
        WHEN LOWER(a.achievement_type) IN ('champion (gold)', 'gold', 'champion')
             OR LOWER(a.title) LIKE '%gold%' OR LOWER(a.title) LIKE '%champion%' THEN 4
        WHEN LOWER(a.achievement_type) IN ('first runner-up (silver)', 'silver', 'first runner-up')
             OR LOWER(a.title) LIKE '%silver%' OR LOWER(a.title) LIKE '%first runner-up%' THEN 3
        WHEN LOWER(a.achievement_type) IN ('second runner-up (bronze)', 'bronze', 'second runner-up')
             OR LOWER(a.title) LIKE '%bronze%' OR LOWER(a.title) LIKE '%second runner-up%' THEN 2
        ELSE 1
    END";

    if (isset($addedColumns['performance_assessments']['competition_result_score'])) {
        $pdo->exec(
            "UPDATE performance_assessments p
             SET competition_result_score = (
                 SELECT COALESCE(SUM({$resultWeight}), 0)
                 FROM achievements a
                 WHERE a.student_id = p.student_id
                   AND a.achieved_on IS NOT NULL
                   AND a.achieved_on <= p.assessed_on
             )"
        );
    }
    if (isset($addedColumns['performance_assessments']['competition_outcome'])) {
        $pdo->exec(
            "UPDATE performance_assessments p
             SET competition_outcome = GREATEST(
                 CASE WHEN p.competition_count > 0 THEN 1 ELSE 0 END,
                 COALESCE((
                     SELECT MAX(CASE
                         WHEN LOWER(a.achievement_type) IN ('champion (gold)', 'gold', 'champion')
                              OR LOWER(a.title) LIKE '%gold%' OR LOWER(a.title) LIKE '%champion%' THEN 4
                         WHEN LOWER(a.achievement_type) IN ('first runner-up (silver)', 'silver', 'first runner-up')
                              OR LOWER(a.title) LIKE '%silver%' OR LOWER(a.title) LIKE '%first runner-up%' THEN 3
                         WHEN LOWER(a.achievement_type) IN ('second runner-up (bronze)', 'bronze', 'second runner-up')
                              OR LOWER(a.title) LIKE '%bronze%' OR LOWER(a.title) LIKE '%second runner-up%' THEN 2
                         ELSE 0
                     END)
                     FROM achievements a
                     WHERE a.student_id = p.student_id
                       AND a.achieved_on IS NOT NULL
                       AND a.achieved_on <= p.assessed_on
                 ), 0)
             )"
        );
    }
    if (isset($addedColumns['performance_assessments']['achievement_type_code'])) {
        $pdo->exec(
            "UPDATE performance_assessments p
             SET achievement_type_code = COALESCE((
                 SELECT MAX({$outcomeRank})
                 FROM achievements a
                 WHERE a.student_id = p.student_id
                   AND a.achieved_on IS NOT NULL
                   AND a.achieved_on <= p.assessed_on
             ), 0),
             gold_count = COALESCE((
                 SELECT SUM(CASE WHEN LOWER(a.achievement_type) IN ('champion (gold)', 'gold', 'champion') OR LOWER(a.title) LIKE '%gold%' OR LOWER(a.title) LIKE '%champion%' THEN 1 ELSE 0 END)
                 FROM achievements a WHERE a.student_id = p.student_id AND a.achieved_on IS NOT NULL AND a.achieved_on <= p.assessed_on
             ), 0),
             silver_count = COALESCE((
                 SELECT SUM(CASE WHEN LOWER(a.achievement_type) IN ('first runner-up (silver)', 'silver', 'first runner-up') OR LOWER(a.title) LIKE '%silver%' OR LOWER(a.title) LIKE '%first runner-up%' THEN 1 ELSE 0 END)
                 FROM achievements a WHERE a.student_id = p.student_id AND a.achieved_on IS NOT NULL AND a.achieved_on <= p.assessed_on
             ), 0),
             bronze_count = COALESCE((
                 SELECT SUM(CASE WHEN LOWER(a.achievement_type) IN ('second runner-up (bronze)', 'bronze', 'second runner-up') OR LOWER(a.title) LIKE '%bronze%' OR LOWER(a.title) LIKE '%second runner-up%' THEN 1 ELSE 0 END)
                 FROM achievements a WHERE a.student_id = p.student_id AND a.achieved_on IS NOT NULL AND a.achieved_on <= p.assessed_on
             ), 0)"
        );
    }
    if (isset($addedColumns['performance_assessments']['belt_change'])) {
        $pdo->exec(
            "UPDATE performance_assessments p
             JOIN students s ON s.id = p.student_id
             SET p.current_belt = COALESCE(p.current_belt, s.belt_level),
                 p.belt_change = CASE WHEN p.belt_progression > 0 THEN p.belt_progression ELSE 0 END"
        );
        $rows = $pdo->query('SELECT id, current_belt, belt_change FROM performance_assessments')->fetchAll();
        $upd = $pdo->prepare('UPDATE performance_assessments SET current_belt_rank = ?, previous_belt_rank = ? WHERE id = ?');
        foreach ($rows as $row) {
            $currRank = belt_level_to_rank($row['current_belt'] ?? null);
            $prevRank = max(0, $currRank - (int) $row['belt_change']);
            $upd->execute([$currRank, $prevRank, (int) $row['id']]);
        }
    }
    if (isset($addedColumns['model_predictions']['competition_result_score'])) {
        $pdo->exec(
            "UPDATE model_predictions p
             SET competition_result_score = (
                 SELECT COALESCE(SUM({$resultWeight}), 0)
                 FROM achievements a
                 WHERE a.student_id = p.student_id
                   AND a.achieved_on IS NOT NULL
                   AND a.achieved_on <= DATE(p.generated_at)
             )"
        );
    }

    $ensured = true;
}

function require_login(): void
{
    if (empty($_SESSION['user'])) {
        header('Location: Login.php');
        exit;
    }

    try {
        $statement = db()->prepare(
            'SELECT u.role, u.status, u.student_id, s.account_status AS student_account_status
             FROM app_users u
             LEFT JOIN students s ON s.id = u.student_id
             WHERE u.id = ?'
        );
        $statement->execute([(int) ($_SESSION['user']['id'] ?? 0)]);
        $account = $statement->fetch();
    } catch (PDOException $exception) {
        error_log('Unable to verify the signed-in account: ' . $exception->getMessage());
        http_response_code(503);
        exit('Account status could not be verified. Please try again later.');
    }

    if (!$account
        || $account['status'] !== 'active'
        || !in_array($account['role'], ['admin', 'coach', 'student'], true)
        || ($account['role'] === 'student' && $account['student_account_status'] !== 'active')) {
        unset($_SESSION['user']);
        session_regenerate_id(true);
        header('Location: Login.php?inactive=1');
        exit;
    }

    $_SESSION['user']['role'] = $account['role'];
    $_SESSION['user']['student_id'] = $account['student_id'];
}

function ensure_id_photo_columns(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    foreach (['students', 'app_users'] as $table) {
        $columns = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('id_photo_path', $columns, true)) {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN id_photo_path VARCHAR(255) NULL");
        }
    }

    $ensured = true;
}

function id_photo_storage_dir(): string
{
    $configuredDirectory = getenv('TAEKWONDO_ID_PHOTO_DIR');
    if ($configuredDirectory !== false && trim($configuredDirectory) !== '') {
        return rtrim($configuredDirectory, "\\/");
    }

    $documentRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $storageParent = $documentRoot === false ? dirname(__DIR__) : dirname($documentRoot);
    return $storageParent . DIRECTORY_SEPARATOR . 'taekwondo-id-photos';
}

function id_photo_file_path(string $filename): string
{
    if (!preg_match('/\A[a-f0-9]{48}\.(?:jpg|png|webp)\z/i', $filename)) {
        throw new InvalidArgumentException('Invalid ID photo filename.');
    }

    return id_photo_storage_dir() . DIRECTORY_SEPARATOR . $filename;
}

function delete_id_photo(?string $filename): void
{
    if ($filename === null || $filename === '') {
        return;
    }

    if (!preg_match('/\A[a-f0-9]{48}\.(?:jpg|png|webp)\z/i', $filename)) {
        error_log('Unable to remove a Taekwondo ID photo with an invalid stored filename.');
        return;
    }
    $path = id_photo_storage_dir() . DIRECTORY_SEPARATOR . $filename;
    if (is_file($path) && !@unlink($path)) {
        error_log('Unable to remove a replaced Taekwondo ID photo.');
    }
}

function require_roles(array $roles): void
{
    require_login();
    if (!in_array((string) ($_SESSION['user']['role'] ?? ''), $roles, true)) {
        http_response_code(403);
        exit('You do not have permission to access this page.');
    }
}

const BELT_LEVELS = [
    'White Belt (10th Gup)',
    'Yellow Tip (9th Gup)',
    'Yellow Belt (8th Gup)',
    'Green Tip (7th Gup)',
    'Green Belt (6th Gup)',
    'Blue Tip (5th Gup)',
    'Blue Belt (4th Gup)',
    'Red Tip (3rd Gup)',
    'Red Belt (2nd Gup)',
    'Black Tip (1st Gup)',
    'Black Belt (1st Dan)',
    'Black Belt (2nd Dan)',
    'Black Belt (3rd Dan)',
    'Black Belt (4th Dan)',
    'Black Belt (5th Dan)',
    'Black Belt (6th Dan)',
    'Black Belt (7th Dan)',
    'Black Belt (8th Dan)',
    'Black Belt (9th Dan)',
];
const BELT_GRADING_RESULTS = ['Passed', 'Failed', 'Absent'];
const TRAINING_TYPES = ['Regular', 'Online', 'Special'];
const COMPETITION_OUTCOME_LABELS = [
    0 => 'None',
    1 => 'Participant (Lost / No Medal)',
    2 => 'Bronze (2nd Runner-up)',
    3 => 'Silver (1st Runner-up)',
    4 => 'Gold (Champion)',
];
const ACHIEVEMENT_TYPE_LABELS = [
    0 => 'None',
    1 => 'General',
    2 => 'Bronze',
    3 => 'Silver',
    4 => 'Gold',
];
const ACHIEVEMENT_FORM_TYPES = [
    'General' => 'General achievement',
    'Champion (Gold)' => 'Champion (Gold)',
    'First Runner-up (Silver)' => 'First Runner-up (Silver)',
    'Second Runner-up (Bronze)' => 'Second Runner-up (Bronze)',
    'Competition Participant (No Medal)' => 'Competition Participant (Attended / Lost - No Medal)',
];

function belt_level_to_rank(?string $beltLevel): int
{
    $normalized = trim((string) ($beltLevel ?? ''));
    if ($normalized === '') {
        return 0;
    }
    $index = array_search($normalized, BELT_LEVELS, true);
    if ($index !== false) {
        return (int) $index + 1;
    }
    $lower = strtolower($normalized);
    foreach (BELT_LEVELS as $idx => $label) {
        if (strtolower($label) === $lower) {
            return $idx + 1;
        }
    }
    if (str_contains($lower, 'white')) {
        return 1;
    }
    if (str_contains($lower, 'yellow tip')) {
        return 2;
    }
    if (str_contains($lower, 'yellow')) {
        return 3;
    }
    if (str_contains($lower, 'green tip')) {
        return 4;
    }
    if (str_contains($lower, 'green')) {
        return 5;
    }
    if (str_contains($lower, 'blue tip')) {
        return 6;
    }
    if (str_contains($lower, 'blue')) {
        return 7;
    }
    if (str_contains($lower, 'red tip')) {
        return 8;
    }
    if (str_contains($lower, 'red')) {
        return 9;
    }
    if (str_contains($lower, 'black tip')) {
        return 10;
    }
    if (preg_match('/(\d+)\s*(?:st|nd|rd|th)?\s*dan/i', $lower, $matches)) {
        return min(19, 10 + max(1, (int) $matches[1]));
    }
    if (str_contains($lower, 'black')) {
        return 11;
    }
    return 0;
}

function training_type_to_code(?string $trainingType): ?int
{
    $normalized = strtolower(trim((string) ($trainingType ?? '')));
    if ($normalized === '') {
        return null;
    }
    return match ($normalized) {
        'regular' => 0,
        'online' => 1,
        'special' => 2,
        default => null,
    };
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf_token(?string $token): bool
{
    return is_string($token)
        && !empty($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function render_sidebar(string $activePage): void
{
    $role = (string) ($_SESSION['user']['role'] ?? '');
    $username = (string) ($_SESSION['user']['username'] ?? '');
    $isStaff = in_array($role, ['admin', 'coach'], true);
    $icons = [
        'dashboard' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>',
        'students' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'qr' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="6" height="6" rx="1"/><rect x="15" y="3" width="6" height="6" rx="1"/><rect x="3" y="15" width="6" height="6" rx="1"/><path d="M15 15h2v2h-2zm4 0h2v2h-2zm-4 4h2v2h-2zm4 0h2v2h-2z"/></svg>',
        'checkin' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="6" height="6" rx="1"/><rect x="15" y="3" width="6" height="6" rx="1"/><rect x="3" y="15" width="6" height="6" rx="1"/><path d="m14 17 2 2 5-5"/></svg>',
        'attendance' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/><path d="m9 16 2 2 4-4"/></svg>',
        'competition' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"/><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/></svg>',
        'achievement' => '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="6"/><path d="M15.477 12.89 17 22l-5-3-5 3 1.523-9.11"/></svg>',
        'belt' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 10h18v4H3z"/><path d="m10 14-3 7"/><path d="m14 14 3 7"/></svg>',
        'prediction' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>',
        'reports' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M8 13h8M8 17h6"/></svg>',
        'users' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>',
    ];
    $links = [
        ['href' => 'index.php', 'page' => 'dashboard', 'label' => 'Dashboard', 'show' => true],
        ['href' => 'students.php', 'page' => 'students', 'label' => 'Students', 'show' => true],
        ['href' => 'qr-attendance.php', 'page' => 'qr', 'label' => 'QR Attendance', 'show' => $isStaff],
        ['href' => 'class-checkin.php', 'page' => 'checkin', 'label' => 'Class QR Check-In', 'show' => !$isStaff],
        ['href' => 'module.php?type=attendance', 'page' => 'attendance', 'label' => 'Attendance', 'show' => $isStaff],
        ['href' => 'module.php?type=competitions', 'page' => 'competition', 'label' => 'Competitions', 'show' => true],
        ['href' => 'module.php?type=achievements', 'page' => 'achievement', 'label' => 'Achievements', 'show' => true],
        ['href' => 'module.php?type=grading', 'page' => 'belt', 'label' => 'Belt Grading', 'show' => true],
        ['href' => 'module.php?type=prediction', 'page' => 'prediction', 'label' => 'Performance Prediction', 'show' => $isStaff],
        ['href' => 'module.php?type=reports', 'page' => 'reports', 'label' => 'Reports', 'show' => $isStaff],
        ['href' => 'users.php', 'page' => 'users', 'label' => 'Staff Accounts', 'show' => $isStaff],
    ];
    ?>
    <div class="sidebar-backdrop" data-sidebar-backdrop hidden></div>
    <aside class="sidebar" id="app-sidebar" aria-label="Academy sidebar">
      <div class="sidebar-top">
        <button class="sidebar-close" type="button" data-sidebar-close aria-label="Close navigation menu">&times;</button>
        <div class="brand">TAEKWONDO<br><span>STUDENT MANAGEMENT</span></div>
      </div>
      <nav class="nav" aria-label="Primary navigation">
        <?php foreach ($links as $link): ?>
          <?php if (!$link['show']) { continue; } ?>
          <a href="<?= e($link['href']) ?>" data-page="<?= e($link['page']) ?>"<?= $activePage === $link['page'] ? ' class="active" aria-current="page"' : '' ?>>
            <span class="nav-icon"><?= $icons[$link['page']] ?? '' ?></span>
            <span class="nav-label"><?= e($link['label']) ?></span>
          </a>
        <?php endforeach; ?>
      </nav>
      <div class="sidebar-foot">
        <div class="sidebar-user-meta">
          <strong title="<?= e($username) ?>"><?= e($username) ?></strong>
          <span class="sidebar-role-badge"><?= e(ucfirst($role)) ?></span>
        </div>
        <div class="sidebar-foot-links">
          <a href="account.php"><?= $isStaff ? 'Settings' : 'Account' ?></a>
          <a href="logout.php">Sign out</a>
        </div>
      </div>
    </aside>
    <?php
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}
