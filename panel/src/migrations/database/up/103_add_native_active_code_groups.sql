CREATE TABLE IF NOT EXISTS `activation_code_groups` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` varchar(128) COLLATE utf8_unicode_ci NOT NULL,
  `owner_id` int(11) NOT NULL,
  `package_id` int(11) NOT NULL,
  `lookup_type` varchar(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'code',
  `family_key` varchar(100) COLLATE utf8_bin DEFAULT NULL,
  `code_format` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'alphanumeric',
  `code_length` tinyint(3) UNSIGNED NOT NULL DEFAULT '10',
  `archived` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` int(11) NOT NULL,
  `updated_at` int(11) NOT NULL,
  PRIMARY KEY (`id`), KEY `idx_active_group_owner` (`owner_id`), KEY `idx_active_group_package` (`package_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
ALTER TABLE `activation_codes`
  ADD COLUMN IF NOT EXISTS `group_id` int(11) UNSIGNED DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `term_duration` int(11) UNSIGNED DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `term_unit` varchar(8) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL;
CREATE INDEX IF NOT EXISTS `idx_activation_group` ON `activation_codes` (`group_id`);
