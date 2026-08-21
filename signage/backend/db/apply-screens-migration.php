<?php
// backend/db/apply-screens-migration.php
// Adds the screens table and attaches existing content to a default screen.
// Safe to run repeatedly.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script may only be run from the command line.\n");
}

echo "Applying screens migration...\n\n";

require_once __DIR__ . '/../lib/DatabaseConnector.php';

try {
    $pdo = (new DatabaseConnector())->getDbLink();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);

    if (!in_array('screens', $tables, true)) {
        $pdo->exec(
            "CREATE TABLE `screens` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `slug` varchar(64) NOT NULL,
                `name` varchar(255) NOT NULL,
                `location` varchar(255) DEFAULT NULL,
                `enabled` tinyint(1) NOT NULL DEFAULT 1,
                `is_default` tinyint(1) NOT NULL DEFAULT 0,
                `created_at` timestamp NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                UNIQUE KEY `slug` (`slug`),
                KEY `idx_default` (`is_default`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        echo "+ created table screens\n";
    } else {
        echo "- table screens already present, skipping\n";
    }

    $screenCount = (int)$pdo->query("SELECT COUNT(*) FROM screens")->fetchColumn();
    if ($screenCount === 0) {
        // The installation has been running one screen all along; name it so
        // the existing content has somewhere to belong.
        $stmt = $pdo->prepare(
            "INSERT INTO screens (slug, name, enabled, is_default) VALUES (:s, :n, 1, 1)"
        );
        $stmt->execute([':s' => 'hlavni', ':n' => 'Hlavní obrazovka']);
        echo "+ created the default screen 'hlavni'\n";
    } else {
        echo "- {$screenCount} screen(s) already defined, skipping\n";
    }

    $defaultId = (int)$pdo->query(
        "SELECT id FROM screens WHERE is_default = 1 ORDER BY id LIMIT 1"
    )->fetchColumn();

    if (!$defaultId) {
        // Somebody cleared the flag. Without a default, /tv/ has nowhere to go.
        $defaultId = (int)$pdo->query("SELECT id FROM screens ORDER BY id LIMIT 1")->fetchColumn();
        if ($defaultId) {
            $pdo->exec("UPDATE screens SET is_default = 1 WHERE id = {$defaultId}");
            echo "+ no default screen was set; marked screen #{$defaultId}\n";
        }
    }

    $columns = [];
    foreach ($pdo->query("SHOW COLUMNS FROM items")->fetchAll(PDO::FETCH_ASSOC) as $col) {
        $columns[] = $col['Field'];
    }

    if (!in_array('screen_id', $columns, true)) {
        $pdo->exec("ALTER TABLE items ADD COLUMN screen_id int(11) NULL DEFAULT NULL AFTER id");
        echo "+ added column items.screen_id\n";
    } else {
        echo "- items.screen_id already present, skipping\n";
    }

    $orphans = $pdo->prepare("UPDATE items SET screen_id = :id WHERE screen_id IS NULL");
    $orphans->execute([':id' => $defaultId]);
    $moved = $orphans->rowCount();
    echo $moved > 0
        ? "+ attached {$moved} existing item(s) to the default screen\n"
        : "- no unattached items\n";

    // Added after the backfill: the constraint would reject the NULLs.
    $constraints = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.table_constraints
         WHERE table_schema = DATABASE() AND table_name = 'items'
           AND constraint_name = 'fk_items_screen'"
    )->fetchColumn();

    if (!$constraints) {
        try {
            $pdo->exec(
                "ALTER TABLE items ADD CONSTRAINT fk_items_screen
                 FOREIGN KEY (screen_id) REFERENCES screens (id) ON DELETE CASCADE"
            );
            echo "+ added foreign key items.screen_id -> screens.id\n";
        } catch (PDOException $e) {
            // Not fatal: the application never relies on the cascade, it only
            // makes deleting a screen tidy up after itself.
            echo "! could not add the foreign key: " . $e->getMessage() . "\n";
        }
    } else {
        echo "- foreign key already present, skipping\n";
    }

    echo "\nMigration completed.\n";
    echo "Screens are managed at /admin/screens.php; the player is at /tv/<slug>.\n";

} catch (PDOException $e) {
    fwrite(STDERR, "Migration failed: " . $e->getMessage() . "\n");
    exit(1);
}
