-- 1.1.12

ALTER TABLE `mobile_device_group_managed_app` ADD COLUMN IF NOT EXISTS `delegated_scopes` text DEFAULT NULL AFTER `config`;
