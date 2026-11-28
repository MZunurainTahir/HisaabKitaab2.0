<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

security_headers();
start_secure_session();

// Logging out changes state, so it must be a POST with a valid CSRF token.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_valid($_POST['csrf'] ?? null)) {
    http_response_code(405);
    header('Allow: POST');
    echo 'Use the Sign out button.';
    exit;
}
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
}
session_destroy();
header('Location: login.php?msg=loggedout');
