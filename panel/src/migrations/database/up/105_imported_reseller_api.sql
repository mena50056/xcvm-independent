-- MAIN-only optional reseller bridge. No imported evidence, account or gateway is changed.
CREATE TABLE IF NOT EXISTS `imported_reseller_index` (
  `import_scope` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `source_namespace` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `source_id` varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `owner_id` int NOT NULL,
  `source_sha` binary(32) NOT NULL,
  `contract_sha` binary(32) NOT NULL,
  `issued_code` varbinary(50) DEFAULT NULL,
  `verified_at` int unsigned NOT NULL,
  PRIMARY KEY (`import_scope`,`source_namespace`,`source_id`),
  KEY `owned_source` (`owner_id`,`import_scope`,`source_namespace`,`source_id`),
  UNIQUE KEY `issued_code` (`issued_code`)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS `imported_reseller_index_jobs` (
  `import_scope` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `source_namespace` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `context_id` varchar(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `after_source_id` varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  `complete` tinyint unsigned NOT NULL DEFAULT 0,
  `updated_at` int unsigned NOT NULL,
  PRIMARY KEY (`import_scope`,`source_namespace`)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS `imported_reseller_receipts` (
  `actor_id` int NOT NULL,
  `idempotency_key` varbinary(96) NOT NULL,
  `context_id` varchar(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `payload_sha` binary(32) NOT NULL,
  `body` mediumblob NOT NULL,
  `body_sha` binary(32) NOT NULL,
  `created_at` int unsigned NOT NULL,
  PRIMARY KEY (`actor_id`,`idempotency_key`)
) ENGINE=InnoDB;
