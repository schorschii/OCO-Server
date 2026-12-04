-- 1.3.0

-- align installations upgraded via migration with SCHEMA.sql:
-- fk_policy_definition_1 with ON DELETE/UPDATE CASCADE
ALTER TABLE `policy_definition` DROP FOREIGN KEY IF EXISTS `fk_policy_definition_1`;

ALTER TABLE `policy_definition` ADD CONSTRAINT `fk_policy_definition_1` FOREIGN KEY IF NOT EXISTS (`policy_definition_group_id`) REFERENCES `policy_definition_group` (`id`) ON DELETE CASCADE ON UPDATE CASCADE;

-- policy_definition_group.description is optional
ALTER TABLE `policy_definition_group` MODIFY `description` text DEFAULT NULL;
