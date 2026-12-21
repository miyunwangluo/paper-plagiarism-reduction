-- Add independent Admin, sign-in, prepaid card, upstream settings and audit schema.
-- New database: run 001 then 003. Existing member-portal database: run 002 then 003.

-- Existing member-portal schema already has recharge idempotency fields.
CREATE TABLE IF NOT EXISTS `cnki_aigc_admins` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(64) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `status` ENUM('active','disabled') NOT NULL DEFAULT 'active',
  `last_login_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_admin_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_admin_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id` BIGINT UNSIGNED NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_admin_token_hash` (`token_hash`),
  KEY `idx_cnki_aigc_admin_token_admin` (`admin_id`),
  CONSTRAINT `fk_cnki_aigc_admin_token_admin` FOREIGN KEY (`admin_id`) REFERENCES `cnki_aigc_admins` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_admin_audit_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `admin_id` BIGINT UNSIGNED NOT NULL,
  `action` VARCHAR(64) NOT NULL,
  `target_type` VARCHAR(64) NOT NULL,
  `target_id` VARCHAR(64) NULL,
  `summary` VARCHAR(500) NOT NULL,
  `ip_address` VARCHAR(64) NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cnki_aigc_admin_audit_admin_created` (`admin_id`,`created_at`),
  KEY `idx_cnki_aigc_admin_audit_target` (`target_type`,`target_id`),
  CONSTRAINT `fk_cnki_aigc_admin_audit_admin` FOREIGN KEY (`admin_id`) REFERENCES `cnki_aigc_admins` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_gateway_settings` (
  `id` TINYINT UNSIGNED NOT NULL,
  `upstream_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `upstream_base_url` VARCHAR(255) NOT NULL,
  `upstream_timeout` INT UNSIGNED NOT NULL DEFAULT 120,
  `updated_by_admin_id` BIGINT UNSIGNED NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_cnki_aigc_gateway_admin` FOREIGN KEY (`updated_by_admin_id`) REFERENCES `cnki_aigc_admins` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_signin_configs` (
  `id` TINYINT UNSIGNED NOT NULL,
  `enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `daily_points` INT UNSIGNED NOT NULL DEFAULT 10,
  `streak_days` INT UNSIGNED NOT NULL DEFAULT 7,
  `streak_bonus_points` INT UNSIGNED NOT NULL DEFAULT 30,
  `updated_by_admin_id` BIGINT UNSIGNED NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_cnki_aigc_signin_admin` FOREIGN KEY (`updated_by_admin_id`) REFERENCES `cnki_aigc_admins` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_signins` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `sign_date` DATE NOT NULL,
  `streak_days` INT UNSIGNED NOT NULL DEFAULT 1,
  `points_awarded` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_signin_user_date` (`user_id`,`sign_date`),
  KEY `idx_cnki_aigc_signin_date` (`sign_date`),
  CONSTRAINT `fk_cnki_aigc_signin_user` FOREIGN KEY (`user_id`) REFERENCES `cnki_aigc_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_cards` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `batch_no` VARCHAR(64) NOT NULL,
  `code_hash` CHAR(64) NOT NULL,
  `code_prefix` VARCHAR(24) NOT NULL,
  `face_value` DECIMAL(12,2) NOT NULL,
  `status` ENUM('unused','used','void','expired') NOT NULL DEFAULT 'unused',
  `expires_at` DATETIME NULL,
  `used_by_user_id` BIGINT UNSIGNED NULL,
  `used_at` DATETIME NULL,
  `created_by_admin_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_card_hash` (`code_hash`),
  KEY `idx_cnki_aigc_card_batch_status` (`batch_no`,`status`),
  KEY `idx_cnki_aigc_card_used_user` (`used_by_user_id`),
  CONSTRAINT `fk_cnki_aigc_card_user` FOREIGN KEY (`used_by_user_id`) REFERENCES `cnki_aigc_users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cnki_aigc_card_admin` FOREIGN KEY (`created_by_admin_id`) REFERENCES `cnki_aigc_admins` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `cnki_aigc_gateway_settings` (`id`,`upstream_enabled`,`upstream_base_url`,`upstream_timeout`,`updated_at`)
VALUES (1,0,'https://xueshu.51hots.com',120,NOW())
ON DUPLICATE KEY UPDATE `id`=VALUES(`id`);
INSERT INTO `cnki_aigc_signin_configs` (`id`,`enabled`,`daily_points`,`streak_days`,`streak_bonus_points`,`updated_at`)
VALUES (1,1,10,7,30,NOW())
ON DUPLICATE KEY UPDATE `id`=VALUES(`id`);
