-- =====================================================
-- violity-parser schema
-- =====================================================
-- Применяется MySQL автоматически при первом старте контейнера
-- через volume mount в /docker-entrypoint-initdb.d/01-schema.sql
--
-- Миграции Laravel НЕ используются.
-- Изменения схемы: ALTER TABLE или пересоздание volume:
--   docker compose down -v && docker compose up -d
-- =====================================================

-- ----- Laravel system tables -----

CREATE TABLE IF NOT EXISTS `migrations` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `migration` VARCHAR(255) NOT NULL,
  `batch` INT NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cache` (
  `key` VARCHAR(255) NOT NULL,
  `value` MEDIUMTEXT NOT NULL,
  `expiration` INT NOT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cache_locks` (
  `key` VARCHAR(255) NOT NULL,
  `owner` VARCHAR(255) NOT NULL,
  `expiration` INT NOT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `jobs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `queue` VARCHAR(255) NOT NULL,
  `payload` LONGTEXT NOT NULL,
  `attempts` TINYINT UNSIGNED NOT NULL,
  `reserved_at` INT UNSIGNED DEFAULT NULL,
  `available_at` INT UNSIGNED NOT NULL,
  `created_at` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  KEY `jobs_queue_index` (`queue`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `failed_jobs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `uuid` VARCHAR(255) NOT NULL,
  `connection` TEXT NOT NULL,
  `queue` TEXT NOT NULL,
  `payload` LONGTEXT NOT NULL,
  `exception` LONGTEXT NOT NULL,
  `failed_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `job_batches` (
  `id` VARCHAR(255) NOT NULL,
  `name` VARCHAR(255) NOT NULL,
  `total_jobs` INT NOT NULL,
  `pending_jobs` INT NOT NULL,
  `failed_jobs` INT NOT NULL,
  `failed_job_ids` LONGTEXT NOT NULL,
  `options` MEDIUMTEXT,
  `cancelled_at` INT DEFAULT NULL,
  `created_at` INT NOT NULL,
  `finished_at` INT DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================
-- Бизнес-таблицы violity-parser
-- =====================================================

-- ----- violity_sellers — продавцы (агрегированная статистика) -----

CREATE TABLE `violity_sellers` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `seller_id` INT UNSIGNED NOT NULL COMMENT 'из URL /ua/vi{seller_id}',
  `nick` VARCHAR(100) NOT NULL,
  `url` VARCHAR(255) DEFAULT NULL,
  `rating` DECIMAL(8,2) DEFAULT NULL COMMENT 'число из скобок: Yuriy99(25.76) → 25.76',

  `lots_seen_count` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'сколько раз встречали лот этого продавца',
  `analyzed_count`  INT UNSIGNED NOT NULL DEFAULT 0,
  `skip_count`      INT UNSIGNED NOT NULL DEFAULT 0,
  `pass_count`      INT UNSIGNED NOT NULL DEFAULT 0,
  `ok_count`        INT UNSIGNED NOT NULL DEFAULT 0,
  `good_count`      INT UNSIGNED NOT NULL DEFAULT 0,
  `platinum_count`  INT UNSIGNED NOT NULL DEFAULT 0,
  `avg_base_score`  FLOAT DEFAULT NULL,

  `first_seen_at` DATETIME DEFAULT NULL,
  `last_seen_at`  DATETIME DEFAULT NULL,
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  UNIQUE KEY `violity_sellers_seller_id_unique` (`seller_id`),
  KEY `violity_sellers_rating_index` (`rating`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----- violity_auctions — лоты -----

CREATE TABLE `violity_auctions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `lot_id` BIGINT UNSIGNED NOT NULL COMMENT 'из URL /ua/{lot_id}-{slug} и article#item{lot_id}',
  `title` VARCHAR(500) NOT NULL,
  `url` VARCHAR(500) NOT NULL,
  `slug` VARCHAR(255) DEFAULT NULL COMMENT 'часть URL после {lot_id}-',

  -- цена и ставки
  `current_bid`    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'UAH; из .price_block.green .ticket .current',
  `start_price`    INT UNSIGNED DEFAULT NULL,
  `buy_now_price`  INT UNSIGNED DEFAULT NULL,
  `bid_step`       INT UNSIGNED DEFAULT NULL COMMENT 'крок ціни (мин. шаг ставки)',
  `currency`       CHAR(3) NOT NULL DEFAULT 'UAH',
  `bids_count`     INT UNSIGNED NOT NULL DEFAULT 0,
  `watchers_count` INT UNSIGNED NOT NULL DEFAULT 0,

  -- типы лота (флаги из class карточки)
  `is_buy_now`     TINYINT(1) NOT NULL DEFAULT 0,
  `is_marketplace` TINYINT(1) NOT NULL DEFAULT 0,
  `has_video`      TINYINT(1) NOT NULL DEFAULT 0,
  `is_new`         TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'есть бейдж .mark_new',

  -- продавец (denormalized FK без constraint)
  `seller_id`   INT UNSIGNED DEFAULT NULL,
  `seller_nick` VARCHAR(100) DEFAULT NULL,

  -- структурированные поля со страницы лота (selector .e*)
  `e_material`    VARCHAR(255) DEFAULT NULL,
  `e_condition`   TEXT DEFAULT NULL,
  `e_restoration` VARCHAR(255) DEFAULT NULL,
  `e_defects`     TEXT DEFAULT NULL,
  `e_location`    VARCHAR(255) DEFAULT NULL,
  `e_payment`     VARCHAR(500) DEFAULT NULL,
  `e_delivery`    VARCHAR(500) DEFAULT NULL,
  `e_description` LONGTEXT DEFAULT NULL,
  `metal_caption` VARCHAR(100) DEFAULT NULL COMMENT 'из .caption "Метал: Срібло"',

  -- фото
  `image_url`     VARCHAR(500) DEFAULT NULL COMMENT 'главное (превью)',
  `photo_count`   INT UNSIGNED NOT NULL DEFAULT 0,
  `raw_data`      JSON DEFAULT NULL COMMENT 'все остальные поля, фото HD URL[], window.appData token',

  -- временные метки
  `created_at_violity` DATETIME DEFAULT NULL COMMENT '"Додано" с сайта',
  `ends_at`            DATETIME NOT NULL COMMENT '"Закінчення"',
  `last_bid_at`        DATETIME DEFAULT NULL,
  `last_seen_at`       DATETIME DEFAULT NULL COMMENT 'последний успешный fetch листинга',
  `last_lot_fetch_at`  DATETIME DEFAULT NULL COMMENT 'последний fetch страницы лота',

  -- статус и алерт
  `status`     ENUM('active','ended','cancelled') NOT NULL DEFAULT 'active',
  `alert_sent` TINYINT(1) NOT NULL DEFAULT 0,

  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  UNIQUE KEY `violity_auctions_lot_id_unique` (`lot_id`),
  KEY `violity_auctions_ends_at_index` (`ends_at`),
  KEY `violity_auctions_status_index` (`status`),
  KEY `violity_auctions_alert_sent_index` (`alert_sent`),
  KEY `violity_auctions_seller_id_index` (`seller_id`),
  KEY `violity_auctions_current_bid_index` (`current_bid`),
  KEY `violity_auctions_status_ends_at_alert_index` (`status`,`ends_at`,`alert_sent`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----- auction_analyses — результаты анализа лотов -----

CREATE TABLE `auction_analyses` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `auction_id` BIGINT UNSIGNED NOT NULL,

  -- скоринг
  `base_score`       INT NOT NULL DEFAULT 0,
  `score_breakdown`  JSON DEFAULT NULL,

  -- сравнение цен (Numista + опц. AI)
  `ai_analysis`      JSON DEFAULT NULL COMMENT 'NULL в MVP (AI выкл)',
  `price_comparison` JSON DEFAULT NULL COMMENT 'numista melt + рассчитанные цены',
  `market_price_uah` DECIMAL(12,2) DEFAULT NULL,
  `margin_percent`   DECIMAL(8,2) DEFAULT NULL,
  `profit_uah`       DECIMAL(12,2) DEFAULT NULL,
  `risk_score`       INT UNSIGNED DEFAULT NULL,

  -- вердикт
  `verdict` ENUM('SKIP','PASS','OK','GOOD','PLATINUM','UNKNOWN','ERROR') NOT NULL DEFAULT 'UNKNOWN',
  `status`  ENUM('pending','analyzing','completed','failed','skipped') NOT NULL DEFAULT 'pending',

  -- re-analyze tracking
  `analyzed_at_bid`     INT UNSIGNED DEFAULT NULL COMMENT 'current_bid когда делали анализ',
  `re_analyzed_count`   INT UNSIGNED NOT NULL DEFAULT 0,

  `analyzed_at` DATETIME DEFAULT NULL,
  `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  KEY `auction_analyses_auction_id_index` (`auction_id`),
  KEY `auction_analyses_verdict_index` (`verdict`),
  KEY `auction_analyses_status_index` (`status`),
  KEY `auction_analyses_margin_index` (`margin_percent`),
  CONSTRAINT `auction_analyses_auction_fk`
    FOREIGN KEY (`auction_id`) REFERENCES `violity_auctions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----- telegram_alerts — лог отправленных алертов -----

CREATE TABLE `telegram_alerts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `auction_id` BIGINT UNSIGNED NOT NULL,
  `analysis_id` BIGINT UNSIGNED DEFAULT NULL,
  `verdict` VARCHAR(20) DEFAULT NULL,
  `message` TEXT NOT NULL,
  `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  KEY `telegram_alerts_auction_id_index` (`auction_id`),
  KEY `telegram_alerts_sent_at_index` (`sent_at`),
  CONSTRAINT `telegram_alerts_auction_fk`
    FOREIGN KEY (`auction_id`) REFERENCES `violity_auctions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `telegram_alerts_analysis_fk`
    FOREIGN KEY (`analysis_id`) REFERENCES `auction_analyses` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
