-- backend/db/schema.sql
-- Full schema for a fresh MySQL/MariaDB install.
--
-- No user account is created here on purpose. After importing this file, run:
--     php backend/db/manage-user.php create <username>
-- which generates a strong password, prints it once, and flags the account so
-- the password must be changed at first login.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Screens. Each one is a physical display; its slug is the URL segment the
-- kiosk browser is pointed at, /tv/<slug>. The row flagged is_default is what
-- /tv/ resolves to.
CREATE TABLE IF NOT EXISTS `screens` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `slug` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `location` varchar(255) DEFAULT NULL,
  -- A disabled screen serves an empty playlist rather than an error, so the
  -- kiosk shows the "nothing scheduled" placeholder.
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  -- When this screen's player last asked for its playlist, and from where.
  -- The admin turns this into a running / stale / dark indicator.
  `last_seen_at` datetime DEFAULT NULL,
  `last_seen_ip` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`),
  KEY `idx_default` (`is_default`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A fresh install gets one screen so there is somewhere to upload to.
INSERT INTO `screens` (`slug`, `name`, `enabled`, `is_default`)
SELECT 'main', 'Main screen', 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `screens`);

-- Playlist items. Each belongs to exactly one screen.
CREATE TABLE IF NOT EXISTS `items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `screen_id` int(11) DEFAULT NULL,
  `title` varchar(255) NOT NULL,
  `type` varchar(50) NOT NULL,
  `filename` varchar(255) NOT NULL,
  `duration_seconds` int(11) DEFAULT NULL,
  `transition` varchar(50) DEFAULT 'fade',
  `start_at` datetime DEFAULT NULL,
  `end_at` datetime DEFAULT NULL,
  `unlimited` tinyint(1) DEFAULT 0,
  `ordering` int(11) DEFAULT 0,
  `published` tinyint(1) DEFAULT 0,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_playlist` (`screen_id`, `published`, `ordering`),
  CONSTRAINT `fk_items_screen`
      FOREIGN KEY (`screen_id`) REFERENCES `screens` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Admin users.
-- login_method: 'local' verifies `password`, 'ldap' binds against the directory
-- (directory accounts keep no local password, hence the nullable column).
CREATE TABLE IF NOT EXISTS `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(255) NOT NULL,
  `password` varchar(255) DEFAULT NULL,
  `login_method` varchar(10) NOT NULL DEFAULT 'local',
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `password_changed_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Activity log
CREATE TABLE IF NOT EXISTS `activity_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `action` varchar(50) NOT NULL,
  `entity_type` varchar(50) DEFAULT NULL,
  `entity_id` int(11) DEFAULT NULL,
  `details` text DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_action` (`action`),
  CONSTRAINT `fk_activity_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Login attempts (used for rate limiting)
CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(255) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `user_agent` text DEFAULT NULL,
  `success` tinyint(1) DEFAULT 0,
  `failure_reason` varchar(100) DEFAULT NULL,
  `attempted_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_ip_time` (`ip_address`, `attempted_at`),
  KEY `idx_username_time` (`username`, `attempted_at`),
  KEY `idx_success` (`success`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS = 1;
