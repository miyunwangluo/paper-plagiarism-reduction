-- Fresh ThinkPHP installation schema; final-state schema, not an upgrade migration.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `cnki_aigc_users` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(32) NOT NULL,
  `email` VARCHAR(128) NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `balance` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `points_balance` INT UNSIGNED NOT NULL DEFAULT 0,
  `referral_code` VARCHAR(16) NULL,
  `inviter_id` BIGINT UNSIGNED NULL,
  `status` ENUM('active','disabled') NOT NULL DEFAULT 'active',
  `total_spent` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `total_calls` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_users_username` (`username`),
  UNIQUE KEY `uk_cnki_aigc_users_email` (`email`),
  UNIQUE KEY `uk_cnki_aigc_users_referral_code` (`referral_code`),
  KEY `idx_cnki_aigc_users_inviter` (`inviter_id`),
  CONSTRAINT `fk_cnki_aigc_users_inviter` FOREIGN KEY (`inviter_id`) REFERENCES `cnki_aigc_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_access_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `last_used_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_access_tokens_hash` (`token_hash`),
  KEY `idx_cnki_aigc_access_tokens_user` (`user_id`),
  CONSTRAINT `fk_cnki_aigc_access_tokens_user` FOREIGN KEY (`user_id`) REFERENCES `cnki_aigc_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_api_keys` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(64) NOT NULL,
  `key_hash` CHAR(64) NOT NULL,
  `key_prefix` VARCHAR(24) NOT NULL,
  `status` ENUM('active','disabled','revoked') NOT NULL DEFAULT 'active',
  `expires_at` DATETIME NULL,
  `last_used_at` DATETIME NULL,
  `total_calls` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_api_keys_hash` (`key_hash`),
  KEY `idx_cnki_aigc_api_keys_user_status` (`user_id`,`status`),
  CONSTRAINT `fk_cnki_aigc_api_keys_user` FOREIGN KEY (`user_id`) REFERENCES `cnki_aigc_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_api_prices` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `endpoint` VARCHAR(128) NOT NULL,
  `service_code` VARCHAR(32) NOT NULL,
  `unit_name` VARCHAR(32) NOT NULL DEFAULT '1000_chars',
  `unit_price` DECIMAL(12,4) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_api_prices_endpoint` (`endpoint`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_api_usage_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `api_key_id` BIGINT UNSIGNED NULL,
  `request_id` VARCHAR(128) NOT NULL,
  `endpoint` VARCHAR(128) NOT NULL,
  `service_code` VARCHAR(32) NOT NULL DEFAULT 'aigc_check',
  `request_hash` CHAR(64) NOT NULL,
  `status` ENUM('processing','completed','failed') NOT NULL DEFAULT 'processing',
  `upstream_task_id` VARCHAR(64) NULL,
  `units` INT UNSIGNED NOT NULL DEFAULT 1,
  `amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `balance_before` DECIMAL(12,2) NOT NULL,
  `balance_after` DECIMAL(12,2) NOT NULL,
  `http_status` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `duration_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `error_message` VARCHAR(500) NULL,
  `response_json` LONGTEXT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_usage_user_request` (`user_id`,`request_id`),
  KEY `idx_cnki_aigc_usage_key` (`api_key_id`,`created_at`),
  KEY `idx_cnki_aigc_usage_endpoint` (`endpoint`),
  CONSTRAINT `fk_cnki_aigc_usage_user` FOREIGN KEY (`user_id`) REFERENCES `cnki_aigc_users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cnki_aigc_usage_key` FOREIGN KEY (`api_key_id`) REFERENCES `cnki_aigc_api_keys` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_wallet_ledgers` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `usage_log_id` BIGINT UNSIGNED NULL,
  `source_key` VARCHAR(192) NOT NULL,
  `amount_delta` DECIMAL(12,2) NOT NULL,
  `balance_before` DECIMAL(12,2) NOT NULL,
  `balance_after` DECIMAL(12,2) NOT NULL,
  `reason` VARCHAR(255) NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_wallet_source` (`source_key`),
  KEY `idx_cnki_aigc_wallet_user_created` (`user_id`,`created_at`),
  CONSTRAINT `fk_cnki_aigc_wallet_user` FOREIGN KEY (`user_id`) REFERENCES `cnki_aigc_users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cnki_aigc_wallet_usage` FOREIGN KEY (`usage_log_id`) REFERENCES `cnki_aigc_api_usage_logs` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_recharge_packages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(64) NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `bonus_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order` INT NOT NULL DEFAULT 10,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_recharge_package_name` (`name`),
  KEY `idx_cnki_aigc_recharge_packages_active_sort` (`is_active`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_recharge_orders` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_no` VARCHAR(64) NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `package_id` BIGINT UNSIGNED NOT NULL,
  `request_id` VARCHAR(128) NOT NULL,
  `payment_request_hash` CHAR(64) NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `credited_amount` DECIMAL(12,2) NOT NULL,
  `status` ENUM('pending','completed','cancelled','failed','expired','refunded') NOT NULL DEFAULT 'pending',
  `pay_method` VARCHAR(24) NOT NULL DEFAULT 'none',
  `provider` VARCHAR(16) NULL,
  `payment_scene` VARCHAR(16) NULL,
  `provider_trade_no` VARCHAR(128) NULL,
  `payment_url` TEXT NULL,
  `payment_qr_data` TEXT NULL,
  `expires_at` DATETIME NULL,
  `credited_at` DATETIME NULL,
  `paid_at` DATETIME NULL,
  `refunded_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_recharge_order_no` (`order_no`),
  UNIQUE KEY `uk_cnki_aigc_recharge_user_request` (`user_id`,`request_id`),
  UNIQUE KEY `uk_cnki_aigc_recharge_provider_trade` (`provider`,`provider_trade_no`),
  KEY `idx_cnki_aigc_recharge_status_expire` (`status`,`expires_at`),
  KEY `idx_cnki_aigc_recharge_user_created` (`user_id`,`created_at`),
  CONSTRAINT `fk_cnki_aigc_recharge_user` FOREIGN KEY (`user_id`) REFERENCES `cnki_aigc_users` (`id`),
  CONSTRAINT `fk_cnki_aigc_recharge_package` FOREIGN KEY (`package_id`) REFERENCES `cnki_aigc_recharge_packages` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_referrals` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `inviter_id` BIGINT UNSIGNED NOT NULL,
  `invitee_id` BIGINT UNSIGNED NOT NULL,
  `qualifying_recharge_order_id` BIGINT UNSIGNED NULL,
  `rewarded_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_referral_invitee` (`invitee_id`),
  UNIQUE KEY `uk_cnki_aigc_referral_recharge` (`qualifying_recharge_order_id`),
  KEY `idx_cnki_aigc_referral_inviter_created` (`inviter_id`,`created_at`),
  CONSTRAINT `fk_cnki_aigc_referral_inviter` FOREIGN KEY (`inviter_id`) REFERENCES `cnki_aigc_users` (`id`),
  CONSTRAINT `fk_cnki_aigc_referral_invitee` FOREIGN KEY (`invitee_id`) REFERENCES `cnki_aigc_users` (`id`),
  CONSTRAINT `fk_cnki_aigc_referral_recharge` FOREIGN KEY (`qualifying_recharge_order_id`) REFERENCES `cnki_aigc_recharge_orders` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_marketing_config` (
  `id` TINYINT UNSIGNED NOT NULL,
  `referral_enabled` TINYINT(1) NOT NULL DEFAULT 1,
  `inviter_points` INT UNSIGNED NOT NULL DEFAULT 100,
  `invitee_points` INT UNSIGNED NOT NULL DEFAULT 50,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_points_ledgers` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `referral_id` BIGINT UNSIGNED NULL,
  `source_key` VARCHAR(128) NOT NULL,
  `points_delta` INT NOT NULL,
  `reason` VARCHAR(64) NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_points_source` (`source_key`),
  KEY `idx_cnki_aigc_points_user_created` (`user_id`,`created_at`),
  CONSTRAINT `fk_cnki_aigc_points_user` FOREIGN KEY (`user_id`) REFERENCES `cnki_aigc_users` (`id`),
  CONSTRAINT `fk_cnki_aigc_points_referral` FOREIGN KEY (`referral_id`) REFERENCES `cnki_aigc_referrals` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `cnki_aigc_payment_provider_configs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `provider` VARCHAR(16) NOT NULL,
  `enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `sandbox` TINYINT(1) NOT NULL DEFAULT 1,
  `config_ciphertext` LONGBLOB NULL,
  `config_nonce` VARBINARY(32) NULL,
  `config_tag` VARBINARY(32) NULL,
  `public_config_json` JSON NULL,
  `updated_by_admin_id` BIGINT UNSIGNED NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_payment_provider` (`provider`),
  CONSTRAINT `ck_cnki_aigc_payment_provider` CHECK (`provider` IN ('alipay','wechat')),
  CONSTRAINT `fk_cnki_aigc_payment_provider_admin` FOREIGN KEY (`updated_by_admin_id`) REFERENCES `cnki_aigc_admins` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_payment_events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `provider` VARCHAR(16) NOT NULL,
  `event_id` VARCHAR(128) NOT NULL,
  `order_no` VARCHAR(64) NULL,
  `event_type` VARCHAR(64) NOT NULL,
  `verify_status` ENUM('verified','rejected','error') NOT NULL,
  `process_status` ENUM('received','processed','duplicate','rejected','error') NOT NULL,
  `amount_minor` BIGINT NULL,
  `payload_hash` CHAR(64) NOT NULL,
  `safe_message` VARCHAR(500) NULL,
  `created_at` DATETIME NOT NULL,
  `processed_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_payment_event` (`provider`,`event_id`),
  KEY `idx_cnki_aigc_payment_event_order` (`order_no`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cnki_aigc_installations` (
  `id` TINYINT UNSIGNED NOT NULL,
  `schema_version` SMALLINT UNSIGNED NOT NULL,
  `installed_by_admin_id` BIGINT UNSIGNED NOT NULL,
  `installed_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_cnki_aigc_install_admin` FOREIGN KEY (`installed_by_admin_id`) REFERENCES `cnki_aigc_admins` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
