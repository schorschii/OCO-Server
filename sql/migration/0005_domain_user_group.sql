-- 1.2.0

-- grant domain user group permission to superadmin (only if not already set)
UPDATE system_user_role SET permissions = JSON_SET(permissions, "$.Models\\\\DomainUserGroup", JSON_OBJECT("*", JSON_OBJECT("read",true,"write",true,"create",true,"delete",true), "create",true))
WHERE id = 1 AND permissions NOT LIKE '%DomainUserGroup%';

ALTER TABLE `domain_user_group` ADD CONSTRAINT `fk_domain_user_group_1` FOREIGN KEY IF NOT EXISTS (`parent_domain_user_group_id`) REFERENCES `domain_user_group`(`id`) ON DELETE NO ACTION ON UPDATE NO ACTION;

ALTER TABLE `domain_user_group` CHANGE `parent_domain_user_group_id` `parent_domain_user_group_id` INT(11) NULL DEFAULT NULL;
