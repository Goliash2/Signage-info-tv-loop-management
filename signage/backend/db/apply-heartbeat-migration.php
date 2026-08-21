<?php
// backend/db/apply-heartbeat-migration.php
// Records when each screen last asked for its playlist, which is what the
// status dot in the admin is based on. Safe to run repeatedly.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script may only be run from the command line.\n");
}

echo "Applying heartbeat migration...\n\n";

require_once __DIR__ . '/../lib/DatabaseConnector.php';

try {
    $pdo = (new DatabaseConnector())->getDbLink();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('screens', $tables, true)) {
        fwrite(STDERR, "The screens table does not exist yet.\n");
        fwrite(STDERR, "Run: php backend/db/apply-screens-migration.php first.\n");
        exit(1);
    }

    $columns = [];
    foreach ($pdo->query("SHOW COLUMNS FROM screens")->fetchAll(PDO::FETCH_ASSOC) as $col) {
        $columns[] = $col['Field'];
    }

    $additions = [
        'last_seen_at' => "ALTER TABLE screens ADD COLUMN last_seen_at datetime DEFAULT NULL",
        'last_seen_ip' => "ALTER TABLE screens ADD COLUMN last_seen_ip varchar(45) DEFAULT NULL",
    ];

    foreach ($additions as $name => $sql) {
        if (in_array($name, $columns, true)) {
            echo "- $name already present, skipping\n";
            continue;
        }
        $pdo->exec($sql);
        echo "+ added column screens.$name\n";
    }

    echo "\nMigration completed.\n";
    echo "Screens report in when their player fetches a playlist; the status\n";
    echo "dot appears in the admin after the first loop.\n";

} catch (PDOException $e) {
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
