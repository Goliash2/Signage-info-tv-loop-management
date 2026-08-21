<?php
// backend/public/api/logout.php
require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/logger.php';

requireAuth();
requireCsrf();

// Log the logout activity
logActivity('logout', 'user', $_SESSION['user_id'] ?? null, [
    'username' => $_SESSION['username'] ?? null
]);

// Clear session data, then the session cookie itself, then the session.
$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 42000,
        'path'     => $params['path'],
        'domain'   => $params['domain'],
        'secure'   => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Strict',
    ]);
}

session_destroy();

jsonResponse(['success' => true]);
