-- Shared development defaults only; production Admin/user accounts are provisioned by command and environment settings.
INSERT INTO `cnki_aigc_api_prices`
  (`endpoint`, `service_code`, `unit_name`, `unit_price`, `is_active`, `created_at`, `updated_at`)
VALUES
  ('/api/v1/aigc/check', 'aigc_check', '1000_chars', 0.50, 1, NOW(), NOW()),
  ('/api/v1/aigc/reduce', 'reduce_aigc', '1000_chars', 0.80, 1, NOW(), NOW()),
  ('/api/v1/paper/rewrite', 'reduce_plag', '1000_chars', 0.80, 1, NOW(), NOW())
ON DUPLICATE KEY UPDATE `service_code` = VALUES(`service_code`), `unit_name` = VALUES(`unit_name`), `unit_price` = VALUES(`unit_price`), `is_active` = VALUES(`is_active`), `updated_at` = NOW();

INSERT INTO `cnki_aigc_recharge_packages`
  (`name`, `amount`, `bonus_amount`, `is_active`, `sort_order`, `created_at`, `updated_at`)
VALUES
  ('体验充值', 10.00, 0.00, 1, 10, NOW(), NOW()),
  ('标准充值', 50.00, 0.00, 1, 20, NOW(), NOW()),
  ('进阶充值', 100.00, 10.00, 1, 30, NOW(), NOW())
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `bonus_amount` = VALUES(`bonus_amount`), `is_active` = VALUES(`is_active`), `sort_order` = VALUES(`sort_order`), `updated_at` = NOW();

INSERT INTO `cnki_aigc_marketing_config` (`id`, `referral_enabled`, `inviter_points`, `invitee_points`, `updated_at`)
VALUES (1, 1, 100, 50, NOW())
ON DUPLICATE KEY UPDATE `id` = VALUES(`id`);
