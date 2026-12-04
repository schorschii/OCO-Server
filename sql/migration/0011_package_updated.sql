-- 1.2.1

ALTER TABLE `package` CHANGE COLUMN IF EXISTS `last_update` `updated` TIMESTAMP NULL DEFAULT NULL;

ALTER TABLE `package` CHANGE COLUMN IF EXISTS `last_update_by_system_user_id` `updated_by_system_user_id` INT(11) NULL DEFAULT NULL;
