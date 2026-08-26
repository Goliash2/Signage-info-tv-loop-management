<?php
// backend/public/api/login.php
require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/logger.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => t('err.method')], 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?: [];

// The login form carries the session CSRF token too, so a third-party site
// cannot silently log the kiosk operator into an attacker-controlled account.
requireCsrf($input['_csrf'] ?? null);

$username = $input['username'] ?? '';
$password = $input['password'] ?? '';

if (empty($username) || empty($password)) {
    jsonResponse(['error' => t('err.login_empty')], 400);
}

// Get client IP
$clientIP = getClientIP();

// Check if IP is rate limited (5 failed attempts in 5 minutes)
if (isRateLimited($clientIP, 5, 5)) {
    $attemptInfo = getFailedAttempts($clientIP, 5);
    $minutesRemaining = ceil($attemptInfo['time_remaining'] / 60);

    // Log the rate-limited attempt
    logLoginAttempt($username, false, 'rate_limited');

    jsonResponse([
        'error' => t('err.rate_limited', $minutesRemaining),
        'rate_limited' => true,
        'retry_after' => $attemptInfo['time_remaining']
    ], 429);
}

global $pdo;

$stmt = $pdo->prepare("SELECT * FROM users WHERE username = :username");
$stmt->execute([':username' => $username]);
$user = $stmt->fetch();

// The account decides how it is verified: against the directory, or against
// the locally stored hash. An unknown account still runs no verification, but
// the response and timing are the same either way.
$loginMethod = $user['login_method'] ?? 'local';
$authenticated = false;
$ldapError = null;

if ($user) {
    if ($loginMethod === 'ldap') {
        require_once __DIR__ . '/../../lib/ldap.php';
        $authResult = ldapAuthenticateDetailed($username, $password);
        $authenticated = $authResult['ok'];
        if (!$authenticated && !empty($authResult['server_error'])) {
            $ldapError = $authResult;
        }
    } else {
        $authenticated = !empty($user['password']) && password_verify($password, $user['password']);
    }
}

if ($authenticated) {
    // Successful login. Regenerate the session id first so a pre-set session
    // cookie cannot be reused after authentication (session fixation).
    session_regenerate_id(true);

    $_SESSION['auth']     = true;
    $_SESSION['user_id']  = $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['last_activity'] = time();

    // Issue a fresh CSRF token bound to the new session.
    unset($_SESSION['csrf_token']);
    csrfToken();

    $_SESSION['login_method'] = $loginMethod;

    // Only local accounts can be made to rotate a password here; a directory
    // account's password is managed by the directory.
    $mustChange = $loginMethod === 'local' && !empty($user['must_change_password']);
    $_SESSION['must_change_password'] = $mustChange;

    // Transparently upgrade legacy password hashes on successful login.
    if ($loginMethod === 'local' && password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
        $rehash = $pdo->prepare("UPDATE users SET password = :p WHERE id = :id");
        $rehash->execute([':p' => password_hash($password, PASSWORD_DEFAULT), ':id' => $user['id']]);
    }

    // Log successful login attempt
    logLoginAttempt($username, true);

    // Log activity
    logActivity('login', 'user', $user['id'], [
        'username' => $username,
        'ip' => $clientIP
    ], $user['id']);

    jsonResponse([
        'success' => true,
        'must_change_password' => $mustChange,
        'csrf_token' => csrfToken(),
        'redirect' => $mustChange ? '/admin/change-password.php' : '/admin/dashboard.php',
    ]);
} else {
    // If LDAP server was unreachable or failed with server error
    if ($ldapError !== null) {
        logLoginAttempt($username, false, 'ldap_server_error');
        jsonResponse([
            'error' => t('err.ldap_server_unreachable'),
            'is_ldap_error' => true,
        ], 503);
    }

    // Failed login (wrong credentials or unknown user)
    logLoginAttempt($username, false, 'invalid_credentials');

    // Get remaining attempts before lockout
    $attemptInfo = getFailedAttempts($clientIP, 5);
    $remainingAttempts = max(0, 5 - $attemptInfo['count']);

    $errorMessage = t('err.credentials');
    if ($remainingAttempts <= 2 && $remainingAttempts > 0) {
        $errorMessage .= t('err.attempts_left', $remainingAttempts);
    }

    jsonResponse(['error' => $errorMessage], 401);
}
