-- Migration: per-account authentication method.
-- 'local' verifies the stored password hash, 'ldap' binds against the directory.
--
-- PREFER THE SCRIPT: php backend/db/apply-auth-migration.php
-- It covers 002 and this one together. This file is for applying SQL by hand,
-- and is guarded so a second run is a no-op.

SET @ddl := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
        AND COLUMN_NAME = 'login_method') = 0,
    'ALTER TABLE `users` ADD COLUMN `login_method` VARCHAR(10) NOT NULL DEFAULT ''local'' AFTER `password`',
    'DO 0'
);
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Directory accounts have no local password, so the column must accept NULL.
-- MODIFY is naturally idempotent - applying the same definition twice is a
-- no-op - but it is guarded anyway to avoid a needless table rebuild.
SET @ddl := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
        AND COLUMN_NAME = 'password' AND IS_NULLABLE = 'NO') > 0,
    'ALTER TABLE `users` MODIFY `password` VARCHAR(255) NULL',
    'DO 0'
);
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;
