CREATE TABLE IF NOT EXISTS `#__linkchecker_status` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `item_id` int unsigned NOT NULL,
  `field_id` int unsigned NOT NULL,
  `url` varchar(2048) NOT NULL DEFAULT '',
  `status` varchar(20) NOT NULL DEFAULT 'ok',
  `http_code` int NOT NULL DEFAULT 0,
  `redirect_url` varchar(2048) NOT NULL DEFAULT '',
  `message` varchar(255) NOT NULL DEFAULT '',
  `pending_count` tinyint unsigned NOT NULL DEFAULT 0,
  `notified_status` varchar(20) NOT NULL DEFAULT 'ok',
  `last_check` datetime NULL DEFAULT NULL,
  `last_change` datetime NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_item_field` (`item_id`, `field_id`),
  KEY `idx_last_check` (`last_check`),
  KEY `idx_notified` (`notified_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__linkchecker_log` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `item_id` int unsigned NOT NULL,
  `field_id` int unsigned NOT NULL,
  `url` varchar(2048) NOT NULL DEFAULT '',
  `old_status` varchar(20) NOT NULL DEFAULT '',
  `new_status` varchar(20) NOT NULL DEFAULT '',
  `http_code` int NOT NULL DEFAULT 0,
  `redirect_url` varchar(2048) NOT NULL DEFAULT '',
  `message` varchar(255) NOT NULL DEFAULT '',
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_item` (`item_id`),
  KEY `idx_created` (`created`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
