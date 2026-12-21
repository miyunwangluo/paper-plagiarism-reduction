-- Real Alipay / WeChat Pay recharge support. Back up before applying; run once.
ALTER TABLE `cnki_aigc_recharge_orders`
  MODIFY COLUMN `status` ENUM('pending','completed','cancelled','failed','expired','refunded') NOT NULL DEFAULT 'pending',
  ADD COLUMN `payment_request_hash` CHAR(64) NULL AFTER `request_id`,
  ADD COLUMN `provider` VARCHAR(16) NULL AFTER `pay_method`,
  ADD COLUMN `payment_scene` VARCHAR(16) NULL AFTER `provider`,
  ADD COLUMN `provider_trade_no` VARCHAR(128) NULL AFTER `payment_scene`,
  ADD COLUMN `payment_url` TEXT NULL AFTER `provider_trade_no`,
  ADD COLUMN `payment_qr_data` TEXT NULL AFTER `payment_url`,
  ADD COLUMN `expires_at` DATETIME NULL AFTER `payment_qr_data`,
  ADD COLUMN `paid_at` DATETIME NULL AFTER `credited_at`,
  ADD COLUMN `refunded_at` DATETIME NULL AFTER `paid_at`,
  ADD UNIQUE KEY `uk_cnki_aigc_recharge_provider_trade` (`provider`,`provider_trade_no`),
  ADD KEY `idx_cnki_aigc_recharge_status_expire` (`status`,`expires_at`);

UPDATE `cnki_aigc_recharge_orders` SET `status`='completed', `paid_at`=COALESCE(`credited_at`,`updated_at`) WHERE `status`='completed' AND `pay_method`='mock';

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
