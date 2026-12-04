-- 1.2.1

ALTER TABLE `mobile_device` ADD COLUMN IF NOT EXISTS `parameters` text NULL DEFAULT NULL AFTER `policy`;
