-- 1.1.13

ALTER TABLE `package` ADD COLUMN IF NOT EXISTS `line_endings` TEXT NULL DEFAULT NULL AFTER `uninstall_procedure_post_action`;
