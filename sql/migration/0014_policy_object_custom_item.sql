-- 1.3.0

-- custom policy items (settings without policy definition/template)
CREATE TABLE IF NOT EXISTS `policy_object_custom_item` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `policy_object_id` int(11) NOT NULL,
  `class` tinyint(4) NOT NULL,
  `type` varchar(20) NOT NULL,
  `path` text NOT NULL,
  `key` text NOT NULL,
  `value` text NOT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_policy_object_custom_item_1` (`policy_object_id`),
  CONSTRAINT `fk_policy_object_custom_item_1` FOREIGN KEY (`policy_object_id`) REFERENCES `policy_object` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
