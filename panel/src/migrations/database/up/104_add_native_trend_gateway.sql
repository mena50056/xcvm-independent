-- MAIN-only application compatibility secret. Never add this table to a node replica.
-- Disabled by default; no existing code, subscription or imported context is changed.
CREATE TABLE IF NOT EXISTS `activation_code_gateway` (
  `id` tinyint unsigned NOT NULL,
  `enabled` tinyint unsigned NOT NULL DEFAULT 0,
  `wire_key` varbinary(1024) NOT NULL DEFAULT '',
  `updated_at` int unsigned NOT NULL DEFAULT 0,
  `updated_by` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO `activation_code_gateway` (`id`) VALUES (1);
