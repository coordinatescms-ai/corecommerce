-- Product import from a CSV file (Admin -> Products): one row per uploaded file (progress, counters, position in the file) and the problems found in its rows.
CREATE TABLE IF NOT EXISTS `product_imports` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned DEFAULT NULL,
  `user_email` varchar(190) DEFAULT NULL,
  `original_name` varchar(190) NOT NULL,
  `stored_name` char(32) NOT NULL,
  `mode` varchar(10) NOT NULL DEFAULT 'preview',
  `status` varchar(20) NOT NULL DEFAULT 'ready',
  `delimiter` char(1) NOT NULL DEFAULT ',',
  `header` text NOT NULL,
  `total_rows` int unsigned NOT NULL DEFAULT 0,
  `processed_rows` int unsigned NOT NULL DEFAULT 0,
  `created_rows` int unsigned NOT NULL DEFAULT 0,
  `updated_rows` int unsigned NOT NULL DEFAULT 0,
  `skipped_rows` int unsigned NOT NULL DEFAULT 0,
  `failed_rows` int unsigned NOT NULL DEFAULT 0,
  `warning_rows` int unsigned NOT NULL DEFAULT 0,
  `byte_offset` bigint unsigned NOT NULL DEFAULT 0,
  `line_number` int unsigned NOT NULL DEFAULT 1,
  `summary` text DEFAULT NULL,
  `error` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `started_at` datetime DEFAULT NULL,
  `finished_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_imports_status_idx` (`status`),
  KEY `product_imports_created_idx` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_import_issues` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `import_id` bigint unsigned NOT NULL,
  `line_number` int unsigned NOT NULL,
  `sku` varchar(64) NOT NULL DEFAULT '',
  `level` varchar(10) NOT NULL DEFAULT 'error',
  `column_name` varchar(40) NOT NULL DEFAULT '',
  `code` varchar(100) NOT NULL,
  `params` varchar(500) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_import_issues_import_idx` (`import_id`,`id`),
  CONSTRAINT `product_import_issues_import_fk` FOREIGN KEY (`import_id`) REFERENCES `product_imports` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
