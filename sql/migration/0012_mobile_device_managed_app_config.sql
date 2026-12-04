-- 1.3.0

CREATE TABLE IF NOT EXISTS `mobile_device_managed_app_config` (
  `mobile_device_id` int(11) NOT NULL,
  `managed_app_id` int(11) NOT NULL,
  `config_hash` varchar(64) NOT NULL,
  `updated` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`mobile_device_id`,`managed_app_id`),
  KEY `fk_mobile_device_managed_app_config_2` (`managed_app_id`),
  CONSTRAINT `fk_mobile_device_managed_app_config_1` FOREIGN KEY (`mobile_device_id`) REFERENCES `mobile_device` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_mobile_device_managed_app_config_2` FOREIGN KEY (`managed_app_id`) REFERENCES `managed_app` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
