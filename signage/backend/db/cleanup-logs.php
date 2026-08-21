<?php
// backend/db/cleanup-logs.php
// Cron script to clean up old log entries
// Run this periodically (e.g., daily) to keep database size manageable

require_once __DIR__ . '/../lib/DatabaseConnector.php';
require_once __DIR__ . '/../lib/logger.php';

try {
    $dbConnector = new DatabaseConnector();
    $pdo = $dbConnector->getDbLink();
} catch (Exception $e) {
    die("Database connection failed: " . $e->getMessage() . "\n");
}

$daysToKeep = $argv[1] ?? 90; // Default: keep 90 days of logs

echo "Cleaning up logs older than {$daysToKeep} days...\n";

$result = cleanupOldLogs($daysToKeep);

echo "✓ Deleted {$result['activity_logs']} activity log entries\n";
echo "✓ Deleted {$result['login_attempts']} login attempt entries\n";
echo "✓ Cleanup completed successfully!\n";
