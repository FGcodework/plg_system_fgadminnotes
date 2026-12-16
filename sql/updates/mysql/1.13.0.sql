-- 1.13.0: version history. One row per archived earlier state of a note;
-- `note` is a byte-for-byte copy of the stored (possibly encrypted) text, so it
-- is read with the same per-owner key. user_id 0 = the shared note.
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
