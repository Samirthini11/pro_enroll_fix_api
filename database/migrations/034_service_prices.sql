-- 034: Services inside each category (AC → General service, Deep cleaning, …)
-- Each professional sets their own price per service; customers pick services
-- while booking. Total due = visit fee + selected services.
-- Safe to run more than once. MySQL 5.7+/8 and MariaDB. Requires 009_booking_final_amount.sql.

SET NAMES utf8mb4;
USE pro_enroll;

-- 1) Catalog: services available under each category.
CREATE TABLE IF NOT EXISTS category_services (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    category_code VARCHAR(32) NOT NULL,
    code VARCHAR(48) NOT NULL,
    name_en VARCHAR(100) NOT NULL,
    name_ta VARCHAR(160) NOT NULL DEFAULT '',
    suggested_price_paise INT UNSIGNED NOT NULL DEFAULT 30000,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_category_service (category_code, code),
    KEY idx_category_services_active (category_code, is_active, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Price set by each professional. A row = the pro offers this service.
CREATE TABLE IF NOT EXISTS professional_service_prices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    professional_id BIGINT UNSIGNED NOT NULL,
    service_id INT UNSIGNED NOT NULL,
    price_paise INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pro_service (professional_id, service_id),
    KEY idx_pro_service_service (service_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Services chosen in a booking. Name + price are copied so later price
--    changes never alter an existing booking.
CREATE TABLE IF NOT EXISTS booking_services (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id BIGINT UNSIGNED NOT NULL,
    service_id INT UNSIGNED NOT NULL,
    name_en VARCHAR(100) NOT NULL,
    name_ta VARCHAR(160) NOT NULL DEFAULT '',
    price_paise INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_booking_service (booking_id, service_id),
    KEY idx_booking_services_service (service_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4) Sum of selected services on the booking (excludes visit fee).
--    Added only if missing, so re-running the file is safe.
SET @has_col := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'service_bookings'
      AND COLUMN_NAME = 'services_total_paise'
);
SET @sql := IF(@has_col = 0,
    'ALTER TABLE service_bookings ADD COLUMN services_total_paise INT UNSIGNED NOT NULL DEFAULT 0 AFTER visit_fee_paise',
    'SELECT ''services_total_paise already exists''');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 5) Starter catalog for all categories.
INSERT INTO category_services
    (category_code, code, name_en, name_ta, suggested_price_paise, sort_order)
VALUES
    ('ac', 'general_service', 'General service',         'பொது சர்வீஸ்',            50000, 1),
    ('ac', 'deep_cleaning',   'Deep / jet cleaning',     'ஆழமான சுத்தம்',           80000, 2),
    ('ac', 'gas_refill',      'Gas refill',              'கேஸ் நிரப்புதல்',          250000, 3),
    ('ac', 'installation',    'Installation',            'நிறுவுதல்',               150000, 4),
    ('ac', 'uninstallation',  'Uninstallation',          'கழற்றுதல்',               80000, 5),
    ('ac', 'repair',          'Cooling / leak repair',   'கூலிங் / கசிவு பழுது',      60000, 6),

    ('plumber', 'tap_repair',     'Tap repair / replacement',  'குழாய் பழுது / மாற்றுதல்',    20000, 1),
    ('plumber', 'pipe_leak',      'Pipe leak repair',          'பைப் கசிவு பழுது',           35000, 2),
    ('plumber', 'drain_block',    'Drain block removal',       'வடிகால் அடைப்பு நீக்கம்',      40000, 3),
    ('plumber', 'toilet_repair',  'Toilet / flush repair',     'கழிவறை / ஃபிளஷ் பழுது',     40000, 4),
    ('plumber', 'tank_cleaning',  'Water tank cleaning',       'தண்ணீர் தொட்டி சுத்தம்',      60000, 5),
    ('plumber', 'motor_fitting',  'Motor / pump fitting',      'மோட்டார் பொருத்துதல்',       60000, 6),

    ('electrician', 'fan_repair',      'Fan repair / fitting',    'மின்விசிறி பழுது / பொருத்துதல்', 25000, 1),
    ('electrician', 'light_fitting',   'Light fitting',           'விளக்கு பொருத்துதல்',         15000, 2),
    ('electrician', 'switch_socket',   'Switch / socket repair',  'சுவிட்ச் / சாக்கெட் பழுது',     15000, 3),
    ('electrician', 'wiring',          'Wiring work',             'வயரிங் வேலை',               80000, 4),
    ('electrician', 'mcb_fuse',        'MCB / fuse repair',       'MCB / ஃபியூஸ் பழுது',         30000, 5),
    ('electrician', 'inverter',        'Inverter fitting',        'இன்வெர்ட்டர் பொருத்துதல்',     60000, 6),

    ('ro', 'general_service', 'General service',        'பொது சர்வீஸ்',        40000, 1),
    ('ro', 'filter_change',   'Filter change',          'ஃபில்டர் மாற்றுதல்',    60000, 2),
    ('ro', 'membrane_change', 'Membrane change',        'மெம்பிரேன் மாற்றுதல்', 180000, 3),
    ('ro', 'installation',    'Installation',           'நிறுவுதல்',           50000, 4),
    ('ro', 'repair',          'Leak / no water repair', 'கசிவு / நீர் வராத பழுது', 40000, 5),

    ('fridge', 'general_service', 'General service',      'பொது சர்வீஸ்',       40000, 1),
    ('fridge', 'gas_refill',      'Gas refill',           'கேஸ் நிரப்புதல்',     200000, 2),
    ('fridge', 'cooling_repair',  'Cooling repair',       'கூலிங் பழுது',        60000, 3),
    ('fridge', 'thermostat',      'Thermostat change',    'தெர்மோஸ்டாட் மாற்றுதல்', 60000, 4),
    ('fridge', 'door_gasket',     'Door gasket change',   'கதவு கேஸ்கெட் மாற்றுதல்', 60000, 5),

    ('wash', 'general_service', 'General service',      'பொது சர்வீஸ்',      40000, 1),
    ('wash', 'drum_cleaning',   'Drum cleaning',        'டிரம் சுத்தம்',       50000, 2),
    ('wash', 'drain_repair',    'Water drain repair',   'நீர் வடிகால் பழுது',   50000, 3),
    ('wash', 'motor_repair',    'Motor / spin repair',  'மோட்டார் பழுது',     80000, 4),
    ('wash', 'installation',    'Installation',         'நிறுவுதல்',          40000, 5),

    ('car', 'general_service', 'General service',      'பொது சர்வீஸ்',      200000, 1),
    ('car', 'oil_change',      'Engine oil change',    'எஞ்சின் ஆயில் மாற்றுதல்', 80000, 2),
    ('car', 'brake_service',   'Brake service',        'பிரேக் சர்வீஸ்',      80000, 3),
    ('car', 'washing',         'Washing / cleaning',   'கழுவுதல் / சுத்தம்',   50000, 4),
    ('car', 'breakdown',       'Breakdown repair',     'வழியில் பழுது நீக்கம்', 80000, 5),

    ('bike', 'general_service', 'General service',     'பொது சர்வீஸ்',      60000, 1),
    ('bike', 'oil_change',      'Engine oil change',   'எஞ்சின் ஆயில் மாற்றுதல்', 20000, 2),
    ('bike', 'brake_service',   'Brake service',       'பிரேக் சர்வீஸ்',      25000, 3),
    ('bike', 'chain_service',   'Chain service',       'செயின் சர்வீஸ்',      25000, 4),
    ('bike', 'washing',         'Water wash',          'வாட்டர் வாஷ்',       15000, 5),
    ('bike', 'breakdown',       'Breakdown repair',    'வழியில் பழுது நீக்கம்', 30000, 6),

    ('puncture', 'tubeless',       'Tubeless puncture',      'டியூப்லெஸ் பஞ்சர்',  15000, 1),
    ('puncture', 'tube',           'Tube puncture',          'டியூப் பஞ்சர்',      15000, 2),
    ('puncture', 'tyre_change',    'Tyre change (labour)',   'டயர் மாற்றுதல்',    30000, 3),
    ('puncture', 'stepney_change', 'Spare wheel change',     'ஸ்டெப்னி மாற்றுதல்', 20000, 4),
    ('puncture', 'air_filling',    'Air filling',            'காற்று நிரப்புதல்',   5000, 5),

    ('chimney', 'chimney_cleaning', 'Chimney deep cleaning', 'சிம்னி ஆழமான சுத்தம்', 80000, 1),
    ('chimney', 'hob_service',      'Hob / stove service',   'ஹாப் / அடுப்பு சர்வீஸ்', 40000, 2),
    ('chimney', 'motor_repair',     'Motor repair',          'மோட்டார் பழுது',      80000, 3),
    ('chimney', 'installation',     'Installation',          'நிறுவுதல்',           80000, 4),

    ('sofa', 'sofa_cleaning',    'Sofa cleaning',        'சோபா சுத்தம்',         60000, 1),
    ('sofa', 'fabric_change',    'Fabric change',        'துணி மாற்றுதல்',      300000, 2),
    ('sofa', 'cushion_change',   'Cushion / foam change', 'குஷன் மாற்றுதல்',      150000, 3),
    ('sofa', 'furniture_repair', 'Furniture repair',     'மரச்சாமான் பழுது',      50000, 4),
    ('sofa', 'polishing',        'Polishing',            'பாலிஷ்',              150000, 5),

    ('jumpstart', 'bike_jumpstart', 'Bike jump-start',     'பைக் ஜம்ப் ஸ்டார்ட்',   20000, 1),
    ('jumpstart', 'car_jumpstart',  'Car jump-start',      'கார் ஜம்ப் ஸ்டார்ட்',   40000, 2),
    ('jumpstart', 'battery_check',  'Battery check',       'பேட்டரி சோதனை',      15000, 3),
    ('jumpstart', 'battery_change', 'Battery change (labour)', 'பேட்டரி மாற்றுதல்', 30000, 4)
ON DUPLICATE KEY UPDATE
    name_en = VALUES(name_en),
    name_ta = VALUES(name_ta),
    suggested_price_paise = VALUES(suggested_price_paise),
    sort_order = VALUES(sort_order);

-- Rollback (only if you need to undo 034):
-- ALTER TABLE service_bookings DROP COLUMN services_total_paise;
-- DROP TABLE IF EXISTS booking_services;
-- DROP TABLE IF EXISTS professional_service_prices;
-- DROP TABLE IF EXISTS category_services;
