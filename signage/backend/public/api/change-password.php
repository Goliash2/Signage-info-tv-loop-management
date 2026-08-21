<?php
// backend/public/api/change-password.php
require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/logger.php';

requireAuth();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => t('err.method')], 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?: [];
requireCsrf($input['_csrf'] ?? null);

$currentPassword = (string)($input['current_password'] ?? '');
$newPassword     = (string)($input['new_password'] ?? '');
$confirmPassword = (string)($input['confirm_password'] ?? '');

const MIN_PASSWORD_LENGTH = 12;

if ($currentPassword === '' || $newPassword === '') {
    jsonResponse(['error' => t('err.pw_both_required')], 400);
}

if ($newPassword !== $confirmPassword) {
    jsonResponse(['error' => t('err.pw_mismatch')], 400);
}

if (mb_strlen($newPassword) < MIN_PASSWORD_LENGTH) {
    jsonResponse(['error' => t('err.pw_too_short', MIN_PASSWORD_LENGTH)], 400);
}

if ($newPassword === $currentPassword) {
    jsonResponse(['error' => t('err.pw_same')], 400);
}

// Reject anything built around the words this project used to ship with.
$forbidden = ['admin', 'password', 'signage', 'heslo', 'qwerty', '123456'];
$lowered = mb_strtolower($newPassword);
foreach ($forbidden as $word) {
    if (str_contains($lowered, $word)) {
        jsonResponse(['error' => t('err.pw_forbidden_word', $word)], 400);
    }
}

global $pdo;

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = :id");
$stmt->execute([':id' => $_SESSION['user_id']]);
$user = $stmt->fetch();

// A directory account has no password here to change.
if ($user && ($user['login_method'] ?? 'local') === 'ldap') {
    jsonResponse([
        'error' => t('err.pw_directory')
    ], 400);
}

if (!$user || empty($user['password']) || !password_verify($currentPassword, $user['password'])) {
    logLoginAttempt($_SESSION['username'] ?? '', false, 'change_password_bad_current');
    jsonResponse(['error' => t('err.pw_wrong_current')], 403);
}

$update = $pdo->prepare(
    "UPDATE users
     SET password = :password, must_change_password = 0, password_changed_at = :now
     WHERE id = :id"
);
$update->execute([
    ':password' => password_hash($newPassword, PASSWORD_DEFAULT),
    ':now'      => date('Y-m-d H:i:s'),
    ':id'       => $user['id'],
]);

$_SESSION['must_change_password'] = false;

// A password change invalidates the old session id.
session_regenerate_id(true);

logActivity('change_password', 'user', $user['id'], [
    'username' => $user['username'],
]);

jsonResponse(['success' => true, 'redirect' => '/admin/dashboard.php']);
