-- 1.2.1

ALTER TABLE `profile` CHANGE COLUMN IF EXISTS `last_update` `updated` TIMESTAMP NULL DEFAULT NULL;

ALTER TABLE `profile` ADD COLUMN IF NOT EXISTS `updated_by_system_user_id` int(11) DEFAULT NULL AFTER `updated`;

ALTER TABLE `profile` ADD CONSTRAINT `fk_profile_2` FOREIGN KEY IF NOT EXISTS (`updated_by_system_user_id`) REFERENCES `system_user`(`id`) ON DELETE SET NULL ON UPDATE CASCADE;
