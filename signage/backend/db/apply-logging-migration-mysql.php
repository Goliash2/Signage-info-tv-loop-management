<?php
// backend/db/apply-logging-migration-mysql.php
// Migration script for MySQL/MariaDB databases

echo "Applying logging system migration for MySQL/MariaDB...\n\n";

require_once __DIR__ . '/../lib/DatabaseConnector.php';

try {
    $dbConnector = new DatabaseConnector();
    $pdo = $dbConnector->getDbLink();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    echo "Creating activity_logs table...\n";
    
    // Create activity_logs table
    $pdo->exec("CREATE TABLE IF NOT EXISTS activity_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT DEFAULT NULL,
        action VARCHAR(50) NOT NULL,
        entity_type VARCHAR(50) DEFAULT NULL,
        entity_id INT DEFAULT NULL,
        details TEXT DEFAULT NULL,
        ip_address VARCHAR(45) DEFAULT NULL,
        user_agent TEXT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
        INDEX idx_user_id (user_id),
        INDEX idx_created_at (created_at),
        INDEX idx_action (action)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    
    echo "✓ activity_logs table created\n";
    
    echo "Creating login_attempts table...\n";
    
    // Create login_attempts table
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(255) NOT NULL,
        ip_address VARCHAR(45) NOT NULL,
        user_agent TEXT DEFAULT NULL,
        success TINYINT(1) DEFAULT 0,
        failure_reason VARCHAR(100) DEFAULT NULL,
        attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_ip_address (ip_address),
        INDEX idx_username (username),
        INDEX idx_attempted_at (attempted_at),
        INDEX idx_success (success),
        INDEX idx_ip_time (ip_address, attempted_at),
        INDEX idx_username_time (username, attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    
    echo "✓ login_attempts table created\n\n";
    
    echo "========================================\n";
    echo "✓ Migration completed successfully!\n";
    echo "========================================\n\n";
    echo "The logging system is now active.\n";
    echo "See backend/LOGGING.md for usage instructions.\n\n";
    
} catch (PDOException $e) {
    die("✗ Migration failed: " . $e->getMessage() . "\n");
}
