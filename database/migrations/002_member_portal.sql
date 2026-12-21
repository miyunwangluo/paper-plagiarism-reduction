-- Upgrade an existing gateway database to the full member portal schema.
-- Take a backup and run once before restarting the updated application.

ALTER TABLE `cnki_aigc_users`
  ADD COLUMN `email` VARCHAR(128) NULL AFTER `username`,
  ADD COLUMN `points_balance` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `balance`,
  ADD COLUMN `referral_code` VARCHAR(16) NULL AFTER `points_balance`,
  ADD COLUMN `inviter_id` BIGINT UNSIGNED NULL AFTER `referral_code`,
  ADD UNIQUE KEY `uk_cnki_aigc_users_email` (`email`),
  ADD UNIQUE KEY `uk_cnki_aigc_users_referral_code` (`referral_code`),
  ADD KEY `idx_cnki_aigc_users_inviter` (`inviter_id`),
  ADD CONSTRAINT `fk_cnki_aigc_users_inviter` FOREIGN KEY (`inviter_id`) REFERENCES `cnki_aigc_users` (`id`) ON DELETE SET NULL;

ALTER TABLE `cnki_aigc_api_prices`
  ADD COLUMN `service_code` VARCHAR(32) NOT NULL DEFAULT 'aigc_check' AFTER `endpoint`;

UPDATE `cnki_aigc_api_prices` SET `service_code`='aigc_check' WHERE `endpoint`='/api/v1/aigc/check';

ALTER TABLE `cnki_aigc_api_usage_logs`
  DROP FOREIGN KEY `fk_cnki_aigc_usage_key`,
  DROP INDEX `uk_cnki_aigc_usage_key_request`;

ALTER TABLE `cnki_aigc_api_usage_logs`
  MODIFY COLUMN `api_key_id` BIGINT UNSIGNED NULL,
  MODIFY COLUMN `error_message` VARCHAR(500) NULL,
  ADD COLUMN `service_code` VARCHAR(32) NOT NULL DEFAULT 'aigc_check' AFTER `endpoint`,
  ADD COLUMN `request_hash` CHAR(64) NOT NULL DEFAULT '' AFTER `service_code`,
  ADD COLUMN `status` ENUM('processing','completed','failed') NOT NULL DEFAULT 'completed' AFTER `request_hash`,
  ADD COLUMN `upstream_task_id` VARCHAR(64) NULL AFTER `status`,
  ADD COLUMN `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`,
  ADD UNIQUE KEY `uk_cnki_aigc_usage_user_request` (`user_id`,`request_id`),
  ADD KEY `idx_cnki_aigc_usage_key` (`api_key_id`,`created_at`);

ALTER TABLE `cnki_aigc_api_usage_logs`
  ADD CONSTRAINT `fk_cnki_aigc_usage_key` FOREIGN KEY (`api_key_id`) REFERENCES `cnki_aigc_api_keys` (`id`) ON DELETE SET NULL;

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
  `amount` DECIMAL(12,2) NOT NULL,
  `credited_amount` DECIMAL(12,2) NOT NULL,
  `status` ENUM('pending','completed','cancelled') NOT NULL DEFAULT 'pending',
  `pay_method` VARCHAR(24) NOT NULL DEFAULT 'mock',
  `credited_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnki_aigc_recharge_order_no` (`order_no`),
  UNIQUE KEY `uk_cnki_aigc_recharge_user_request` (`user_id`,`request_id`),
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

INSERT INTO `cnki_aigc_api_prices` (`endpoint`,`service_code`,`unit_name`,`unit_price`,`is_active`,`created_at`,`updated_at`) VALUES
  ('/api/v1/aigc/reduce','reduce_aigc','1000_chars',0.80,1,NOW(),NOW()),
  ('/api/v1/paper/rewrite','reduce_plag','1000_chars',0.80,1,NOW(),NOW())
ON DUPLICATE KEY UPDATE `service_code`=VALUES(`service_code`),`unit_name`=VALUES(`unit_name`),`updated_at`=NOW();

INSERT INTO `cnki_aigc_recharge_packages` (`name`,`amount`,`bonus_amount`,`is_active`,`sort_order`,`created_at`,`updated_at`) VALUES
  ('体验充值',10.00,0.00,1,10,NOW(),NOW()),
  ('标准充值',50.00,0.00,1,20,NOW(),NOW()),
  ('进阶充值',100.00,10.00,1,30,NOW(),NOW());

INSERT INTO `cnki_aigc_marketing_config` (`id`,`referral_enabled`,`inviter_points`,`invitee_points`,`updated_at`) VALUES (1,1,100,50,NOW())
ON DUPLICATE KEY UPDATE `id`=VALUES(`id`);
