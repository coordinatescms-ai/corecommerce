-- Product import from CSV: the photos of the "images" column wait here (one row per photo address) and are downloaded one by one after the rows are imported.
CREATE TABLE IF NOT EXISTS `product_import_images` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `import_id` bigint unsigned NOT NULL,
  `product_id` bigint unsigned NOT NULL,
  `sku` varchar(64) NOT NULL DEFAULT '',
  `line_number` int unsigned NOT NULL DEFAULT 0,
  `url` varchar(2000) NOT NULL,
  `url_hash` char(40) NOT NULL,
  `status` varchar(10) NOT NULL DEFAULT 'pending',
  `attempts` tinyint unsigned NOT NULL DEFAULT 0,
  `error` varchar(100) DEFAULT NULL,
  `image_id` bigint unsigned DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `product_import_images_queue_idx` (`import_id`,`status`,`attempts`,`id`),
  KEY `product_import_images_known_idx` (`product_id`,`url_hash`),
  CONSTRAINT `product_import_images_import_fk` FOREIGN KEY (`import_id`) REFERENCES `product_imports` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
