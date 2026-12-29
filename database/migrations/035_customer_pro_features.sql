-- 035: Saved addresses, favourite pros, pro working hours, demand log.
-- Safe to run more than once. MySQL 5.7+/8 and MariaDB.

SET NAMES utf8mb4;
USE pro_enroll;

-- 1) Customer saved addresses (Home, Work, …) picked with one tap at booking.
CREATE TABLE IF NOT EXISTS customer_addresses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    customer_id BIGINT UNSIGNED NOT NULL,
    label VARCHAR(40) NOT NULL,
    address_text VARCHAR(500) NOT NULL,
    lat DECIMAL(10,7) NOT NULL,
    lng DECIMAL(10,7) NOT NULL,
    city_id INT UNSIGNED NULL,
    is_default TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_customer_addresses_customer (customer_id, is_default)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Customer favourite professionals.
CREATE TABLE IF NOT EXISTS customer_favorite_pros (
    customer_id BIGINT UNSIGNED NOT NULL,
    professional_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (customer_id, professional_id),
    KEY idx_favorite_pros_pro (professional_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Pro working hours (IST). One row per working day; no rows = any time.
--    day_of_week: 1 = Monday … 7 = Sunday (ISO-8601, PHP date('N')).
CREATE TABLE IF NOT EXISTS professional_working_hours (
    professional_id BIGINT UNSIGNED NOT NULL,
    day_of_week TINYINT UNSIGNED NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (professional_id, day_of_week)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) Demand log: a customer looked for a category at a place. Location is
--    rounded to 2 decimals (~1 km) — never an exact address.
--    source: tap = category tile, search = View all, booking = booked.
CREATE TABLE IF NOT EXISTS customer_demand_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    category_code VARCHAR(32) NOT NULL,
    city_id INT UNSIGNED NULL,
    lat DECIMAL(6,2) NULL,
    lng DECIMAL(6,2) NULL,
    customer_id BIGINT UNSIGNED NULL,
    source VARCHAR(16) NOT NULL DEFAULT 'tap',
    was_available TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_demand_time (created_at),
    KEY idx_demand_category_time (category_code, created_at),
    KEY idx_demand_city_time (city_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rollback (only if you need to undo 035):
-- DROP TABLE IF EXISTS customer_demand_events;
-- DROP TABLE IF EXISTS professional_working_hours;
-- DROP TABLE IF EXISTS customer_favorite_pros;
-- DROP TABLE IF EXISTS customer_addresses;
