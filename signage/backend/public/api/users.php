<?php
// backend/public/api/users.php
// Account management from the admin UI, so each person gets their own login
// instead of everyone sharing one. Without individual accounts the activity
// log cannot attribute anything to anyone.
require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/logger.php';
require_once __DIR__ . '/../../lib/ldap.php';

requireAuth();

global $pdo;

const MIN_PASSWORD_LENGTH = 12;

function generatePassword($length = 20) {
    $alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#$%*-_';
    $max = strlen($alphabet) - 1;
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

const LOGIN_METHODS = ['local', 'ldap'];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $pdo->query(
        "SELECT id, username, login_method, must_change_password, password_changed_at, created_at
         FROM users ORDER BY username"
    );

    $availability = ldapAvailable();

    jsonResponse([
        'users' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        'ldap'  => ['available' => $availability['ok'], 'reason' => $availability['reason']],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => t('err.method')], 405);
}

$input = json_decode(file_get_contents('php://input'), true) ?: [];
requireCsrf($input['_csrf'] ?? null);

$action = $_GET['action'] ?? '';

if ($action === 'create') {
    $username = trim((string)($input['username'] ?? ''));

    if (!preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $username)) {
        jsonResponse(['error' => t('err.username_format')], 400);
    }

    $stmt = $pdo->prepare("SELECT id FROM users WHERE username = :u");
    $stmt->execute([':u' => $username]);
    if ($stmt->fetch()) {
        jsonResponse(['error' => t('err.username_taken')], 409);
    }

    $method = $input['login_method'] ?? 'local';
    if (!in_array($method, LOGIN_METHODS, true)) {
        jsonResponse(['error' => t('err.login_method')], 400);
    }

    if ($method === 'ldap') {
        // A directory account holds no local password at all.
        $stmt = $pdo->prepare(
            "INSERT INTO users (username, password, login_method, must_change_password)
             VALUES (:u, NULL, 'ldap', 0)"
        );
        $stmt->execute([':u' => $username]);
        $newId = $pdo->lastInsertId();

        logActivity('user_create', 'user', $newId, ['username' => $username, 'login_method' => 'ldap']);

        jsonResponse([
            'success'      => true,
            'username'     => $username,
            'login_method' => 'ldap',
            'message'      => t('msg.account_created_ldap'),
        ]);
    }

    $password = generatePassword();
    $stmt = $pdo->prepare(
        "INSERT INTO users (username, password, login_method, must_change_password)
         VALUES (:u, :p, 'local', 1)"
    );
    $stmt->execute([':u' => $username, ':p' => password_hash($password, PASSWORD_DEFAULT)]);
    $newId = $pdo->lastInsertId();

    logActivity('user_create', 'user', $newId, ['username' => $username, 'login_method' => 'local']);

    // Shown once, never stored in plaintext.
    jsonResponse([
        'success'      => true,
        'username'     => $username,
        'login_method' => 'local',
        'password'     => $password,
    ]);
}

if ($action === 'reset') {
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id) jsonResponse(['error' => t('err.user_id')], 400);

    $stmt = $pdo->prepare("SELECT username, login_method FROM users WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) jsonResponse(['error' => t('err.user_missing')], 404);

    if (($user['login_method'] ?? 'local') === 'ldap') {
        jsonResponse([
            'error' => t('err.user_is_directory')
        ], 400);
    }

    $password = generatePassword();
    $stmt = $pdo->prepare(
        "UPDATE users SET password = :p, must_change_password = 1, password_changed_at = NULL WHERE id = :id"
    );
    $stmt->execute([':p' => password_hash($password, PASSWORD_DEFAULT), ':id' => $id]);

    logActivity('user_reset', 'user', $id, ['username' => $user['username']]);

    jsonResponse(['success' => true, 'username' => $user['username'], 'password' => $password]);
}

if ($action === 'set-method') {
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id) jsonResponse(['error' => t('err.user_id')], 400);

    $method = $input['login_method'] ?? '';
    if (!in_array($method, LOGIN_METHODS, true)) {
        jsonResponse(['error' => t('err.login_method')], 400);
    }

    $stmt = $pdo->prepare("SELECT username, login_method FROM users WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) jsonResponse(['error' => t('err.user_missing')], 404);

    if (($user['login_method'] ?? 'local') === $method) {
        jsonResponse(['success' => true, 'message' => t('msg.no_change')]);
    }

    if ($method === 'ldap') {
        // Switching to the directory discards the local password: leaving a
        // usable hash behind would keep a second way into the account.
        $stmt = $pdo->prepare(
            "UPDATE users SET login_method = 'ldap', password = NULL,
                              must_change_password = 0, password_changed_at = NULL
             WHERE id = :id"
        );
        $stmt->execute([':id' => $id]);

        logActivity('user_set_method', 'user', $id, [
            'username' => $user['username'], 'login_method' => 'ldap',
        ]);

        jsonResponse([
            'success' => true,
            'message' => t('msg.switched_to_ldap'),
        ]);
    }

    // Switching back to local: the account needs a password to log in with.
    $password = generatePassword();
    $stmt = $pdo->prepare(
        "UPDATE users SET login_method = 'local', password = :p,
                          must_change_password = 1, password_changed_at = NULL
         WHERE id = :id"
    );
    $stmt->execute([':p' => password_hash($password, PASSWORD_DEFAULT), ':id' => $id]);

    logActivity('user_set_method', 'user', $id, [
        'username' => $user['username'], 'login_method' => 'local',
    ]);

    jsonResponse([
        'success'  => true,
        'username' => $user['username'],
        'password' => $password,
    ]);
}

if ($action === 'delete') {
    $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id) jsonResponse(['error' => t('err.user_id')], 400);

    if ((int)$id === (int)$_SESSION['user_id']) {
        jsonResponse(['error' => t('err.delete_self')], 400);
    }

    // Never leave the system with no way in.
    $remaining = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    if ($remaining <= 1) {
        jsonResponse(['error' => t('err.delete_last')], 400);
    }

    $stmt = $pdo->prepare("SELECT username FROM users WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) jsonResponse(['error' => t('err.user_missing')], 404);

    $stmt = $pdo->prepare("DELETE FROM users WHERE id = :id");
    $stmt->execute([':id' => $id]);

    logActivity('user_delete', 'user', $id, ['username' => $user['username']]);

    jsonResponse(['success' => true]);
}

jsonResponse(['error' => t('err.action')], 400);
