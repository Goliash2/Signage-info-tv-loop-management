<?php
// backend/db/manage-user.php
// CLI account management. Replaces the old admin/admin default: passwords are
// generated here, shown exactly once, and flagged for a forced change.
//
//   php manage-user.php list
//   php manage-user.php create <username> [password]
//   php manage-user.php reset  <username> [password]
//   php manage-user.php ldap   <username>          -- directory account
//   php manage-user.php delete <username>

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script may only be run from the command line.\n");
}

require_once __DIR__ . '/../lib/DatabaseConnector.php';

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

$command  = $argv[1] ?? 'help';
$username = $argv[2] ?? null;
$password = $argv[3] ?? null;

if (!in_array($command, ['list', 'create', 'reset', 'delete', 'ldap'], true)) {
    echo "Usage:\n";
    echo "  php manage-user.php list\n";
    echo "  php manage-user.php create <username> [password]\n";
    echo "  php manage-user.php reset  <username> [password]\n";
    echo "  php manage-user.php ldap   <username>\n";
    echo "  php manage-user.php delete <username>\n";
    echo "\nOmit the password to have a strong one generated for you.\n";
    echo "'ldap' makes an account authenticate against the directory instead.\n";
    exit(0);
}

try {
    $pdo = (new DatabaseConnector())->getDbLink();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
    fwrite(STDERR, "Database connection failed: " . $e->getMessage() . "\n");
    exit(1);
}

switch ($command) {
    case 'list':
        $rows = $pdo->query("SELECT id, username, login_method, must_change_password, password_changed_at FROM users ORDER BY id")
                    ->fetchAll(PDO::FETCH_ASSOC);
        printf("%-5s %-24s %-9s %-22s %s\n", 'ID', 'USERNAME', 'METHOD', 'PASSWORD CHANGED', 'MUST CHANGE');
        foreach ($rows as $r) {
            $method = $r['login_method'] ?? 'local';
            printf("%-5s %-24s %-9s %-22s %s\n",
                $r['id'],
                $r['username'],
                $method,
                $method === 'ldap' ? '-' : ($r['password_changed_at'] ?? 'never'),
                $r['must_change_password'] ? 'YES' : 'no'
            );
        }
        break;

    case 'ldap':
        if (!$username) {
            fwrite(STDERR, "Usage: php manage-user.php ldap <username>\n");
            exit(1);
        }

        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = :u");
        $stmt->execute([':u' => $username]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            // Drops any local password: leaving a usable hash behind would keep
            // a second way into the account.
            $stmt = $pdo->prepare(
                "UPDATE users SET login_method = 'ldap', password = NULL,
                                  must_change_password = 0, password_changed_at = NULL
                 WHERE id = :id"
            );
            $stmt->execute([':id' => $existing['id']]);
            echo "\n'$username' now authenticates against the directory. Any local password was removed.\n\n";
        } else {
            $stmt = $pdo->prepare(
                "INSERT INTO users (username, password, login_method, must_change_password)
                 VALUES (:u, NULL, 'ldap', 0)"
            );
            $stmt->execute([':u' => $username]);
            echo "\nCreated '$username' as a directory account. No password is stored here.\n\n";
        }
        break;

    case 'create':
    case 'reset':
        if (!$username) {
            fwrite(STDERR, "Usage: php manage-user.php $command <username> [password]\n");
            exit(1);
        }

        $generated = false;
        if ($password === null) {
            $password = generatePassword();
            $generated = true;
        } elseif (strlen($password) < MIN_PASSWORD_LENGTH) {
            fwrite(STDERR, "Password must be at least " . MIN_PASSWORD_LENGTH . " characters.\n");
            exit(1);
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);

        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = :u");
        $stmt->execute([':u' => $username]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($command === 'create' && $existing) {
            fwrite(STDERR, "User '$username' already exists. Use 'reset' to change the password.\n");
            exit(1);
        }
        if ($command === 'reset' && !$existing) {
            fwrite(STDERR, "User '$username' does not exist. Use 'create' first.\n");
            exit(1);
        }

        if ($existing) {
            $stmt = $pdo->prepare(
                "UPDATE users SET password = :p, login_method = 'local',
                                  must_change_password = 1, password_changed_at = NULL
                 WHERE id = :id"
            );
            $stmt->execute([':p' => $hash, ':id' => $existing['id']]);
        } else {
            $stmt = $pdo->prepare(
                "INSERT INTO users (username, password, login_method, must_change_password)
                 VALUES (:u, :p, 'local', 1)"
            );
            $stmt->execute([':u' => $username, ':p' => $hash]);
        }

        echo "\n========================================\n";
        echo "User:     $username\n";
        echo "Password: $password\n";
        echo "========================================\n";
        echo ($generated ? "This password was generated randomly and is shown only once.\n" : "");
        echo "The user must change it at first login.\n\n";
        break;

    case 'delete':
        if (!$username) {
            fwrite(STDERR, "Usage: php manage-user.php delete <username>\n");
            exit(1);
        }
        $stmt = $pdo->prepare("DELETE FROM users WHERE username = :u");
        $stmt->execute([':u' => $username]);
        echo $stmt->rowCount() > 0 ? "Deleted '$username'.\n" : "No user named '$username'.\n";
        break;
}
