-- Joining credit and referral reward (switches and amounts are edited in the admin app).
-- Optional: the API uses these same defaults until an admin saves a change.
INSERT IGNORE INTO platform_settings (setting_key, setting_value, updated_at) VALUES
    ('joining_credit_enabled', '1', NOW()),
    ('joining_credit_paise', '10000', NOW()),
    ('referral_joining_credit_enabled', '1', NOW()),
    ('referral_joining_credit_paise', '10000', NOW()),
    ('referrer_reward_enabled', '1', NOW()),
    ('referrer_reward_paise', '5000', NOW());
