-- CoreCommerce: DEMO INSTALL (MySQL 8.0+ / MariaDB 10.5+)
--
-- The structure of database/schema.sql plus a small demo shop to try the platform: 3 top categories with 3 subcategories,
-- 5 brands, 8 products (static characteristics for the filters, option attributes that generate SKUs, prices, old prices,
-- stock), content pages, one pickup delivery method and one pay-on-receipt payment method.
-- No users, orders or secrets are in it: the first registered user becomes the administrator.
-- Choose ONE of the two files for a new installation:
--   database/schema.sql          an empty shop, you add everything yourself
--   database/corecommerce.sql    this file: the demo shop
--
-- Import it into the database configured by DB_DATABASE in .env. If DB_PREFIX is set, add that prefix to every table name below.
-- The first registered user receives the 'admin' role automatically.
-- This file is the baseline: database/migrations starts empty, later updates add their own migrations there.
-- Tables of plugins and of the Mailer module are not here: they are created when the plugin or the module is switched on.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- attribute_group_translations
CREATE TABLE IF NOT EXISTS `attribute_group_translations` (
  `group_id` bigint unsigned NOT NULL,
  `locale` varchar(16) NOT NULL,
  `name` varchar(150) DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`group_id`,`locale`),
  CONSTRAINT `attribute_group_translations_group_fk` FOREIGN KEY (`group_id`) REFERENCES `attribute_groups` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- attribute_groups
CREATE TABLE IF NOT EXISTS `attribute_groups` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `sort_order` int NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `attribute_groups_name_unique` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- attribute_translations
CREATE TABLE IF NOT EXISTS `attribute_translations` (
  `attribute_id` bigint unsigned NOT NULL,
  `locale` varchar(16) NOT NULL,
  `name` varchar(150) DEFAULT NULL,
  `unit` varchar(32) DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`attribute_id`,`locale`),
  CONSTRAINT `attribute_translations_attribute_fk` FOREIGN KEY (`attribute_id`) REFERENCES `attributes` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- attribute_value_translations
CREATE TABLE IF NOT EXISTS `attribute_value_translations` (
  `value_id` bigint unsigned NOT NULL,
  `locale` varchar(16) NOT NULL,
  `label` varchar(150) DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`value_id`,`locale`),
  CONSTRAINT `attribute_value_translations_value_fk` FOREIGN KEY (`value_id`) REFERENCES `attribute_values` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- attribute_values
CREATE TABLE IF NOT EXISTS `attribute_values` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `attribute_id` bigint unsigned NOT NULL,
  `code` varchar(64) NOT NULL,
  `label` varchar(150) NOT NULL,
  `swatch` varchar(32) DEFAULT NULL,
  `sort_order` int NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `attribute_values_code_unique` (`attribute_id`,`code`),
  UNIQUE KEY `attribute_values_label_unique` (`attribute_id`,`label`),
  UNIQUE KEY `attribute_values_owner_unique` (`attribute_id`,`id`),
  CONSTRAINT `attribute_values_attribute_fk` FOREIGN KEY (`attribute_id`) REFERENCES `attributes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- attributes
CREATE TABLE IF NOT EXISTS `attributes` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) NOT NULL,
  `name` varchar(150) NOT NULL,
  `type` varchar(20) NOT NULL,
  `unit` varchar(32) DEFAULT NULL,
  `number_scale` tinyint unsigned NOT NULL DEFAULT 0,
  `group_id` bigint unsigned DEFAULT NULL,
  `is_filterable` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `attributes_code_unique` (`code`),
  UNIQUE KEY `attributes_name_unique` (`name`),
  KEY `attributes_group_index` (`group_id`,`sort_order`),
  KEY `attributes_filter_sort_index` (`is_filterable`,`sort_order`),
  CONSTRAINT `attributes_group_fk` FOREIGN KEY (`group_id`) REFERENCES `attribute_groups` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- brand_translations
CREATE TABLE IF NOT EXISTS `brand_translations` (
  `brand_id` bigint unsigned NOT NULL,
  `locale` varchar(16) NOT NULL,
  `name` varchar(150) DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`brand_id`,`locale`),
  CONSTRAINT `brand_translations_brand_fk` FOREIGN KEY (`brand_id`) REFERENCES `brands` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- brands
CREATE TABLE IF NOT EXISTS `brands` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `slug` varchar(150) NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `brands_name_unique` (`name`),
  UNIQUE KEY `brands_slug_unique` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- cart_items
CREATE TABLE IF NOT EXISTS `cart_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `product_id` bigint unsigned NOT NULL,
  `variant_id` bigint unsigned NOT NULL,
  `quantity` int unsigned NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cart_items_user_variant_unique` (`user_id`,`variant_id`),
  KEY `cart_items_user_id_index` (`user_id`),
  KEY `cart_items_product_id_index` (`product_id`),
  KEY `cart_items_variant_id_index` (`variant_id`),
  CONSTRAINT `cart_items_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `cart_items_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `cart_items_variant_id_foreign` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- carts
CREATE TABLE IF NOT EXISTS `carts` (
  `user_id` bigint unsigned NOT NULL,
  `version` bigint unsigned NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`),
  KEY `carts_updated_idx` (`updated_at`),
  CONSTRAINT `carts_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- categories
CREATE TABLE IF NOT EXISTS `categories` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `parent_id` bigint unsigned DEFAULT NULL,
  `description` text DEFAULT NULL,
  `image` varchar(255) DEFAULT NULL,
  `meta_title` varchar(255) DEFAULT NULL,
  `meta_description` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `carousel_icon` varchar(255) DEFAULT NULL,
  `show_in_carousel` tinyint(1) NOT NULL DEFAULT 0,
  `carousel_popularity` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `categories_slug_unique` (`slug`),
  KEY `categories_parent_id_index` (`parent_id`),
  CONSTRAINT `categories_parent_id_foreign` FOREIGN KEY (`parent_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- category_attributes
CREATE TABLE IF NOT EXISTS `category_attributes` (
  `category_id` bigint unsigned NOT NULL,
  `attribute_id` bigint unsigned NOT NULL,
  `sort_order` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`category_id`,`attribute_id`),
  KEY `category_attributes_attribute_index` (`attribute_id`),
  CONSTRAINT `category_attributes_attribute_fk` FOREIGN KEY (`attribute_id`) REFERENCES `attributes` (`id`) ON DELETE CASCADE,
  CONSTRAINT `category_attributes_category_fk` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- category_translations
CREATE TABLE IF NOT EXISTS `category_translations` (
  `category_id` bigint unsigned NOT NULL,
  `locale` varchar(16) NOT NULL,
  `name` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `meta_title` varchar(255) DEFAULT NULL,
  `meta_description` varchar(500) DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`category_id`,`locale`),
  CONSTRAINT `category_translations_category_fk` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- checkout_rules
CREATE TABLE IF NOT EXISTS `checkout_rules` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `name_i18n` text DEFAULT NULL,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `priority` smallint unsigned NOT NULL DEFAULT 100,
  `match_mode` varchar(3) NOT NULL DEFAULT 'all',
  `stop_after` tinyint(1) NOT NULL DEFAULT 0,
  `conditions` text NOT NULL,
  `actions` text NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `checkout_rules_order_index` (`is_enabled`,`priority`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- content_pages
CREATE TABLE IF NOT EXISTS `content_pages` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(150) NOT NULL,
  `slug` varchar(150) NOT NULL,
  `group_name` varchar(100) NOT NULL,
  `content` longtext NOT NULL,
  `meta_title` varchar(255) DEFAULT NULL,
  `meta_description` varchar(500) DEFAULT NULL,
  `sort_order` int unsigned NOT NULL DEFAULT 0,
  `is_published` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `content_pages_slug_unique` (`slug`),
  KEY `content_pages_published_order_index` (`is_published`,`sort_order`,`id`),
  KEY `content_pages_group_index` (`group_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- cron_runs
CREATE TABLE IF NOT EXISTS `cron_runs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `task_code` varchar(64) NOT NULL,
  `started_at` datetime NOT NULL,
  `finished_at` datetime DEFAULT NULL,
  `duration_ms` int unsigned DEFAULT NULL,
  `status` varchar(20) NOT NULL,
  `exit_code` int DEFAULT NULL,
  `trigger_type` varchar(10) NOT NULL DEFAULT 'schedule',
  `output` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `cron_runs_task_index` (`task_code`,`id`),
  KEY `cron_runs_cleanup_index` (`task_code`,`status`,`started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- cron_tasks
CREATE TABLE IF NOT EXISTS `cron_tasks` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) NOT NULL,
  `title_key` varchar(100) NOT NULL,
  `title` varchar(190) DEFAULT NULL,
  `script` varchar(190) NOT NULL,
  `params` text DEFAULT NULL,
  `schedule` varchar(100) NOT NULL,
  `is_enabled` tinyint unsigned NOT NULL DEFAULT 1,
  `timeout_seconds` int unsigned NOT NULL DEFAULT 300,
  `next_run` datetime DEFAULT NULL,
  `last_run` datetime DEFAULT NULL,
  `last_finished_at` datetime DEFAULT NULL,
  `last_status` varchar(20) DEFAULT NULL,
  `last_exit_code` int DEFAULT NULL,
  `last_duration_ms` int unsigned DEFAULT NULL,
  `last_output` text DEFAULT NULL,
  `running_since` datetime DEFAULT NULL,
  `run_requested` tinyint unsigned NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `cron_tasks_code_unique` (`code`),
  KEY `cron_tasks_due_index` (`is_enabled`,`next_run`),
  KEY `cron_tasks_requested_index` (`run_requested`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- currencies
CREATE TABLE IF NOT EXISTS `currencies` (
  `code` char(3) NOT NULL,
  `name` varchar(100) NOT NULL,
  `symbol` varchar(10) NOT NULL,
  `symbol_position` varchar(6) NOT NULL DEFAULT 'before',
  `symbol_space` tinyint(1) NOT NULL DEFAULT 0,
  `decimal_separator` varchar(1) NOT NULL DEFAULT '.',
  `thousands_separator` varchar(1) NOT NULL DEFAULT ',',
  `decimals` tinyint unsigned NOT NULL DEFAULT 2,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- currency_switches
CREATE TABLE IF NOT EXISTS `currency_switches` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `from_code` char(3) NOT NULL,
  `to_code` char(3) NOT NULL,
  `mode` varchar(10) NOT NULL,
  `rate` decimal(24,8) DEFAULT NULL,
  `report_rate` decimal(24,8) DEFAULT NULL,
  `source_url` varchar(500) DEFAULT NULL,
  `products_updated` int unsigned NOT NULL DEFAULT 0,
  `variants_updated` int unsigned NOT NULL DEFAULT 0,
  `options_updated` int unsigned NOT NULL DEFAULT 0,
  `user_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `currency_switches_created_index` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- delivery_methods
CREATE TABLE IF NOT EXISTS `delivery_methods` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `carrier` varchar(40) NOT NULL,
  `pickup_address` varchar(500) DEFAULT NULL,
  `price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `sort_order` smallint unsigned NOT NULL DEFAULT 0,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `delivery_methods_sort_index` (`sort_order`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- expenses
CREATE TABLE IF NOT EXISTS `expenses` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `spent_on` date NOT NULL,
  `category` varchar(100) NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `currency` char(3) NOT NULL,
  `comment` varchar(255) DEFAULT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `expenses_spent_on_index` (`spent_on`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- home_banners
CREATE TABLE IF NOT EXISTS `home_banners` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `desktop_image` char(32) NOT NULL,
  `mobile_image` char(32) DEFAULT NULL,
  `link_url` varchar(500) NOT NULL DEFAULT '',
  `alt_text` text DEFAULT NULL,
  `starts_at` datetime DEFAULT NULL,
  `ends_at` datetime DEFAULT NULL,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `home_banners_order_index` (`is_enabled`,`sort_order`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- jobs
CREATE TABLE IF NOT EXISTS `jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `queue` varchar(50) NOT NULL DEFAULT 'default',
  `type` varchar(100) NOT NULL,
  `payload` text NOT NULL,
  `attempts` smallint unsigned NOT NULL DEFAULT 0,
  `max_attempts` smallint unsigned NOT NULL DEFAULT 8,
  `available_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reserved_at` datetime DEFAULT NULL,
  `failed_at` datetime DEFAULT NULL,
  `last_error` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `jobs_queue_due_index` (`queue`,`failed_at`,`available_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- login_attempts
CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `throttle_key` char(64) NOT NULL,
  `attempted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `login_attempts_key_time_index` (`throttle_key`,`attempted_at`),
  KEY `login_attempts_time_index` (`attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- login_events
CREATE TABLE IF NOT EXISTS `login_events` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `event` varchar(12) NOT NULL,
  `email_hash` char(64) NOT NULL,
  `email_hint` varchar(120) NOT NULL DEFAULT '',
  `ip` varchar(45) NOT NULL DEFAULT '',
  `user_agent` varchar(160) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `login_events_time_index` (`created_at`),
  KEY `login_events_ip_time_index` (`ip`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- order_item_costs
CREATE TABLE IF NOT EXISTS `order_item_costs` (
  `order_item_id` bigint unsigned NOT NULL,
  `unit_cost` decimal(16,4) NOT NULL,
  `currency` char(3) NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`order_item_id`),
  CONSTRAINT `order_item_costs_item_fk` FOREIGN KEY (`order_item_id`) REFERENCES `order_items` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- order_items
CREATE TABLE IF NOT EXISTS `order_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned NOT NULL,
  `product_id` bigint unsigned NOT NULL,
  `variant_id` bigint unsigned NOT NULL,
  `sku` varchar(64) DEFAULT NULL,
  `name` varchar(255) DEFAULT NULL,
  `options_json` text DEFAULT NULL,
  `quantity` int unsigned NOT NULL,
  `price` decimal(12,2) NOT NULL,
  `line_total` decimal(12,2) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `order_items_order_id_index` (`order_id`),
  KEY `order_items_product_id_index` (`product_id`),
  KEY `order_items_variant_id_index` (`variant_id`),
  CONSTRAINT `order_items_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `order_items_product_id_foreign` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `order_items_variant_id_foreign` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- order_shipments
CREATE TABLE IF NOT EXISTS `order_shipments` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned NOT NULL,
  `method_id` int unsigned DEFAULT NULL,
  `carrier` varchar(40) NOT NULL,
  `method_name` varchar(150) NOT NULL,
  `country` char(2) NOT NULL,
  `destination` text NOT NULL,
  `recipient_name` varchar(150) NOT NULL DEFAULT '',
  `recipient_phone` varchar(40) NOT NULL DEFAULT '',
  `weight_grams` int unsigned NOT NULL DEFAULT 0,
  `declared_value` decimal(12,2) NOT NULL DEFAULT 0.00,
  `cost` decimal(12,2) NOT NULL DEFAULT 0.00,
  `charged` decimal(12,2) NOT NULL DEFAULT 0.00,
  `currency` char(3) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `tracking_number` varchar(100) DEFAULT NULL,
  `label_url` varchar(500) DEFAULT NULL,
  `delivery_status` varchar(20) DEFAULT NULL,
  `delivery_status_text` varchar(255) DEFAULT NULL,
  `status_checked_at` datetime DEFAULT NULL,
  `status_changed_at` datetime DEFAULT NULL,
  `attempts` smallint unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `order_shipments_order_id_index` (`order_id`),
  KEY `order_shipments_status_index` (`status`),
  KEY `order_shipments_method_id_foreign` (`method_id`),
  KEY `order_shipments_tracking_index` (`status`,`delivery_status`,`status_checked_at`),
  CONSTRAINT `order_shipments_method_id_foreign` FOREIGN KEY (`method_id`) REFERENCES `delivery_methods` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `order_shipments_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- orders
CREATE TABLE IF NOT EXISTS `orders` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned DEFAULT NULL,
  `status` varchar(50) NOT NULL DEFAULT 'new',
  `total` decimal(12,2) NOT NULL DEFAULT 0.00,
  `currency` char(3) DEFAULT NULL,
  `customer_name` varchar(150) DEFAULT NULL,
  `customer_email` varchar(190) DEFAULT NULL,
  `customer_phone` varchar(40) DEFAULT NULL,
  `country` char(2) DEFAULT NULL,
  `region` varchar(10) DEFAULT NULL,
  `postcode` varchar(20) DEFAULT NULL,
  `shipping_address` text DEFAULT NULL,
  `subtotal` decimal(12,2) NOT NULL DEFAULT 0.00,
  `delivery_cost` decimal(12,2) NOT NULL DEFAULT 0.00,
  `delivery_method_name` varchar(150) DEFAULT NULL,
  `payment_method_id` int unsigned DEFAULT NULL,
  `payment_method_name` varchar(150) DEFAULT NULL,
  `lines_json` mediumtext DEFAULT NULL,
  `prices_include_tax` tinyint(1) NOT NULL DEFAULT 0,
  `comment` text DEFAULT NULL,
  `locale` varchar(10) DEFAULT NULL,
  `sold_at` timestamp NULL DEFAULT NULL,
  `returned_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `orders_user_id_index` (`user_id`),
  KEY `orders_status_index` (`status`),
  KEY `orders_created_at_index` (`created_at`),
  KEY `orders_created_status_index` (`created_at`,`status`),
  KEY `orders_customer_email_index` (`customer_email`),
  KEY `orders_sold_at_index` (`sold_at`),
  KEY `orders_returned_at_index` (`returned_at`),
  CONSTRAINT `orders_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- password_resets
CREATE TABLE IF NOT EXISTS `password_resets` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `password_resets_token_unique` (`token_hash`),
  KEY `password_resets_user_index` (`user_id`),
  KEY `password_resets_expires_index` (`expires_at`),
  CONSTRAINT `password_resets_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- payment_methods
CREATE TABLE IF NOT EXISTS `payment_methods` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `gateway` varchar(40) NOT NULL,
  `sort_order` smallint unsigned NOT NULL DEFAULT 0,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `payment_methods_sort_index` (`sort_order`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- payment_refunds
CREATE TABLE IF NOT EXISTS `payment_refunds` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `payment_id` bigint unsigned NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `currency` char(3) NOT NULL,
  `admin_id` bigint unsigned DEFAULT NULL,
  `source` varchar(10) NOT NULL DEFAULT 'admin',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `payment_refunds_payment_id_index` (`payment_id`),
  CONSTRAINT `payment_refunds_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- payments
CREATE TABLE IF NOT EXISTS `payments` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint unsigned NOT NULL,
  `gateway` varchar(40) NOT NULL,
  `reference` varchar(64) NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `refunded_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `currency` char(3) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'pending',
  `external_id` varchar(100) DEFAULT NULL,
  `message` varchar(255) DEFAULT NULL,
  `paid_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `payments_reference_unique` (`reference`),
  KEY `payments_order_id_index` (`order_id`),
  KEY `payments_status_index` (`status`),
  CONSTRAINT `payments_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- plugins
CREATE TABLE IF NOT EXISTS `plugins` (
  `slug` varchar(50) NOT NULL,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- price_change_batches
CREATE TABLE IF NOT EXISTS `price_change_batches` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned DEFAULT NULL,
  `user_email` varchar(190) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'queued',
  `params` text NOT NULL,
  `total_products` int unsigned NOT NULL DEFAULT 0,
  `processed_products` int unsigned NOT NULL DEFAULT 0,
  `changed_products` int unsigned NOT NULL DEFAULT 0,
  `skipped_products` int unsigned NOT NULL DEFAULT 0,
  `last_product_id` bigint unsigned NOT NULL DEFAULT 0,
  `rollback_cursor` bigint unsigned NOT NULL DEFAULT 0,
  `rollback_restored` int unsigned NOT NULL DEFAULT 0,
  `rollback_skipped` int unsigned NOT NULL DEFAULT 0,
  `error` varchar(500) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `started_at` datetime DEFAULT NULL,
  `finished_at` datetime DEFAULT NULL,
  `rolled_back_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `price_change_batches_status_idx` (`status`),
  KEY `price_change_batches_created_idx` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- price_change_items
CREATE TABLE IF NOT EXISTS `price_change_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `batch_id` bigint unsigned NOT NULL,
  `product_id` bigint unsigned NOT NULL,
  `snapshot` mediumtext NOT NULL,
  `after_price` decimal(12,2) NOT NULL,
  `after_old_price` decimal(12,2) DEFAULT NULL,
  `state` tinyint unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `price_change_items_batch_product_unique` (`batch_id`,`product_id`),
  CONSTRAINT `price_change_items_batch_fk` FOREIGN KEY (`batch_id`) REFERENCES `price_change_batches` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- product_attribute_choices
CREATE TABLE IF NOT EXISTS `product_attribute_choices` (
  `product_id` bigint unsigned NOT NULL,
  `attribute_id` bigint unsigned NOT NULL,
  `value_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`product_id`,`attribute_id`,`value_id`),
  KEY `product_attribute_choices_value_index` (`value_id`),
  KEY `product_attribute_choices_value_fk` (`attribute_id`,`value_id`),
  CONSTRAINT `product_attribute_choices_binding_fk` FOREIGN KEY (`product_id`, `attribute_id`) REFERENCES `product_attributes` (`product_id`, `attribute_id`) ON DELETE CASCADE,
  CONSTRAINT `product_attribute_choices_value_fk` FOREIGN KEY (`attribute_id`, `value_id`) REFERENCES `attribute_values` (`attribute_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- product_attribute_flags
CREATE TABLE IF NOT EXISTS `product_attribute_flags` (
  `product_id` bigint unsigned NOT NULL,
  `attribute_id` bigint unsigned NOT NULL,
  `value` tinyint(1) NOT NULL,
  PRIMARY KEY (`product_id`,`attribute_id`),
  CONSTRAINT `product_attribute_flags_binding_fk` FOREIGN KEY (`product_id`, `attribute_id`) REFERENCES `product_attributes` (`product_id`, `attribute_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- product_attribute_numbers
CREATE TABLE IF NOT EXISTS `product_attribute_numbers` (
  `product_id` bigint unsigned NOT NULL,
  `attribute_id` bigint unsigned NOT NULL,
  `value` decimal(20,6) NOT NULL,
  PRIMARY KEY (`product_id`,`attribute_id`),
  KEY `product_attribute_numbers_range_index` (`attribute_id`,`value`),
  CONSTRAINT `product_attribute_numbers_binding_fk` FOREIGN KEY (`product_id`, `attribute_id`) REFERENCES `product_attributes` (`product_id`, `attribute_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- product_attributes
CREATE TABLE IF NOT EXISTS `product_attributes` (
  `product_id` bigint unsigned NOT NULL,
  `attribute_id` bigint unsigned NOT NULL,
  `role` varchar(10) NOT NULL DEFAULT 'static',
  `sort_order` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`product_id`,`attribute_id`),
  KEY `product_attributes_attribute_role_index` (`attribute_id`,`role`),
  CONSTRAINT `product_attributes_attribute_fk` FOREIGN KEY (`attribute_id`) REFERENCES `attributes` (`id`),
  CONSTRAINT `product_attributes_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- product_facets
CREATE TABLE IF NOT EXISTS `product_facets` (
  `product_id` bigint unsigned NOT NULL,
  `attribute_id` bigint unsigned NOT NULL,
  `value_id` bigint unsigned NOT NULL DEFAULT 0,
  `value_number` decimal(20,6) DEFAULT NULL,
  PRIMARY KEY (`product_id`,`attribute_id`,`value_id`),
  KEY `product_facets_choice_index` (`attribute_id`,`value_id`,`product_id`),
  KEY `product_facets_number_index` (`attribute_id`,`value_number`,`product_id`),
  CONSTRAINT `product_facets_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- product_images
CREATE TABLE IF NOT EXISTS `product_images` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint unsigned NOT NULL,
  `filename` char(32) NOT NULL,
  `sort_order` int NOT NULL DEFAULT 0,
  `is_main` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_images_filename_unique` (`filename`),
  KEY `product_images_product_index` (`product_id`,`sort_order`),
  CONSTRAINT `product_images_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- product_lists
CREATE TABLE IF NOT EXISTS `product_lists` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `title` text NOT NULL,
  `product_ids` text NOT NULL,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `product_lists_order_index` (`is_enabled`,`sort_order`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- product_imports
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

-- product_import_issues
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

-- product_import_images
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

-- product_categories
CREATE TABLE IF NOT EXISTS `product_categories` (
  `product_id` bigint unsigned NOT NULL,
  `category_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`product_id`,`category_id`),
  KEY `product_categories_category_index` (`category_id`,`product_id`),
  CONSTRAINT `product_categories_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `product_categories_category_fk` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- product_option_values
CREATE TABLE IF NOT EXISTS `product_option_values` (
  `product_id` bigint unsigned NOT NULL,
  `attribute_id` bigint unsigned NOT NULL,
  `value_id` bigint unsigned NOT NULL,
  `price_delta` decimal(12,2) NOT NULL DEFAULT 0.00,
  `sort_order` int NOT NULL DEFAULT 0,
  PRIMARY KEY (`product_id`,`attribute_id`,`value_id`),
  KEY `product_option_values_value_index` (`attribute_id`,`value_id`),
  CONSTRAINT `product_option_values_binding_fk` FOREIGN KEY (`product_id`, `attribute_id`) REFERENCES `product_attributes` (`product_id`, `attribute_id`) ON DELETE CASCADE,
  CONSTRAINT `product_option_values_value_fk` FOREIGN KEY (`attribute_id`, `value_id`) REFERENCES `attribute_values` (`attribute_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- product_reviews
CREATE TABLE IF NOT EXISTS `product_reviews` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint unsigned NOT NULL,
  `parent_id` bigint unsigned DEFAULT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `author_name` varchar(100) NOT NULL,
  `rating` tinyint unsigned DEFAULT NULL,
  `body` text NOT NULL,
  `is_visible` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `product_reviews_product_page` (`product_id`,`parent_id`,`is_visible`,`created_at`),
  KEY `product_reviews_parent` (`parent_id`),
  KEY `product_reviews_user_fk` (`user_id`),
  CONSTRAINT `product_reviews_parent_fk` FOREIGN KEY (`parent_id`) REFERENCES `product_reviews` (`id`) ON DELETE CASCADE,
  CONSTRAINT `product_reviews_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `product_reviews_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- product_translations
CREATE TABLE IF NOT EXISTS `product_translations` (
  `product_id` bigint unsigned NOT NULL,
  `locale` varchar(16) NOT NULL,
  `name` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `meta_title` varchar(255) DEFAULT NULL,
  `meta_description` varchar(500) DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`product_id`,`locale`),
  CONSTRAINT `product_translations_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- product_variants
CREATE TABLE IF NOT EXISTS `product_variants` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `product_id` bigint unsigned NOT NULL,
  `sku` varchar(64) NOT NULL,
  `options_hash` char(40) NOT NULL,
  `price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `old_price` decimal(12,2) DEFAULT NULL,
  `stock` int unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_variants_sku_unique` (`sku`),
  UNIQUE KEY `product_variants_combination_unique` (`product_id`,`options_hash`),
  UNIQUE KEY `product_variants_owner_unique` (`id`,`product_id`),
  CONSTRAINT `product_variants_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- products
CREATE TABLE IF NOT EXISTS `products` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `meta_title` varchar(255) DEFAULT NULL,
  `meta_description` varchar(500) DEFAULT NULL,
  `price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `old_price` decimal(12,2) DEFAULT NULL,
  `base_price` decimal(12,2) NOT NULL DEFAULT 0.00,
  `base_old_price` decimal(12,2) DEFAULT NULL,
  `stock` int unsigned NOT NULL DEFAULT 0,
  `has_options` tinyint(1) NOT NULL DEFAULT 0,
  `category_id` bigint unsigned DEFAULT NULL,
  `brand_id` bigint unsigned DEFAULT NULL,
  `tax_class_id` int unsigned DEFAULT NULL,
  `weight_kg` decimal(10,3) DEFAULT NULL,
  `length_cm` decimal(8,2) DEFAULT NULL,
  `width_cm` decimal(8,2) DEFAULT NULL,
  `height_cm` decimal(8,2) DEFAULT NULL,
  `hs_code` varchar(12) DEFAULT NULL,
  `origin_country` char(2) DEFAULT NULL,
  `customs_description` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `is_hit` tinyint(1) NOT NULL DEFAULT 0,
  `is_sale` tinyint(1) NOT NULL DEFAULT 0,
  `is_new` tinyint(1) NOT NULL DEFAULT 0,
  `is_recommended` tinyint(1) NOT NULL DEFAULT 0,
  `promo_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `products_slug_unique` (`slug`),
  KEY `products_category_id_index` (`category_id`),
  KEY `products_brand_id_index` (`brand_id`),
  CONSTRAINT `products_brand_id_foreign` FOREIGN KEY (`brand_id`) REFERENCES `brands` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `products_category_id_foreign` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- remember_tokens
CREATE TABLE IF NOT EXISTS `remember_tokens` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `selector` char(24) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `remember_tokens_selector_unique` (`selector`),
  KEY `remember_tokens_user_index` (`user_id`),
  KEY `remember_tokens_expires_index` (`expires_at`),
  CONSTRAINT `remember_tokens_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- settings
CREATE TABLE IF NOT EXISTS `settings` (
  `setting_key` varchar(100) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- stock_items
CREATE TABLE IF NOT EXISTS `stock_items` (
  `variant_id` bigint unsigned NOT NULL,
  `on_hand` int NOT NULL DEFAULT 0,
  `reserved` int NOT NULL DEFAULT 0,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`variant_id`),
  CONSTRAINT `stock_items_variant_fk` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- stock_location_items
CREATE TABLE IF NOT EXISTS `stock_location_items` (
  `location_id` bigint unsigned NOT NULL,
  `variant_id` bigint unsigned NOT NULL,
  `on_hand` int NOT NULL DEFAULT 0,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`location_id`,`variant_id`),
  KEY `stock_location_items_variant_index` (`variant_id`),
  CONSTRAINT `stock_location_items_location_fk` FOREIGN KEY (`location_id`) REFERENCES `stock_locations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `stock_location_items_variant_fk` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- stock_locations
CREATE TABLE IF NOT EXISTS `stock_locations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(32) NOT NULL,
  `name` varchar(120) NOT NULL DEFAULT '',
  `address` varchar(255) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `priority` int NOT NULL DEFAULT 100,
  `external_id` varchar(64) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `stock_locations_code_unique` (`code`),
  KEY `stock_locations_external_index` (`external_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- stock_movements
CREATE TABLE IF NOT EXISTS `stock_movements` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `variant_id` bigint unsigned NOT NULL,
  `sku` varchar(64) NOT NULL,
  `type` varchar(16) NOT NULL,
  `location_id` bigint unsigned DEFAULT NULL,
  `quantity` int NOT NULL,
  `on_hand_after` int NOT NULL,
  `reserved_after` int NOT NULL,
  `unit_cost` decimal(16,4) DEFAULT NULL,
  `cost_currency` char(3) DEFAULT NULL,
  `comment` varchar(255) DEFAULT NULL,
  `reference` varchar(64) DEFAULT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `stock_movements_variant_index` (`variant_id`,`id`),
  KEY `stock_movements_created_index` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- tax_classes
CREATE TABLE IF NOT EXISTS `tax_classes` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `sort_order` smallint unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tax_classes_name_unique` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- tax_rates
CREATE TABLE IF NOT EXISTS `tax_rates` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `country` char(2) NOT NULL,
  `region` varchar(10) NOT NULL DEFAULT '',
  `tax_class_id` int unsigned NOT NULL,
  `rate_bp` smallint unsigned NOT NULL,
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tax_rates_zone_unique` (`country`,`region`,`tax_class_id`),
  KEY `tax_rates_class_fk` (`tax_class_id`),
  CONSTRAINT `tax_rates_class_fk` FOREIGN KEY (`tax_class_id`) REFERENCES `tax_classes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- user_activity
CREATE TABLE IF NOT EXISTS `user_activity` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `actor_id` bigint unsigned DEFAULT NULL,
  `message` varchar(100) NOT NULL,
  `params` text DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_activity_user_index` (`user_id`,`id`),
  CONSTRAINT `user_activity_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- user_roles
CREATE TABLE IF NOT EXISTS `user_roles` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `role` varchar(50) NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_roles_user_id_role_unique` (`user_id`,`role`),
  KEY `user_roles_role_index` (`role`),
  CONSTRAINT `user_roles_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- user_social_accounts
CREATE TABLE IF NOT EXISTS `user_social_accounts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `provider` varchar(20) NOT NULL,
  `provider_user_id` varchar(191) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_social_provider_account_unique` (`provider`,`provider_user_id`),
  UNIQUE KEY `user_social_user_provider_unique` (`user_id`,`provider`),
  CONSTRAINT `user_social_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- users
CREATE TABLE IF NOT EXISTS `users` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) NOT NULL,
  `phone` varchar(40) DEFAULT NULL,
  `address` varchar(500) DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `is_blocked` tinyint(1) NOT NULL DEFAULT 0,
  `marketing_opt_in` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `users_email_unique` (`email`),
  KEY `users_created_at_index` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- variant_costs
CREATE TABLE IF NOT EXISTS `variant_costs` (
  `variant_id` bigint unsigned NOT NULL,
  `cost` decimal(16,4) NOT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`variant_id`),
  CONSTRAINT `variant_costs_variant_fk` FOREIGN KEY (`variant_id`) REFERENCES `product_variants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- variant_option_values
CREATE TABLE IF NOT EXISTS `variant_option_values` (
  `variant_id` bigint unsigned NOT NULL,
  `product_id` bigint unsigned NOT NULL,
  `attribute_id` bigint unsigned NOT NULL,
  `value_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`variant_id`,`attribute_id`),
  KEY `variant_option_values_value_index` (`attribute_id`,`value_id`),
  KEY `variant_option_values_binding_index` (`product_id`,`attribute_id`),
  KEY `variant_option_values_variant_fk` (`variant_id`,`product_id`),
  CONSTRAINT `variant_option_values_binding_fk` FOREIGN KEY (`product_id`, `attribute_id`) REFERENCES `product_attributes` (`product_id`, `attribute_id`) ON DELETE CASCADE,
  CONSTRAINT `variant_option_values_value_fk` FOREIGN KEY (`attribute_id`, `value_id`) REFERENCES `attribute_values` (`attribute_id`, `id`),
  CONSTRAINT `variant_option_values_variant_fk` FOREIGN KEY (`variant_id`, `product_id`) REFERENCES `product_variants` (`id`, `product_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- wishlist_items
CREATE TABLE IF NOT EXISTS `wishlist_items` (
  `user_id` bigint unsigned NOT NULL,
  `product_id` bigint unsigned NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`,`product_id`),
  KEY `wishlist_items_product_idx` (`product_id`),
  KEY `wishlist_items_user_added_idx` (`user_id`,`created_at`),
  CONSTRAINT `wishlist_items_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `wishlist_items_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- schema_migrations
CREATE TABLE IF NOT EXISTS `schema_migrations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(190) NOT NULL,
  `checksum` char(64) NOT NULL,
  `status` varchar(10) NOT NULL DEFAULT 'applied',
  `method` varchar(10) NOT NULL DEFAULT 'run',
  `duration_ms` int unsigned NOT NULL DEFAULT 0,
  `error` text DEFAULT NULL,
  `applied_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `schema_migrations_name_unique` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Start rows
INSERT INTO `cron_tasks` (`id`, `code`, `title_key`, `title`, `script`, `params`, `schedule`, `is_enabled`, `timeout_seconds`, `next_run`, `last_run`, `last_finished_at`, `last_status`, `last_exit_code`, `last_duration_ms`, `last_output`, `running_since`, `run_requested`, `created_at`, `updated_at`) VALUES (1,'queue_work','cron_task_queue_work',NULL,'scripts/cron/queue_work.php',NULL,'* * * * *',1,300,UTC_TIMESTAMP(),NULL,NULL,NULL,NULL,NULL,NULL,NULL,0,UTC_TIMESTAMP(),UTC_TIMESTAMP());
INSERT INTO `cron_tasks` (`id`, `code`, `title_key`, `title`, `script`, `params`, `schedule`, `is_enabled`, `timeout_seconds`, `next_run`, `last_run`, `last_finished_at`, `last_status`, `last_exit_code`, `last_duration_ms`, `last_output`, `running_since`, `run_requested`, `created_at`, `updated_at`) VALUES (2,'delivery_track','cron_task_delivery_track',NULL,'scripts/cron/delivery_track.php',NULL,'*/10 * * * *',1,300,UTC_TIMESTAMP(),NULL,NULL,NULL,NULL,NULL,NULL,NULL,0,UTC_TIMESTAMP(),UTC_TIMESTAMP());
INSERT INTO `cron_tasks` (`id`, `code`, `title_key`, `title`, `script`, `params`, `schedule`, `is_enabled`, `timeout_seconds`, `next_run`, `last_run`, `last_finished_at`, `last_status`, `last_exit_code`, `last_duration_ms`, `last_output`, `running_since`, `run_requested`, `created_at`, `updated_at`) VALUES (3,'delivery_sync','cron_task_delivery_sync',NULL,'scripts/cron/delivery_sync.php',NULL,'0 3 * * *',1,900,UTC_TIMESTAMP(),NULL,NULL,NULL,NULL,NULL,NULL,NULL,0,UTC_TIMESTAMP(),UTC_TIMESTAMP());
INSERT INTO `cron_tasks` (`id`, `code`, `title_key`, `title`, `script`, `params`, `schedule`, `is_enabled`, `timeout_seconds`, `next_run`, `last_run`, `last_finished_at`, `last_status`, `last_exit_code`, `last_duration_ms`, `last_output`, `running_since`, `run_requested`, `created_at`, `updated_at`) VALUES (4,'cart_prune','cron_task_cart_prune',NULL,'scripts/cron/cart_prune.php',NULL,'30 3 * * *',1,300,UTC_TIMESTAMP(),NULL,NULL,NULL,NULL,NULL,NULL,NULL,0,UTC_TIMESTAMP(),UTC_TIMESTAMP());
INSERT INTO `cron_tasks` (`id`, `code`, `title_key`, `title`, `script`, `params`, `schedule`, `is_enabled`, `timeout_seconds`, `next_run`, `last_run`, `last_finished_at`, `last_status`, `last_exit_code`, `last_duration_ms`, `last_output`, `running_since`, `run_requested`, `created_at`, `updated_at`) VALUES (5,'orders_cancel_unpaid','cron_task_orders_cancel_unpaid',NULL,'scripts/cron/orders_cancel_unpaid.php',NULL,'*/15 * * * *',1,300,UTC_TIMESTAMP(),NULL,NULL,NULL,NULL,NULL,NULL,NULL,0,UTC_TIMESTAMP(),UTC_TIMESTAMP());
INSERT INTO `cron_tasks` (`id`, `code`, `title_key`, `title`, `script`, `params`, `schedule`, `is_enabled`, `timeout_seconds`, `next_run`, `last_run`, `last_finished_at`, `last_status`, `last_exit_code`, `last_duration_ms`, `last_output`, `running_since`, `run_requested`, `created_at`, `updated_at`) VALUES (6,'update_check','cron_task_update_check',NULL,'scripts/cron/update_check.php',NULL,CONCAT(FLOOR(RAND() * 60), ' ', 2 + FLOOR(RAND() * 3), ' * * *'),1,120,UTC_TIMESTAMP(),NULL,NULL,NULL,NULL,NULL,NULL,NULL,0,UTC_TIMESTAMP(),UTC_TIMESTAMP());
INSERT INTO `cron_tasks` (`id`, `code`, `title_key`, `title`, `script`, `params`, `schedule`, `is_enabled`, `timeout_seconds`, `next_run`, `last_run`, `last_finished_at`, `last_status`, `last_exit_code`, `last_duration_ms`, `last_output`, `running_since`, `run_requested`, `created_at`, `updated_at`) VALUES (7,'stock_journal_prune','cron_task_stock_journal_prune',NULL,'scripts/cron/stock_journal_prune.php',NULL,'45 3 * * *',1,900,UTC_TIMESTAMP(),NULL,NULL,NULL,NULL,NULL,NULL,NULL,0,UTC_TIMESTAMP(),UTC_TIMESTAMP());
INSERT INTO `currencies` (`code`, `name`, `symbol`, `symbol_position`, `symbol_space`, `decimal_separator`, `thousands_separator`, `decimals`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES ('USD','US Dollar','$','before',0,'.',',',2,1,0,UTC_TIMESTAMP(),UTC_TIMESTAMP());
INSERT INTO `stock_locations` (`id`, `code`, `name`, `address`, `is_default`, `is_active`, `priority`, `external_id`, `created_at`, `updated_at`) VALUES (1,'main','',NULL,1,1,0,NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP());
INSERT INTO `tax_classes` (`id`, `name`, `is_default`, `sort_order`, `created_at`, `updated_at`) VALUES (1,'Standard',1,0,UTC_TIMESTAMP(),UTC_TIMESTAMP());

-- Demo data
INSERT INTO `attribute_groups` (`id`, `name`, `sort_order`, `created_at`, `updated_at`) VALUES (1,'Screen',0,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_groups` (`id`, `name`, `sort_order`, `created_at`, `updated_at`) VALUES (2,'Memory and power',1,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_groups` (`id`, `name`, `sort_order`, `created_at`, `updated_at`) VALUES (3,'Connectivity',2,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_groups` (`id`, `name`, `sort_order`, `created_at`, `updated_at`) VALUES (4,'General',3,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (1,1,'led','LED',NULL,10,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (2,1,'qled','QLED',NULL,20,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (3,1,'oled','OLED',NULL,30,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (4,6,'64-gb','64 GB',NULL,10,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (5,6,'128-gb','128 GB',NULL,20,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (6,6,'256-gb','256 GB',NULL,30,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (7,7,'wi-fi','Wi-Fi',NULL,10,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (8,7,'bluetooth','Bluetooth',NULL,20,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (9,7,'nfc','NFC',NULL,30,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (10,7,'hdmi','HDMI',NULL,40,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (11,7,'usb-c','USB-C',NULL,50,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (12,9,'over-ear','Over-ear',NULL,10,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (13,9,'in-ear','In-ear',NULL,20,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (14,10,'black','Black',NULL,10,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (15,10,'white','White',NULL,20,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (16,10,'blue','Blue',NULL,30,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (17,10,'gray','Gray',NULL,40,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attribute_values` (`id`, `attribute_id`, `code`, `label`, `swatch`, `sort_order`, `created_at`, `updated_at`) VALUES (18,10,'green','Green',NULL,50,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attributes` (`id`, `code`, `name`, `type`, `unit`, `number_scale`, `group_id`, `is_filterable`, `sort_order`, `created_at`, `updated_at`) VALUES (1,'panel','Panel type','select',NULL,0,1,1,0,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attributes` (`id`, `code`, `name`, `type`, `unit`, `number_scale`, `group_id`, `is_filterable`, `sort_order`, `created_at`, `updated_at`) VALUES (2,'diagonal','Screen diagonal','number','in',1,1,1,1,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attributes` (`id`, `code`, `name`, `type`, `unit`, `number_scale`, `group_id`, `is_filterable`, `sort_order`, `created_at`, `updated_at`) VALUES (3,'smart','Smart TV','boolean',NULL,0,1,1,2,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attributes` (`id`, `code`, `name`, `type`, `unit`, `number_scale`, `group_id`, `is_filterable`, `sort_order`, `created_at`, `updated_at`) VALUES (4,'ram','RAM','number','GB',0,2,1,0,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attributes` (`id`, `code`, `name`, `type`, `unit`, `number_scale`, `group_id`, `is_filterable`, `sort_order`, `created_at`, `updated_at`) VALUES (5,'battery','Battery capacity','number','mAh',0,2,1,1,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attributes` (`id`, `code`, `name`, `type`, `unit`, `number_scale`, `group_id`, `is_filterable`, `sort_order`, `created_at`, `updated_at`) VALUES (6,'storage','Storage','select',NULL,0,2,1,2,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attributes` (`id`, `code`, `name`, `type`, `unit`, `number_scale`, `group_id`, `is_filterable`, `sort_order`, `created_at`, `updated_at`) VALUES (7,'connectivity','Connectivity','multiselect',NULL,0,3,1,0,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attributes` (`id`, `code`, `name`, `type`, `unit`, `number_scale`, `group_id`, `is_filterable`, `sort_order`, `created_at`, `updated_at`) VALUES (8,'wireless','Wireless','boolean',NULL,0,3,1,1,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attributes` (`id`, `code`, `name`, `type`, `unit`, `number_scale`, `group_id`, `is_filterable`, `sort_order`, `created_at`, `updated_at`) VALUES (9,'form','Form factor','select',NULL,0,4,1,0,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `attributes` (`id`, `code`, `name`, `type`, `unit`, `number_scale`, `group_id`, `is_filterable`, `sort_order`, `created_at`, `updated_at`) VALUES (10,'color','Color','select',NULL,0,4,1,1,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `brands` (`id`, `name`, `slug`, `created_at`, `updated_at`) VALUES (1,'Samsung','samsung','2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `brands` (`id`, `name`, `slug`, `created_at`, `updated_at`) VALUES (2,'Defender','defender','2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `brands` (`id`, `name`, `slug`, `created_at`, `updated_at`) VALUES (3,'Xiaomi','xiaomi','2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `brands` (`id`, `name`, `slug`, `created_at`, `updated_at`) VALUES (4,'Motorola','motorola','2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `brands` (`id`, `name`, `slug`, `created_at`, `updated_at`) VALUES (5,'Sony','sony','2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `categories` (`id`, `name`, `slug`, `parent_id`, `description`, `image`, `meta_title`, `meta_description`, `created_at`, `updated_at`, `carousel_icon`, `show_in_carousel`, `carousel_popularity`) VALUES (1,'Televisions','televisions',NULL,'Televisions receive, decode and display video and audio signals on a screen.',NULL,'Buy TVs','Televisions receive, decode and display video and audio signals on a screen.','2026-12-01 09:30:10','2026-12-01 09:30:10',NULL,0,0);
INSERT INTO `categories` (`id`, `name`, `slug`, `parent_id`, `description`, `image`, `meta_title`, `meta_description`, `created_at`, `updated_at`, `carousel_icon`, `show_in_carousel`, `carousel_popularity`) VALUES (2,'Smartphones','smartphones',NULL,'Smartphones combine a mobile phone with a pocket computer.',NULL,'Buy smartphones','Smartphones combine a mobile phone with a pocket computer.','2026-12-01 09:30:10','2026-12-01 09:30:10',NULL,0,0);
INSERT INTO `categories` (`id`, `name`, `slug`, `parent_id`, `description`, `image`, `meta_title`, `meta_description`, `created_at`, `updated_at`, `carousel_icon`, `show_in_carousel`, `carousel_popularity`) VALUES (3,'Headphones','headphones',NULL,'Headphones are personal audio devices for music, calls and games.',NULL,'Buy headphones','Headphones are personal audio devices for music, calls and games.','2026-12-01 09:30:10','2026-12-01 09:30:10',NULL,0,0);
INSERT INTO `categories` (`id`, `name`, `slug`, `parent_id`, `description`, `image`, `meta_title`, `meta_description`, `created_at`, `updated_at`, `carousel_icon`, `show_in_carousel`, `carousel_popularity`) VALUES (4,'Samsung TVs','samsung-tvs',1,'A wide selection of Samsung TVs.',NULL,'Buy a Samsung TV','A wide selection of Samsung TVs.','2026-12-01 09:30:10','2026-12-01 09:30:10',NULL,0,0);
INSERT INTO `categories` (`id`, `name`, `slug`, `parent_id`, `description`, `image`, `meta_title`, `meta_description`, `created_at`, `updated_at`, `carousel_icon`, `show_in_carousel`, `carousel_popularity`) VALUES (5,'Xiaomi phones','xiaomi-phones',2,'Xiaomi phones at a reasonable price.',NULL,'Buy Xiaomi phones','Xiaomi phones at a reasonable price.','2026-12-01 09:30:10','2026-12-01 09:30:10',NULL,0,0);
INSERT INTO `categories` (`id`, `name`, `slug`, `parent_id`, `description`, `image`, `meta_title`, `meta_description`, `created_at`, `updated_at`, `carousel_icon`, `show_in_carousel`, `carousel_popularity`) VALUES (6,'Motorola phones','motorola-phones',2,'Motorola smartphones.',NULL,'Buy Motorola phones','Motorola smartphones.','2026-12-01 09:30:10','2026-12-01 09:30:10',NULL,0,0);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (1,1,0);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (1,2,1);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (1,3,2);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (1,7,3);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (1,10,4);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (2,2,0);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (2,4,1);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (2,5,2);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (2,6,3);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (2,7,4);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (2,10,5);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (3,7,2);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (3,8,0);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (3,9,1);
INSERT INTO `category_attributes` (`category_id`, `attribute_id`, `sort_order`) VALUES (3,10,3);
INSERT INTO `content_pages` (`id`, `title`, `slug`, `group_name`, `content`, `meta_title`, `meta_description`, `sort_order`, `is_published`, `created_at`, `updated_at`) VALUES (1,'About us','about-us','','<p>This is a demo page. Tell your customers who you are, what you sell and why they can trust your shop. Edit or delete this page in the admin panel.</p>','About us',NULL,1,1,'2026-12-01 09:30:11','2026-12-01 09:30:11');
INSERT INTO `content_pages` (`id`, `title`, `slug`, `group_name`, `content`, `meta_title`, `meta_description`, `sort_order`, `is_published`, `created_at`, `updated_at`) VALUES (2,'Privacy policy','privacy-policy','','<p>Demo text. Describe which personal data your shop collects, why, how long it is stored and how a customer can ask to delete it. Replace this text with a policy that fits your business and your local law.</p>','Privacy policy',NULL,2,1,'2026-12-01 09:30:11','2026-12-01 09:30:11');
INSERT INTO `content_pages` (`id`, `title`, `slug`, `group_name`, `content`, `meta_title`, `meta_description`, `sort_order`, `is_published`, `created_at`, `updated_at`) VALUES (3,'Public offer','public-offer','','<p>Demo text. Describe the terms of ordering, payment, delivery and returns here. Replace this text with an agreement that fits your business and your local law.</p>','Public offer',NULL,3,1,'2026-12-01 09:30:11','2026-12-01 09:30:11');
INSERT INTO `delivery_methods` (`id`, `name`, `description`, `carrier`, `pickup_address`, `price`, `sort_order`, `is_enabled`, `created_at`, `updated_at`) VALUES (1,'Store pickup','Pick up your order at our store','pickup','123 Main Street',0.00,1,1,'2026-12-01 09:30:11','2026-12-01 09:30:11');
INSERT INTO `payment_methods` (`id`, `name`, `description`, `gateway`, `sort_order`, `is_enabled`, `created_at`, `updated_at`) VALUES (1,'Pay on receipt','Pay when you receive the order','offline',1,1,'2026-12-01 09:30:11','2026-12-01 09:30:11');
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (1,1,1);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (1,7,7);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (1,7,8);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (1,7,10);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (1,7,11);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (2,1,1);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (2,7,7);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (2,7,10);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (3,1,2);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (3,7,7);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (3,7,8);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (3,7,10);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (3,7,11);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (4,9,12);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (5,7,8);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (5,7,11);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (5,9,12);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (6,7,7);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (6,7,8);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (6,7,11);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (7,7,7);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (7,7,8);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (7,7,9);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (7,7,11);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (8,7,7);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (8,7,8);
INSERT INTO `product_attribute_choices` (`product_id`, `attribute_id`, `value_id`) VALUES (8,7,9);
INSERT INTO `product_attribute_flags` (`product_id`, `attribute_id`, `value`) VALUES (1,3,1);
INSERT INTO `product_attribute_flags` (`product_id`, `attribute_id`, `value`) VALUES (2,3,1);
INSERT INTO `product_attribute_flags` (`product_id`, `attribute_id`, `value`) VALUES (3,3,1);
INSERT INTO `product_attribute_flags` (`product_id`, `attribute_id`, `value`) VALUES (4,8,0);
INSERT INTO `product_attribute_flags` (`product_id`, `attribute_id`, `value`) VALUES (5,8,1);
INSERT INTO `product_attribute_numbers` (`product_id`, `attribute_id`, `value`) VALUES (1,2,55.000000);
INSERT INTO `product_attribute_numbers` (`product_id`, `attribute_id`, `value`) VALUES (2,2,42.000000);
INSERT INTO `product_attribute_numbers` (`product_id`, `attribute_id`, `value`) VALUES (3,2,65.000000);
INSERT INTO `product_attribute_numbers` (`product_id`, `attribute_id`, `value`) VALUES (6,2,6.500000);
INSERT INTO `product_attribute_numbers` (`product_id`, `attribute_id`, `value`) VALUES (6,4,4.000000);
INSERT INTO `product_attribute_numbers` (`product_id`, `attribute_id`, `value`) VALUES (6,5,5000.000000);
INSERT INTO `product_attribute_numbers` (`product_id`, `attribute_id`, `value`) VALUES (7,2,6.700000);
INSERT INTO `product_attribute_numbers` (`product_id`, `attribute_id`, `value`) VALUES (7,4,8.000000);
INSERT INTO `product_attribute_numbers` (`product_id`, `attribute_id`, `value`) VALUES (7,5,5000.000000);
INSERT INTO `product_attribute_numbers` (`product_id`, `attribute_id`, `value`) VALUES (8,2,6.900000);
INSERT INTO `product_attribute_numbers` (`product_id`, `attribute_id`, `value`) VALUES (8,4,4.000000);
INSERT INTO `product_attribute_numbers` (`product_id`, `attribute_id`, `value`) VALUES (8,5,5200.000000);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (1,1,'static',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (1,2,'static',1);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (1,3,'static',2);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (1,7,'static',3);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (2,1,'static',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (2,2,'static',1);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (2,3,'static',2);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (2,7,'static',3);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (3,1,'static',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (3,2,'static',1);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (3,3,'static',2);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (3,7,'static',3);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (4,8,'static',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (4,9,'static',1);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (4,10,'option',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (5,7,'static',2);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (5,8,'static',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (5,9,'static',1);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (5,10,'option',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (6,2,'static',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (6,4,'static',1);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (6,5,'static',2);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (6,6,'option',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (6,7,'static',3);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (6,10,'option',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (7,2,'static',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (7,4,'static',1);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (7,5,'static',2);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (7,6,'option',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (7,7,'static',3);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (7,10,'option',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (8,2,'static',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (8,4,'static',1);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (8,5,'static',2);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (8,6,'option',0);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (8,7,'static',3);
INSERT INTO `product_attributes` (`product_id`, `attribute_id`, `role`, `sort_order`) VALUES (8,10,'option',0);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (1,1,1,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (1,2,0,55.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (1,3,0,1.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (1,7,7,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (1,7,8,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (1,7,10,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (1,7,11,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (2,1,1,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (2,2,0,42.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (2,3,0,1.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (2,7,7,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (2,7,10,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (3,1,2,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (3,2,0,65.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (3,3,0,1.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (3,7,7,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (3,7,8,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (3,7,10,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (3,7,11,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (4,8,0,0.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (4,9,12,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (4,10,14,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (4,10,15,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (4,10,16,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (5,7,8,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (5,7,11,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (5,8,0,1.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (5,9,12,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (5,10,14,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (5,10,15,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (5,10,16,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (6,2,0,6.500000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (6,4,0,4.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (6,5,0,5000.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (6,6,4,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (6,6,5,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (6,7,7,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (6,7,8,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (6,7,11,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (6,10,16,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (6,10,17,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (7,2,0,6.700000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (7,4,0,8.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (7,5,0,5000.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (7,6,5,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (7,6,6,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (7,7,7,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (7,7,8,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (7,7,9,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (7,7,11,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (7,10,14,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (7,10,18,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (8,2,0,6.900000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (8,4,0,4.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (8,5,0,5200.000000);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (8,6,5,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (8,6,6,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (8,7,7,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (8,7,8,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (8,7,9,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (8,10,14,NULL);
INSERT INTO `product_facets` (`product_id`, `attribute_id`, `value_id`, `value_number`) VALUES (8,10,18,NULL);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (4,10,14,0.00,10);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (4,10,15,2.00,20);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (4,10,16,2.00,30);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (5,10,14,0.00,10);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (5,10,15,0.00,20);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (5,10,16,5.00,30);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (6,6,4,0.00,10);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (6,6,5,15.00,20);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (6,10,16,0.00,10);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (6,10,17,0.00,20);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (7,6,5,0.00,10);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (7,6,6,20.00,20);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (7,10,14,0.00,10);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (7,10,18,0.00,20);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (8,6,5,0.00,10);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (8,6,6,25.00,20);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (8,10,14,0.00,20);
INSERT INTO `product_option_values` (`product_id`, `attribute_id`, `value_id`, `price_delta`, `sort_order`) VALUES (8,10,18,0.00,10);
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (1,1,'TV-SAM-UE55DU7100','da39a3ee5e6b4b0d3255bfef95601890afd80709',499.00,599.00,6,1,0,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (2,2,'TV-SAM-42FHD','da39a3ee5e6b4b0d3255bfef95601890afd80709',329.00,NULL,10,1,0,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (3,3,'TV-SAM-65QLED','da39a3ee5e6b4b0d3255bfef95601890afd80709',899.00,NULL,4,1,0,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (4,4,'SKU-4-BLACK','a10105f630e51c3180b0a26fc93c8073f6106e7f',29.99,NULL,20,1,0,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (5,4,'SKU-4-WHITE','117c83232176f77de38afb54ca7aa044aca7cc4e',31.99,NULL,20,1,1,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (6,4,'SKU-4-BLUE','dabc7a05589e52d7d6e2e10c906422f4db200464',31.99,NULL,20,1,2,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (7,5,'SKU-5-BLACK','a10105f630e51c3180b0a26fc93c8073f6106e7f',59.00,69.00,15,1,0,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (8,5,'SKU-5-WHITE','117c83232176f77de38afb54ca7aa044aca7cc4e',59.00,69.00,15,1,1,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (9,5,'SKU-5-BLUE','dabc7a05589e52d7d6e2e10c906422f4db200464',64.00,74.00,15,1,2,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (10,6,'SKU-6-64GB-BLUE','f757f83c47f07abafd505eade01c25947a6912aa',119.00,NULL,12,1,0,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (11,6,'SKU-6-64GB-GRAY','68f6fc4b159ba04379dfc123fc83fe0ff0052eb3',119.00,NULL,12,1,1,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (12,6,'SKU-6-128GB-BLUE','2338dd4d2ae6b806b4101c4465c736adeb696574',134.00,NULL,12,1,2,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (13,6,'SKU-6-128GB-GRAY','36702bc04becf370799c13c729273a4979eb151d',134.00,NULL,12,1,3,'2026-12-01 09:30:10','2026-12-01 09:30:10');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (14,7,'SKU-7-128GB-BLACK','0751121557d4d66bd27ef1abcab4ef50ef14e01f',199.00,NULL,8,1,0,'2026-12-01 09:30:10','2026-12-01 09:30:11');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (15,7,'SKU-7-128GB-GREEN','089162b1f97456ab0ce4221a6eb3d9f78c8c9884',199.00,NULL,8,1,1,'2026-12-01 09:30:11','2026-12-01 09:30:11');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (16,7,'SKU-7-256GB-BLACK','6d74121817473893486f3da5456d434e19b95021',219.00,NULL,8,1,2,'2026-12-01 09:30:11','2026-12-01 09:30:11');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (17,7,'SKU-7-256GB-GREEN','1b2f416d4992bcf9e5cb24f8a9f361a421a547f9',219.00,NULL,8,1,3,'2026-12-01 09:30:11','2026-12-01 09:30:11');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (18,8,'SKU-8-128GB-GREEN','089162b1f97456ab0ce4221a6eb3d9f78c8c9884',149.00,169.00,9,1,0,'2026-12-01 09:30:11','2026-12-01 09:30:11');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (19,8,'SKU-8-128GB-BLACK','0751121557d4d66bd27ef1abcab4ef50ef14e01f',149.00,169.00,9,1,1,'2026-12-01 09:30:11','2026-12-01 09:30:11');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (20,8,'SKU-8-256GB-GREEN','1b2f416d4992bcf9e5cb24f8a9f361a421a547f9',174.00,194.00,9,1,2,'2026-12-01 09:30:11','2026-12-01 09:30:11');
INSERT INTO `product_variants` (`id`, `product_id`, `sku`, `options_hash`, `price`, `old_price`, `stock`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES (21,8,'SKU-8-256GB-BLACK','6d74121817473893486f3da5456d434e19b95021',174.00,194.00,9,1,3,'2026-12-01 09:30:11','2026-12-01 09:30:11');
INSERT INTO `products` (`id`, `name`, `slug`, `description`, `meta_title`, `meta_description`, `price`, `old_price`, `base_price`, `base_old_price`, `stock`, `has_options`, `category_id`, `brand_id`, `tax_class_id`, `weight_kg`, `length_cm`, `width_cm`, `height_cm`, `hs_code`, `origin_country`, `customs_description`, `created_at`, `updated_at`, `is_hit`, `is_sale`, `is_new`, `is_recommended`, `promo_at`) VALUES (1,'Samsung UE55DU7100 55\" 4K Smart TV','samsung-ue55du7100-55-4k-smart-tv','<p>55\" 4K UHD (3840x2160) LED TV with Crystal Processor 4K, HDR10+, Wi-Fi, Bluetooth and Tizen smart platform.</p><ul><li>Screen diagonal: 55\"</li><li>Resolution: 4K UHD</li><li>HDMI x3, USB x2</li></ul>','Samsung UE55DU7100 55\" 4K Smart TV','55\" 4K UHD (3840x2160) LED TV with Crystal Processor 4K, HDR10+, Wi-Fi, Bluetooth and Tizen smart platform.Screen diagonal: 55\"Resolution: 4K UHDHDMI ',499.00,599.00,499.00,599.00,6,0,4,1,NULL,11.600,123.00,25.00,77.00,NULL,NULL,NULL,'2026-12-01 09:30:10','2026-12-01 09:30:10',1,1,0,0,NULL);
INSERT INTO `products` (`id`, `name`, `slug`, `description`, `meta_title`, `meta_description`, `price`, `old_price`, `base_price`, `base_old_price`, `stock`, `has_options`, `category_id`, `brand_id`, `tax_class_id`, `weight_kg`, `length_cm`, `width_cm`, `height_cm`, `hs_code`, `origin_country`, `customs_description`, `created_at`, `updated_at`, `is_hit`, `is_sale`, `is_new`, `is_recommended`, `promo_at`) VALUES (2,'Samsung 42\" Smart TV Full HD','samsung-42-smart-tv-full-hd','<p>A 42-inch smart TV with Wi-Fi, a digital tuner and HDMI. Stream your favourite shows and connect consoles or a soundbar.</p>','Samsung 42\" Smart TV Full HD','A 42-inch smart TV with Wi-Fi, a digital tuner and HDMI. Stream your favourite shows and connect consoles or a soundbar.',329.00,NULL,329.00,NULL,10,0,4,1,NULL,9.000,95.00,22.00,60.00,NULL,NULL,NULL,'2026-12-01 09:30:10','2026-12-01 09:30:10',0,0,0,0,NULL);
INSERT INTO `products` (`id`, `name`, `slug`, `description`, `meta_title`, `meta_description`, `price`, `old_price`, `base_price`, `base_old_price`, `stock`, `has_options`, `category_id`, `brand_id`, `tax_class_id`, `weight_kg`, `length_cm`, `width_cm`, `height_cm`, `hs_code`, `origin_country`, `customs_description`, `created_at`, `updated_at`, `is_hit`, `is_sale`, `is_new`, `is_recommended`, `promo_at`) VALUES (3,'Samsung 65\" QLED 4K Smart TV','samsung-65-qled-4k-smart-tv','<p>65\" QLED 4K TV with Quantum Dot colour, a 120 Hz panel, Wi-Fi, Bluetooth and a slim metal frame.</p>','Samsung 65\" QLED 4K Smart TV','65\" QLED 4K TV with Quantum Dot colour, a 120 Hz panel, Wi-Fi, Bluetooth and a slim metal frame.',899.00,NULL,899.00,NULL,4,0,4,1,NULL,24.500,145.00,28.00,90.00,NULL,NULL,NULL,'2026-12-01 09:30:10','2026-12-01 09:30:10',0,0,1,1,NULL);
INSERT INTO `products` (`id`, `name`, `slug`, `description`, `meta_title`, `meta_description`, `price`, `old_price`, `base_price`, `base_old_price`, `stock`, `has_options`, `category_id`, `brand_id`, `tax_class_id`, `weight_kg`, `length_cm`, `width_cm`, `height_cm`, `hs_code`, `origin_country`, `customs_description`, `created_at`, `updated_at`, `is_hit`, `is_sale`, `is_new`, `is_recommended`, `promo_at`) VALUES (4,'Defender Gryphon HN-751 Headphones','defender-gryphon-hn-751-headphones','<p>Wired stereo over-ear headphones with a soft headband, 40 mm drivers and an inline microphone.</p>','Defender Gryphon HN-751 Headphones','Wired stereo over-ear headphones with a soft headband, 40 mm drivers and an inline microphone.',29.99,NULL,29.99,NULL,60,1,3,2,NULL,0.320,NULL,NULL,NULL,NULL,NULL,NULL,'2026-12-01 09:30:10','2026-12-01 09:30:10',1,0,0,0,NULL);
INSERT INTO `products` (`id`, `name`, `slug`, `description`, `meta_title`, `meta_description`, `price`, `old_price`, `base_price`, `base_old_price`, `stock`, `has_options`, `category_id`, `brand_id`, `tax_class_id`, `weight_kg`, `length_cm`, `width_cm`, `height_cm`, `hs_code`, `origin_country`, `customs_description`, `created_at`, `updated_at`, `is_hit`, `is_sale`, `is_new`, `is_recommended`, `promo_at`) VALUES (5,'Sony WH-CH520 Wireless Headphones','sony-wh-ch520-wireless-headphones','<p>Lightweight wireless on-ear headphones with Bluetooth, a built-in microphone and up to 50 hours of battery life.</p>','Sony WH-CH520 Wireless Headphones','Lightweight wireless on-ear headphones with Bluetooth, a built-in microphone and up to 50 hours of battery life.',59.00,69.00,59.00,69.00,45,1,3,5,NULL,0.147,NULL,NULL,NULL,NULL,NULL,NULL,'2026-12-01 09:30:10','2026-12-01 09:30:10',0,1,1,0,NULL);
INSERT INTO `products` (`id`, `name`, `slug`, `description`, `meta_title`, `meta_description`, `price`, `old_price`, `base_price`, `base_old_price`, `stock`, `has_options`, `category_id`, `brand_id`, `tax_class_id`, `weight_kg`, `length_cm`, `width_cm`, `height_cm`, `hs_code`, `origin_country`, `customs_description`, `created_at`, `updated_at`, `is_hit`, `is_sale`, `is_new`, `is_recommended`, `promo_at`) VALUES (6,'Xiaomi Redmi 9A Smartphone','xiaomi-redmi-9a-smartphone','<p>6.53\" IPS display, MediaTek Helio G25, 5000 mAh battery and a 13 MP camera.</p>','Xiaomi Redmi 9A Smartphone','6.53\" IPS display, MediaTek Helio G25, 5000 mAh battery and a 13 MP camera.',119.00,NULL,119.00,NULL,48,1,5,3,NULL,0.194,NULL,NULL,NULL,NULL,NULL,NULL,'2026-12-01 09:30:10','2026-12-01 09:30:10',0,0,0,0,NULL);
INSERT INTO `products` (`id`, `name`, `slug`, `description`, `meta_title`, `meta_description`, `price`, `old_price`, `base_price`, `base_old_price`, `stock`, `has_options`, `category_id`, `brand_id`, `tax_class_id`, `weight_kg`, `length_cm`, `width_cm`, `height_cm`, `hs_code`, `origin_country`, `customs_description`, `created_at`, `updated_at`, `is_hit`, `is_sale`, `is_new`, `is_recommended`, `promo_at`) VALUES (7,'Xiaomi Redmi Note 13 Smartphone','xiaomi-redmi-note-13-smartphone','<p>6.67\" AMOLED 120 Hz display, 108 MP main camera, 5000 mAh battery with fast charging and NFC.</p>','Xiaomi Redmi Note 13 Smartphone','6.67\" AMOLED 120 Hz display, 108 MP main camera, 5000 mAh battery with fast charging and NFC.',199.00,NULL,199.00,NULL,32,1,5,3,NULL,0.188,NULL,NULL,NULL,NULL,NULL,NULL,'2026-12-01 09:30:10','2026-12-01 09:30:11',0,0,1,1,NULL);
INSERT INTO `products` (`id`, `name`, `slug`, `description`, `meta_title`, `meta_description`, `price`, `old_price`, `base_price`, `base_old_price`, `stock`, `has_options`, `category_id`, `brand_id`, `tax_class_id`, `weight_kg`, `length_cm`, `width_cm`, `height_cm`, `hs_code`, `origin_country`, `customs_description`, `created_at`, `updated_at`, `is_hit`, `is_sale`, `is_new`, `is_recommended`, `promo_at`) VALUES (8,'Motorola G06 Smartphone','motorola-g06-smartphone','<p>6.88\" 120 Hz display, 5200 mAh battery, 4 GB RAM and a dual camera.</p>','Motorola G06 Smartphone','6.88\" 120 Hz display, 5200 mAh battery, 4 GB RAM and a dual camera.',149.00,169.00,149.00,169.00,36,1,6,4,NULL,0.194,NULL,NULL,NULL,NULL,NULL,NULL,'2026-12-01 09:30:11','2026-12-01 09:30:11',0,1,0,0,NULL);
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('appearance.block.home.top.enabled','1','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('appearance.block.product.similar.enabled','1','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('delivery.countries','US,GB,DE,UA,PL','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('delivery.country_choice','0','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('delivery.default_country','US','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('delivery.include_cost','1','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('general.copyright','© {year} CoreCommerce Demo. All rights reserved.','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('general.currency','USD','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('general.default_locale','en','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('general.dimension_unit','cm','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('general.locale_admin_only','0','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('general.locales','en,uk,de','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('general.slogan','Your international e-commerce platform','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('general.status','release','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('general.store_name','CoreCommerce Demo','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('general.timezone','UTC','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('general.weight_unit','kg','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('media.keep_proportions','1','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('media.large_height','1600','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('media.large_width','1600','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('media.medium_height','800','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('media.medium_width','800','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('media.quality','82','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('media.thumb_height','200','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('media.thumb_width','200','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('media.watermark_enabled','0','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('seo.home.description','A demo shop of the CoreCommerce platform.','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('seo.home.title','CoreCommerce Demo: welcome to our store','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('tax.enabled','0','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('tax.prices_include','0','2026-12-01 09:30:11');
INSERT INTO `settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('theme.active','minimal','2026-12-01 09:30:11');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (1,6,0,'2026-12-01 09:30:10');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (2,10,0,'2026-12-01 09:30:10');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (3,4,0,'2026-12-01 09:30:10');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (4,20,0,'2026-12-01 09:30:10');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (5,20,0,'2026-12-01 09:30:10');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (6,20,0,'2026-12-01 09:30:10');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (7,15,0,'2026-12-01 09:30:10');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (8,15,0,'2026-12-01 09:30:10');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (9,15,0,'2026-12-01 09:30:10');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (10,12,0,'2026-12-01 09:30:10');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (11,12,0,'2026-12-01 09:30:10');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (12,12,0,'2026-12-01 09:30:10');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (13,12,0,'2026-12-01 09:30:10');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (14,8,0,'2026-12-01 09:30:11');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (15,8,0,'2026-12-01 09:30:11');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (16,8,0,'2026-12-01 09:30:11');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (17,8,0,'2026-12-01 09:30:11');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (18,9,0,'2026-12-01 09:30:11');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (19,9,0,'2026-12-01 09:30:11');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (20,9,0,'2026-12-01 09:30:11');
INSERT INTO `stock_items` (`variant_id`, `on_hand`, `reserved`, `updated_at`) VALUES (21,9,0,'2026-12-01 09:30:11');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,1,6,'2026-12-01 09:30:10');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,2,10,'2026-12-01 09:30:10');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,3,4,'2026-12-01 09:30:10');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,4,20,'2026-12-01 09:30:10');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,5,20,'2026-12-01 09:30:10');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,6,20,'2026-12-01 09:30:10');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,7,15,'2026-12-01 09:30:10');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,8,15,'2026-12-01 09:30:10');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,9,15,'2026-12-01 09:30:10');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,10,12,'2026-12-01 09:30:10');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,11,12,'2026-12-01 09:30:10');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,12,12,'2026-12-01 09:30:10');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,13,12,'2026-12-01 09:30:10');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,14,8,'2026-12-01 09:30:11');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,15,8,'2026-12-01 09:30:11');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,16,8,'2026-12-01 09:30:11');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,17,8,'2026-12-01 09:30:11');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,18,9,'2026-12-01 09:30:11');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,19,9,'2026-12-01 09:30:11');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,20,9,'2026-12-01 09:30:11');
INSERT INTO `stock_location_items` (`location_id`, `variant_id`, `on_hand`, `updated_at`) VALUES (1,21,9,'2026-12-01 09:30:11');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (1,1,'TV-SAM-UE55DU7100','correction',1,6,6,0,NULL,NULL,NULL,'2026-12-01 09:30:10');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (2,2,'TV-SAM-42FHD','correction',1,10,10,0,NULL,NULL,NULL,'2026-12-01 09:30:10');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (3,3,'TV-SAM-65QLED','correction',1,4,4,0,NULL,NULL,NULL,'2026-12-01 09:30:10');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (4,4,'SKU-4-BLACK','correction',1,20,20,0,NULL,NULL,NULL,'2026-12-01 09:30:10');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (5,5,'SKU-4-WHITE','correction',1,20,20,0,NULL,NULL,NULL,'2026-12-01 09:30:10');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (6,6,'SKU-4-BLUE','correction',1,20,20,0,NULL,NULL,NULL,'2026-12-01 09:30:10');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (7,7,'SKU-5-BLACK','correction',1,15,15,0,NULL,NULL,NULL,'2026-12-01 09:30:10');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (8,8,'SKU-5-WHITE','correction',1,15,15,0,NULL,NULL,NULL,'2026-12-01 09:30:10');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (9,9,'SKU-5-BLUE','correction',1,15,15,0,NULL,NULL,NULL,'2026-12-01 09:30:10');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (10,10,'SKU-6-64GB-BLUE','correction',1,12,12,0,NULL,NULL,NULL,'2026-12-01 09:30:10');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (11,11,'SKU-6-64GB-GRAY','correction',1,12,12,0,NULL,NULL,NULL,'2026-12-01 09:30:10');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (12,12,'SKU-6-128GB-BLUE','correction',1,12,12,0,NULL,NULL,NULL,'2026-12-01 09:30:10');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (13,13,'SKU-6-128GB-GRAY','correction',1,12,12,0,NULL,NULL,NULL,'2026-12-01 09:30:10');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (14,14,'SKU-7-128GB-BLACK','correction',1,8,8,0,NULL,NULL,NULL,'2026-12-01 09:30:11');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (15,15,'SKU-7-128GB-GREEN','correction',1,8,8,0,NULL,NULL,NULL,'2026-12-01 09:30:11');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (16,16,'SKU-7-256GB-BLACK','correction',1,8,8,0,NULL,NULL,NULL,'2026-12-01 09:30:11');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (17,17,'SKU-7-256GB-GREEN','correction',1,8,8,0,NULL,NULL,NULL,'2026-12-01 09:30:11');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (18,18,'SKU-8-128GB-GREEN','correction',1,9,9,0,NULL,NULL,NULL,'2026-12-01 09:30:11');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (19,19,'SKU-8-128GB-BLACK','correction',1,9,9,0,NULL,NULL,NULL,'2026-12-01 09:30:11');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (20,20,'SKU-8-256GB-GREEN','correction',1,9,9,0,NULL,NULL,NULL,'2026-12-01 09:30:11');
INSERT INTO `stock_movements` (`id`, `variant_id`, `sku`, `type`, `location_id`, `quantity`, `on_hand_after`, `reserved_after`, `comment`, `reference`, `user_id`, `created_at`) VALUES (21,21,'SKU-8-256GB-BLACK','correction',1,9,9,0,NULL,NULL,NULL,'2026-12-01 09:30:11');
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (4,4,10,14);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (5,4,10,15);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (6,4,10,16);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (7,5,10,14);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (8,5,10,15);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (9,5,10,16);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (10,6,6,4);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (10,6,10,16);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (11,6,6,4);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (11,6,10,17);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (12,6,6,5);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (12,6,10,16);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (13,6,6,5);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (13,6,10,17);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (14,7,6,5);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (14,7,10,14);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (15,7,6,5);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (15,7,10,18);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (16,7,6,6);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (16,7,10,14);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (17,7,6,6);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (17,7,10,18);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (18,8,6,5);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (18,8,10,18);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (19,8,6,5);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (19,8,10,14);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (20,8,6,6);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (20,8,10,18);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (21,8,6,6);
INSERT INTO `variant_option_values` (`variant_id`, `product_id`, `attribute_id`, `value_id`) VALUES (21,8,10,14);

-- Demo pictures: neutral placeholders (files in public/uploads), replace them with your own in the admin panel.
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '842b3f68ce35e854d41a049806cb08fe', 0, 1 FROM `products` WHERE `slug` = 'samsung-ue55du7100-55-4k-smart-tv';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, 'f7bc717a705880b1239451a45441e6a1', 1, 0 FROM `products` WHERE `slug` = 'samsung-ue55du7100-55-4k-smart-tv';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '2169a5a521ceffa736c8d3df805ab4bc', 0, 1 FROM `products` WHERE `slug` = 'samsung-42-smart-tv-full-hd';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '8f78160a30f4f9bcd14e50abe9d79203', 1, 0 FROM `products` WHERE `slug` = 'samsung-42-smart-tv-full-hd';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '3615279564c584f86cb7f90bd334f92d', 0, 1 FROM `products` WHERE `slug` = 'samsung-65-qled-4k-smart-tv';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '4ff926db7e534de302f403d2b3cc5bd0', 1, 0 FROM `products` WHERE `slug` = 'samsung-65-qled-4k-smart-tv';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '4c54527f4da500d7f07ea1e7aee8141d', 0, 1 FROM `products` WHERE `slug` = 'defender-gryphon-hn-751-headphones';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '5e622320425aa0a327c32465c36677ec', 1, 0 FROM `products` WHERE `slug` = 'defender-gryphon-hn-751-headphones';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '65647ad4ca97bca37f136c801e048659', 0, 1 FROM `products` WHERE `slug` = 'sony-wh-ch520-wireless-headphones';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '8e7cba491d4305dd56182a98c2677c34', 1, 0 FROM `products` WHERE `slug` = 'sony-wh-ch520-wireless-headphones';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '818403d1571678977182addd27488d90', 0, 1 FROM `products` WHERE `slug` = 'xiaomi-redmi-9a-smartphone';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '8c31a58ca0ad27a2cb7931e25333b16d', 1, 0 FROM `products` WHERE `slug` = 'xiaomi-redmi-9a-smartphone';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '872bb8b77a548367f3d86ff379a08e9f', 0, 1 FROM `products` WHERE `slug` = 'xiaomi-redmi-note-13-smartphone';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, 'ad0e855ce5ab010e279078b3feb68c0b', 1, 0 FROM `products` WHERE `slug` = 'xiaomi-redmi-note-13-smartphone';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '59f8750f89f84aac5ec7c76380a9445c', 0, 1 FROM `products` WHERE `slug` = 'motorola-g06-smartphone';
INSERT INTO `product_images` (`product_id`, `filename`, `sort_order`, `is_main`) SELECT `id`, '0b9799b39586022ac360ccda7d30c4db', 1, 0 FROM `products` WHERE `slug` = 'motorola-g06-smartphone';
UPDATE `categories` SET `image` = 'categories/ca185b635dbbdda2e68b8328803f987f.webp', `carousel_icon` = 'category-icons/e308ca86f88b36d49c2894f55642e54e.webp', `show_in_carousel` = 1, `carousel_popularity` = 100 WHERE `slug` = 'televisions';
UPDATE `categories` SET `image` = 'categories/b47ab41ec1c1e2df229e60db97555c64.webp', `carousel_icon` = 'category-icons/f7ce5207f5190a2fde687ff9229268ec.webp', `show_in_carousel` = 1, `carousel_popularity` = 99 WHERE `slug` = 'smartphones';
UPDATE `categories` SET `image` = 'categories/739570274ef4d34e3ed6e0236d823464.webp', `carousel_icon` = 'category-icons/4ac44d48433b819dc071491f9f8c7cc6.webp', `show_in_carousel` = 1, `carousel_popularity` = 98 WHERE `slug` = 'headphones';
UPDATE `categories` SET `image` = 'categories/b9d74ec721398f6d2b2f9b509cf98eb3.webp' WHERE `slug` = 'samsung-tvs';
UPDATE `categories` SET `image` = 'categories/5ff6b65b3128c5149fa7b989e37da41f.webp' WHERE `slug` = 'xiaomi-phones';
UPDATE `categories` SET `image` = 'categories/371133672b43dd15f7a71fb447907390.webp' WHERE `slug` = 'motorola-phones';

-- content_page_translations
CREATE TABLE IF NOT EXISTS `content_page_translations` (
  `page_id` bigint unsigned NOT NULL,
  `locale` varchar(16) NOT NULL,
  `title` varchar(150) DEFAULT NULL,
  `group_name` varchar(100) DEFAULT NULL,
  `content` longtext DEFAULT NULL,
  `meta_title` varchar(255) DEFAULT NULL,
  `meta_description` varchar(500) DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`page_id`,`locale`),
  CONSTRAINT `content_page_translations_fk` FOREIGN KEY (`page_id`) REFERENCES `content_pages` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- delivery_method_translations
CREATE TABLE IF NOT EXISTS `delivery_method_translations` (
  `delivery_method_id` int unsigned NOT NULL,
  `locale` varchar(16) NOT NULL,
  `name` varchar(150) DEFAULT NULL,
  `description` varchar(500) DEFAULT NULL,
  `pickup_address` varchar(500) DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`delivery_method_id`,`locale`),
  CONSTRAINT `delivery_method_translations_fk` FOREIGN KEY (`delivery_method_id`) REFERENCES `delivery_methods` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- payment_method_translations
CREATE TABLE IF NOT EXISTS `payment_method_translations` (
  `payment_method_id` int unsigned NOT NULL,
  `locale` varchar(16) NOT NULL,
  `name` varchar(150) DEFAULT NULL,
  `description` varchar(500) DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`payment_method_id`,`locale`),
  CONSTRAINT `payment_method_translations_fk` FOREIGN KEY (`payment_method_id`) REFERENCES `payment_methods` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- home_banner_translations
CREATE TABLE IF NOT EXISTS `home_banner_translations` (
  `banner_id` int unsigned NOT NULL,
  `locale` varchar(16) NOT NULL,
  `desktop_image` char(32) DEFAULT NULL,
  `mobile_image` char(32) DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`banner_id`,`locale`),
  CONSTRAINT `home_banner_translations_fk` FOREIGN KEY (`banner_id`) REFERENCES `home_banners` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- update_log (history of System → Updates)
CREATE TABLE IF NOT EXISTS `update_log` (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  from_version VARCHAR(20) NOT NULL,
  to_version VARCHAR(20) NOT NULL,
  status VARCHAR(20) NOT NULL,
  files_new INT UNSIGNED NOT NULL DEFAULT 0,
  files_changed INT UNSIGNED NOT NULL DEFAULT 0,
  files_removed INT UNSIGNED NOT NULL DEFAULT 0,
  migrations INT UNSIGNED NOT NULL DEFAULT 0,
  modified_files TEXT NULL,
  backup_files VARCHAR(120) NULL,
  backup_db VARCHAR(190) NULL,
  error TEXT NULL,
  started_at DATETIME NOT NULL,
  finished_at DATETIME NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
