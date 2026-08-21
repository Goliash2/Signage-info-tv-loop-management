-- Migration: multiple screens.
--
-- Each item belongs to exactly one screen. The player asks for a screen by its
-- slug, which is also the URL segment the kiosk is pointed at: /tv/<slug>.
--
-- PREFER THE SCRIPT: php backend/db/apply-screens-migration.php
-- It reports what it did and is easier to read than the guards below. This
-- file exists for installations where SQL is applied by hand (phpMyAdmin).
--
-- Every statement here is guarded so a second run is a no-op. MySQL has no
-- "ALTER TABLE ... ADD COLUMN IF NOT EXISTS" (MariaDB does, but relying on it
-- would break on MySQL), hence the information_schema checks.

CREATE TABLE IF NOT EXISTS `screens` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  -- URL segment. Lowercase letters, digits and dashes only.
  `slug` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `location` varchar(255) DEFAULT NULL,
  -- A disabled screen serves an empty playlist rather than 404, so a kiosk
  -- pointed at it shows the "nothing scheduled" placeholder instead of an error.
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  -- The screen /tv/ resolves to. Exactly one row should carry this.
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`),
  KEY `idx_default` (`is_default`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Every existing installation has exactly one screen; give it a home.
INSERT INTO `screens` (`slug`, `name`, `location`, `enabled`, `is_default`)
SELECT 'hlavni', 'Hlavní obrazovka', NULL, 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `screens`);

-- items.screen_id
SET @ddl := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items'
        AND COLUMN_NAME = 'screen_id') = 0,
    'ALTER TABLE `items` ADD COLUMN `screen_id` int(11) NULL DEFAULT NULL AFTER `id`',
    'DO 0'
);
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Existing content belongs to the screen that was already running.
UPDATE `items`
SET `screen_id` = (SELECT `id` FROM `screens` WHERE `is_default` = 1 ORDER BY `id` LIMIT 1)
WHERE `screen_id` IS NULL;

-- Foreign key. Added after the backfill, or it would reject the NULLs.
SET @ddl := IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items'
        AND CONSTRAINT_NAME = 'fk_items_screen') = 0,
    'ALTER TABLE `items` ADD CONSTRAINT `fk_items_screen`
         FOREIGN KEY (`screen_id`) REFERENCES `screens` (`id`) ON DELETE CASCADE',
    'DO 0'
);
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- The playlist query filters by screen and orders within it, so the old
-- two-column index is replaced by one that leads with screen_id.
SET @ddl := IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items'
        AND INDEX_NAME = 'idx_playlist' AND SEQ_IN_INDEX = 1
        AND COLUMN_NAME = 'screen_id') = 0
    AND (SELECT COUNT(*) FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items'
            AND INDEX_NAME = 'idx_playlist') > 0,
    'ALTER TABLE `items` DROP INDEX `idx_playlist`',
    'DO 0'
);
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items'
        AND INDEX_NAME = 'idx_playlist') = 0,
    'ALTER TABLE `items` ADD KEY `idx_playlist` (`screen_id`, `published`, `ordering`)',
    'DO 0'
);
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;
