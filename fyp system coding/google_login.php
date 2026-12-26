<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
start_app_session();

if (!empty($_SESSION['user'])) {
    $role = (string) ($_SESSION['user']['role'] ?? '');
    header('Location: ' . ($role === 'student' ? 'student_dashboard.php' : 'admin_dashboard.php'));
    exit;
}

$mode = (string) ($_GET['mode'] ?? 'login');
if (!in_array($mode, ['login', 'register'], true)) {
    header('Location: Login.php?google_error=failed');
    exit;
}

$googleConfig = google_oauth_config();
if (!$googleConfig['configured']) {
    $_SESSION['google_error_detail'] = 'Add your Google OAuth Client ID and Client Secret in Account Settings (Admin) or google.local.ini.';
    header('Location: Login.php?google_error=not_configured');
    exit;
}

$redirectUri = $googleConfig['redirect_uri'];
$redirectParts = parse_url($redirectUri);
if (!is_array($redirectParts) || empty($redirectParts['host'])) {
    error_log('Google sign-in redirect URI configuration is invalid.');
    header('Location: Login.php?google_error=not_configured');
    exit;
}

// Keep the session cookie host aligned with the OAuth redirect host (e.g., localhost vs 127.0.0.1)
// so $_SESSION['google_oauth_state'] is preserved when Google redirects back.
$currentHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
$targetHost = strtolower((string) $redirectParts['host'])
    . (isset($redirectParts['port']) ? ':' . $redirectParts['port'] : '');
if ($currentHost !== '' && $targetHost !== '' && $currentHost !== $targetHost && empty($_GET['aligned'])) {
    $scheme = strtolower((string) ($redirectParts['scheme'] ?? 'http'));
    $callbackDir = str_replace('\\', '/', dirname((string) ($redirectParts['path'] ?? '/google_callback.php')));
    $basePath = ($callbackDir === '/' || $callbackDir === '.' || $callbackDir === '') ? '' : rtrim($callbackDir, '/');
    $alignedUrl = $scheme . '://' . $targetHost . $basePath . '/google_login.php?' . http_build_query([
        'mode' => $mode,
        'aligned' => '1',
    ]);
    header('Location: ' . $alignedUrl);
    exit;
}

$state = bin2hex(random_bytes(32));
$codeVerifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

$_SESSION['google_oauth_state'] = $state;
$_SESSION['google_oauth_mode'] = $mode;
$_SESSION['google_oauth_verifier'] = $codeVerifier;
unset($_SESSION['google_error_detail'], $_SESSION['google_unlinked_email']);

$authorizationUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
    'client_id' => $googleConfig['client_id'],
    'redirect_uri' => $redirectUri,
    'response_type' => 'code',
    'scope' => 'openid email profile',
    'state' => $state,
    'code_challenge' => $codeChallenge,
    'code_challenge_method' => 'S256',
    'prompt' => 'select_account',
]);
header('Location: ' . $authorizationUrl);
exit;
