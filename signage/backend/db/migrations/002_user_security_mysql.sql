-- Migration: user account hardening (MySQL/MariaDB)
-- Adds forced-password-change support so no account can keep a default password.
--
-- PREFER THE SCRIPT: php backend/db/apply-auth-migration.php
-- It covers this migration and 003 together, reports what it did, and is
-- easier to read. This file is for applying SQL by hand (phpMyAdmin), and is
-- guarded so a second run is a no-op.

SET @ddl := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
        AND COLUMN_NAME = 'must_change_password') = 0,
    'ALTER TABLE `users` ADD COLUMN `must_change_password` TINYINT(1) NOT NULL DEFAULT 0 AFTER `password`',
    'DO 0'
);
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
        AND COLUMN_NAME = 'password_changed_at') = 0,
    'ALTER TABLE `users` ADD COLUMN `password_changed_at` DATETIME DEFAULT NULL AFTER `must_change_password`',
    'DO 0'
);
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
        AND COLUMN_NAME = 'created_at') = 0,
    'ALTER TABLE `users` ADD COLUMN `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP AFTER `password_changed_at`',
    'DO 0'
);
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Any account still carrying a pre-migration password must rotate it on next
-- login. Re-running this is harmless: an account that has since changed its
-- password has a non-NULL password_changed_at and is left alone.
UPDATE `users` SET `must_change_password` = 1 WHERE `password_changed_at` IS NULL;
