<?php
// backend/db/apply-auth-migration.php
// Brings the users table up to date: forced-password-change columns plus the
// login_method column that selects local or directory authentication.
// Safe to run repeatedly.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script may only be run from the command line.\n");
}

echo "Applying authentication migration...\n\n";

require_once __DIR__ . '/../lib/DatabaseConnector.php';

try {
    $pdo = (new DatabaseConnector())->getDbLink();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $existing = [];
    foreach ($pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_ASSOC) as $col) {
        $existing[] = $col['Field'];
    }

    $columns = [
        'must_change_password' => "ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0",
        'password_changed_at'  => "ALTER TABLE users ADD COLUMN password_changed_at DATETIME DEFAULT NULL",
        'created_at'           => "ALTER TABLE users ADD COLUMN created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP",
        'login_method'         => "ALTER TABLE users ADD COLUMN login_method VARCHAR(10) NOT NULL DEFAULT 'local'",
    ];

    foreach ($columns as $name => $sql) {
        if (in_array($name, $existing, true)) {
            echo "- $name already present, skipping\n";
            continue;
        }
        $pdo->exec($sql);
        echo "+ added column $name\n";
    }

    // Directory accounts hold no local password, so the column must accept NULL.
    $pdo->exec("ALTER TABLE users MODIFY password VARCHAR(255) NULL");
    echo "+ password column now accepts NULL (directory accounts have none)\n";

    // Only meaningful for accounts that actually have a local password.
    $affected = $pdo->exec(
        "UPDATE users SET must_change_password = 1
         WHERE password_changed_at IS NULL AND login_method = 'local'"
    );
    echo "\n$affected local account(s) flagged for a forced password change.\n";

    echo "\nMigration completed.\n";

} catch (PDOException $e) {
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
