-- Migration: screen heartbeat.
--
-- The player already fetches its playlist once per loop, so recording when it
-- last did is enough to tell a dark screen from a running one. No extra
-- endpoint, no agent on the kiosk.
--
-- PREFER THE SCRIPT: php backend/db/apply-heartbeat-migration.php
-- This file is for applying SQL by hand. Guarded so a second run is a no-op.

SET @ddl := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'screens'
        AND COLUMN_NAME = 'last_seen_at') = 0,
    'ALTER TABLE `screens` ADD COLUMN `last_seen_at` datetime DEFAULT NULL AFTER `is_default`',
    'DO 0'
);
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Which machine answered, so a screen can be identified on the network.
SET @ddl := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'screens'
        AND COLUMN_NAME = 'last_seen_ip') = 0,
    'ALTER TABLE `screens` ADD COLUMN `last_seen_ip` varchar(45) DEFAULT NULL AFTER `last_seen_at`',
    'DO 0'
);
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;
