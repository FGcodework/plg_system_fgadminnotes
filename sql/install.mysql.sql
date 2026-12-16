CREATE TABLE IF NOT EXISTS `#__fgadminnotes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL DEFAULT 0,
  `note` mediumtext,
  `encrypted` tinyint NOT NULL DEFAULT 0,
  `revision` int unsigned NOT NULL DEFAULT 0,
  `modified` datetime NULL DEFAULT NULL,
  `modified_by` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__fgadminnotes_revisions` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL DEFAULT 0,
  `note` mediumtext,
  `encrypted` tinyint NOT NULL DEFAULT 0,
  `modified` datetime NULL DEFAULT NULL,
  `modified_by` int NOT NULL DEFAULT 0,
  `archived` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_owner` (`user_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
