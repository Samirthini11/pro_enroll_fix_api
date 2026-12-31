-- 036: Family services — beauty, cleaning, home decor, child care, elder care,
-- health at home, tutors and more — plus a starter sub-service catalog for each.
-- Safe to run more than once. Requires 033 and 034.
-- Tamil names are a first draft: have a native speaker review them.

SET NAMES utf8mb4;
USE pro_enroll;

INSERT INTO service_categories
    (code, name_en, name_ta, icon_key, default_visit_fee_paise, base_price_paise, sort_order, is_active)
VALUES
    -- Home repairs
    ('carpenter',    'Carpenter',                   'தச்சர்',                        'carpenter',          15000, 15000, 13, 1),
    ('painter',      'Painter',                     'பெயிண்டர்',                     'format_paint',       20000, 20000, 14, 1),
    ('cctv',         'CCTV & Security',             'CCTV / பாதுகாப்பு கேமரா',        'videocam',           20000, 20000, 15, 1),
    -- Appliances & gadgets
    ('tv_repair',    'TV Repair',                   'டிவி பழுதுபார்ப்பு',              'tv',                 20000, 20000, 16, 1),
    ('computer',     'Computer / Laptop Repair',    'கணினி / லேப்டாப் பழுது',          'computer',           20000, 20000, 17, 1),
    -- Cleaning & home care
    ('cleaning',     'Home Cleaning',               'வீடு சுத்தம்',                   'cleaning_services',  15000, 15000, 18, 1),
    ('maid',         'House Help / Maid',           'வீட்டு வேலை உதவியாளர்',          'house',              10000, 10000, 19, 1),
    ('laundry',      'Laundry & Ironing',           'சலவை & இஸ்திரி',                'iron',               10000, 10000, 20, 1),
    ('pest',         'Pest Control',                'பூச்சி கட்டுப்பாடு',              'pest_control',       20000, 20000, 21, 1),
    ('gardener',     'Gardener',                    'தோட்ட வேலை',                    'yard',               15000, 15000, 22, 1),
    ('cook',         'Cook at Home',                'வீட்டு சமையல்காரர்',             'restaurant',         15000, 15000, 23, 1),
    ('packers',      'Packers & Movers',            'பேக்கர்ஸ் & மூவர்ஸ்',            'local_shipping',     30000, 30000, 24, 1),
    -- Beauty & wellness
    ('salon_women',  'Beauty & Salon (Women)',      'பெண்கள் அழகு நிலையம்',          'face',               10000, 10000, 25, 1),
    ('salon_men',    'Salon for Men',               'ஆண்கள் சலூன்',                   'content_cut',        10000, 10000, 26, 1),
    ('bridal',       'Bridal Makeup & Mehendi',     'மணப்பெண் மேக்கப் & மெஹந்தி',    'brush',              20000, 20000, 27, 1),
    ('spa',          'Massage & Spa',               'மசாஜ் & ஸ்பா',                   'spa',                15000, 15000, 28, 1),
    ('yoga',         'Yoga & Fitness Trainer',      'யோகா & உடற்பயிற்சி',             'self_improvement',   10000, 10000, 29, 1),
    -- Kids & learning
    ('baby_care',    'New-born & Baby Care',        'பச்சிளம் குழந்தை பராமரிப்பு',     'child_friendly',     15000, 15000, 30, 1),
    ('babysitter',   'Babysitter / Nanny',          'குழந்தை பராமரிப்பாளர்',          'child_care',         15000, 15000, 31, 1),
    ('tutor',        'Home Tutor',                  'வீட்டு டியூஷன்',                 'school',             10000, 10000, 32, 1),
    ('music_dance',  'Music & Dance Classes',       'இசை & நடன வகுப்பு',              'music_note',         10000, 10000, 33, 1),
    -- Elder & health care
    ('elder_care',   'Elder Care / Caretaker',      'முதியோர் பராமரிப்பு',            'elderly',            15000, 15000, 34, 1),
    ('nurse',        'Nursing at Home',             'வீட்டில் நர்சிங்',                'medical_services',   20000, 20000, 35, 1),
    ('physio',       'Physiotherapy at Home',       'வீட்டில் பிசியோதெரபி',            'healing',            25000, 25000, 36, 1),
    -- Home decor, events & lifestyle
    ('home_decor',   'Home Decor & Interiors',      'வீட்டு அலங்காரம்',               'chair',              20000, 20000, 37, 1),
    ('event_decor',  'Event & Party Decoration',    'விழா அலங்காரம்',                 'celebration',        20000, 20000, 38, 1),
    ('photographer', 'Photographer',                'புகைப்படக் கலைஞர்',              'photo_camera',       20000, 20000, 39, 1),
    ('pooja',        'Pooja / Priest Services',     'பூஜை / புரோகிதர்',               'temple_hindu',       15000, 15000, 40, 1),
    ('tailor',       'Tailoring & Alterations',     'தையல் & ஆல்டரேஷன்',              'checkroom',          10000, 10000, 41, 1),
    ('pet_care',     'Pet Grooming & Care',         'செல்லப்பிராணி பராமரிப்பு',        'pets',               15000, 15000, 42, 1),
    ('driver',       'Driver on Demand',            'ஓட்டுநர் சேவை',                  'local_taxi',         15000, 15000, 43, 1)
ON DUPLICATE KEY UPDATE
    name_en = VALUES(name_en),
    name_ta = VALUES(name_ta),
    icon_key = VALUES(icon_key),
    default_visit_fee_paise = VALUES(default_visit_fee_paise),
    base_price_paise = VALUES(base_price_paise),
    sort_order = VALUES(sort_order),
    is_active = 1;

INSERT INTO category_services
    (category_code, code, name_en, name_ta, suggested_price_paise, sort_order)
VALUES
    ('carpenter', 'furniture_repair', 'Furniture repair',            'மரச்சாமான் பழுது',          40000, 1),
    ('carpenter', 'door_window',      'Door / window repair',        'கதவு / ஜன்னல் பழுது',        40000, 2),
    ('carpenter', 'furniture_assembly','Furniture assembly',         'மரச்சாமான் பொருத்துதல்',      50000, 3),
    ('carpenter', 'lock_hinge',       'Lock / hinge fitting',        'பூட்டு / கீல் பொருத்துதல்',    20000, 4),

    ('painter', 'room_painting',  'Room painting',            'அறை பெயிண்டிங்',         300000, 1),
    ('painter', 'full_home',      'Full home painting',       'முழு வீடு பெயிண்டிங்',     1500000, 2),
    ('painter', 'waterproofing',  'Waterproofing',            'நீர்க்கசிவு தடுப்பு',       200000, 3),
    ('painter', 'wood_polish',    'Wood polish',              'மர பாலிஷ்',              150000, 4),

    ('cctv', 'camera_install', 'Camera installation',      'கேமரா நிறுவுதல்',         60000, 1),
    ('cctv', 'camera_repair',  'Camera / DVR repair',      'கேமரா / DVR பழுது',        40000, 2),
    ('cctv', 'video_doorbell', 'Video doorbell fitting',   'வீடியோ டோர்பெல் பொருத்துதல்', 40000, 3),

    ('tv_repair', 'tv_repair',      'TV repair',                'டிவி பழுது',            50000, 1),
    ('tv_repair', 'wall_mount',     'Wall mounting',            'சுவரில் பொருத்துதல்',     40000, 2),
    ('tv_repair', 'setup_box',      'Set-top box / DTH setup',  'செட்-டாப் பாக்ஸ் அமைப்பு', 20000, 3),

    ('computer', 'laptop_repair',   'Laptop repair',            'லேப்டாப் பழுது',          60000, 1),
    ('computer', 'os_install',      'Windows / software setup', 'விண்டோஸ் / மென்பொருள் அமைப்பு', 50000, 2),
    ('computer', 'printer_setup',   'Printer setup / repair',   'பிரிண்டர் அமைப்பு / பழுது', 40000, 3),
    ('computer', 'wifi_setup',      'Wi-Fi / network setup',    'வைஃபை / நெட்வொர்க் அமைப்பு', 40000, 4),

    ('cleaning', 'full_home',     'Full home deep cleaning',  'முழு வீடு ஆழமான சுத்தம்',  300000, 1),
    ('cleaning', 'bathroom',      'Bathroom cleaning',        'குளியலறை சுத்தம்',        50000, 2),
    ('cleaning', 'kitchen',       'Kitchen cleaning',         'சமையலறை சுத்தம்',         80000, 3),
    ('cleaning', 'water_tank',    'Water tank cleaning',      'தண்ணீர் தொட்டி சுத்தம்',    60000, 4),
    ('cleaning', 'move_in',       'Move-in / move-out cleaning', 'குடியேறும் / காலி செய்யும் சுத்தம்', 350000, 5),

    ('maid', 'daily_help',   'Daily house help',         'தினசரி வீட்டு வேலை',      30000, 1),
    ('maid', 'utensils',     'Utensil washing',          'பாத்திரம் கழுவுதல்',       15000, 2),
    ('maid', 'sweep_mop',    'Sweeping & mopping',       'கூட்டுதல் & துடைத்தல்',    15000, 3),
    ('maid', 'full_day',     'Full-day help',            'முழு நாள் உதவி',          80000, 4),

    ('laundry', 'wash_fold',   'Wash & fold (per kg)',     'துவைத்து மடித்தல் (கிலோ)',  8000, 1),
    ('laundry', 'ironing',     'Ironing (per piece)',      'இஸ்திரி (ஒன்றுக்கு)',      1500, 2),
    ('laundry', 'dry_clean',   'Dry cleaning',             'டிரை கிளீனிங்',          15000, 3),

    ('pest', 'cockroach',    'Cockroach control',        'கரப்பான் பூச்சி கட்டுப்பாடு', 100000, 1),
    ('pest', 'termite',      'Termite control',          'கரையான் கட்டுப்பாடு',        250000, 2),
    ('pest', 'mosquito',     'Mosquito control',         'கொசு கட்டுப்பாடு',          80000, 3),
    ('pest', 'bed_bugs',     'Bed bug control',          'மூட்டைப்பூச்சி கட்டுப்பாடு',  150000, 4),
    ('pest', 'rodent',       'Rat / rodent control',     'எலி கட்டுப்பாடு',           100000, 5),

    ('gardener', 'garden_maintenance', 'Garden maintenance',     'தோட்டப் பராமரிப்பு',     40000, 1),
    ('gardener', 'lawn_mowing',        'Lawn mowing',            'புல்வெளி வெட்டுதல்',      40000, 2),
    ('gardener', 'plant_setup',        'Plant / pot setup',      'செடி / தொட்டி அமைப்பு',   50000, 3),
    ('gardener', 'tree_trimming',      'Tree trimming',          'மரம் கிளை வெட்டுதல்',     80000, 4),

    ('cook', 'daily_cook',    'Daily cook (per meal)',    'தினசரி சமையல் (ஒரு வேளை)',  25000, 1),
    ('cook', 'party_cook',    'Party / function cooking', 'விழா சமையல்',             300000, 2),
    ('cook', 'baby_food',     'Baby & elder diet meals',  'குழந்தை / முதியோர் உணவு',   30000, 3),

    ('packers', 'local_shift',  'Local house shifting',     'உள்ளூர் வீடு மாற்றம்',      800000, 1),
    ('packers', 'packing_only', 'Packing only',             'பேக்கிங் மட்டும்',          300000, 2),
    ('packers', 'vehicle_move', 'Bike / car transport',     'பைக் / கார் கொண்டு செல்லுதல்', 300000, 3),

    ('salon_women', 'facial',       'Facial & clean-up',        'ஃபேஷியல் & க்ளீன்-அப்',    80000, 1),
    ('salon_women', 'waxing',       'Waxing',                   'வேக்சிங்',              50000, 2),
    ('salon_women', 'threading',    'Threading',                'திரெடிங்',              5000, 3),
    ('salon_women', 'haircut',      'Haircut & styling',        'முடி வெட்டுதல் & ஸ்டைலிங்', 40000, 4),
    ('salon_women', 'mani_pedi',    'Manicure & pedicure',      'மெனிக்யூர் & பெடிக்யூர்',  60000, 5),

    ('salon_men', 'haircut',        'Haircut',                  'முடி வெட்டுதல்',          20000, 1),
    ('salon_men', 'beard',          'Beard trim / shave',       'தாடி டிரிம் / ஷேவ்',      10000, 2),
    ('salon_men', 'hair_colour',    'Hair colour',              'ஹேர் கலர்',             40000, 3),
    ('salon_men', 'facial',         'Facial',                   'ஃபேஷியல்',             50000, 4),

    ('bridal', 'bridal_makeup',  'Bridal makeup',            'மணப்பெண் மேக்கப்',        1500000, 1),
    ('bridal', 'party_makeup',   'Party makeup',             'பார்ட்டி மேக்கப்',         300000, 2),
    ('bridal', 'mehendi',        'Mehendi',                  'மெஹந்தி',               200000, 3),
    ('bridal', 'saree_draping',  'Saree draping',            'சேலை கட்டுதல்',           50000, 4),

    ('spa', 'body_massage',   'Full body massage',        'முழு உடல் மசாஜ்',         120000, 1),
    ('spa', 'head_massage',   'Head & shoulder massage',  'தலை & தோள் மசாஜ்',        40000, 2),
    ('spa', 'foot_massage',   'Foot massage',             'கால் மசாஜ்',             40000, 3),

    ('yoga', 'yoga_session',    'Yoga session',             'யோகா வகுப்பு',           50000, 1),
    ('yoga', 'personal_trainer','Personal fitness trainer', 'தனிப்பட்ட உடற்பயிற்சி பயிற்சியாளர்', 60000, 2),
    ('yoga', 'prenatal_yoga',   'Pregnancy yoga',           'கர்ப்பகால யோகா',          60000, 3),
    ('yoga', 'senior_yoga',     'Yoga for seniors',         'முதியோருக்கான யோகா',       50000, 4),

    ('baby_care', 'japa_maid',    'New-born care (Japa)',     'பிறந்த குழந்தை பராமரிப்பு',  100000, 1),
    ('baby_care', 'baby_massage', 'Baby oil massage & bath',  'குழந்தை எண்ணெய் மசாஜ் & குளியல்', 40000, 2),
    ('baby_care', 'mother_care',  'Post-delivery mother care','பிரசவத்திற்குப் பின் தாய் பராமரிப்பு', 80000, 3),

    ('babysitter', 'hourly',      'Babysitter (hourly)',      'குழந்தை பராமரிப்பு (மணி நேரம்)', 20000, 1),
    ('babysitter', 'full_day',    'Full-day nanny',           'முழு நாள் பராமரிப்பாளர்',   100000, 2),
    ('babysitter', 'school_pickup','School pick-up & drop',   'பள்ளி அழைத்து வருதல்',     20000, 3),

    ('tutor', 'primary',       'Primary school (1–5)',     'தொடக்கப் பள்ளி (1–5)',     40000, 1),
    ('tutor', 'secondary',     'Classes 6–10',             '6–10 வகுப்புகள்',          60000, 2),
    ('tutor', 'higher_sec',    'Classes 11–12',            '11–12 வகுப்புகள்',         80000, 3),
    ('tutor', 'spoken_english','Spoken English',           'ஸ்போக்கன் இங்கிலீஷ்',      50000, 4),
    ('tutor', 'computer_class','Computer classes',         'கணினி வகுப்பு',            50000, 5),

    ('music_dance', 'carnatic',   'Carnatic vocal',           'கர்நாடக இசை',             50000, 1),
    ('music_dance', 'instrument', 'Keyboard / guitar / veena','கீபோர்டு / கிட்டார் / வீணை', 60000, 2),
    ('music_dance', 'bharatanatyam','Bharatanatyam',          'பரதநாட்டியம்',            60000, 3),
    ('music_dance', 'western_dance','Western dance',          'வெஸ்டர்ன் டான்ஸ்',         50000, 4),

    ('elder_care', 'day_caretaker',  'Day caretaker',          'பகல் நேர பராமரிப்பாளர்',   80000, 1),
    ('elder_care', 'night_caretaker','Night caretaker',        'இரவு நேர பராமரிப்பாளர்',   100000, 2),
    ('elder_care', 'companion',      'Companion / hospital visit', 'துணை / மருத்துவமனை வருகை', 50000, 3),
    ('elder_care', 'bedridden',      'Bedridden patient care', 'படுக்கை நோயாளி பராமரிப்பு', 120000, 4),

    ('nurse', 'injection',      'Injection / IV drip',      'ஊசி / IV டிரிப்',          30000, 1),
    ('nurse', 'wound_dressing', 'Wound dressing',           'காயம் கட்டுதல்',           40000, 2),
    ('nurse', 'bp_sugar',       'BP & sugar check',         'BP & சர்க்கரை பரிசோதனை',   15000, 3),
    ('nurse', 'catheter',       'Catheter / tube care',     'கேத்தீட்டர் பராமரிப்பு',    50000, 4),

    ('physio', 'back_neck',     'Back & neck pain',         'முதுகு & கழுத்து வலி',     60000, 1),
    ('physio', 'post_surgery',  'Post-surgery rehab',       'அறுவைக்குப் பின் பயிற்சி',  70000, 2),
    ('physio', 'stroke',        'Stroke / paralysis rehab', 'பக்கவாத மறுவாழ்வு',        80000, 3),
    ('physio', 'knee_joint',    'Knee & joint pain',        'முழங்கால் & மூட்டு வலி',    60000, 4),

    ('home_decor', 'curtains',      'Curtain & blinds fitting', 'திரைச்சீலை பொருத்துதல்',   30000, 1),
    ('home_decor', 'wallpaper',     'Wallpaper',                'வால்பேப்பர்',            150000, 2),
    ('home_decor', 'interior_plan', 'Interior design consult',  'உள் அலங்கார ஆலோசனை',      100000, 3),
    ('home_decor', 'false_ceiling', 'False ceiling',            'ஃபால்ஸ் சீலிங்',          500000, 4),

    ('event_decor', 'birthday',     'Birthday decoration',      'பிறந்தநாள் அலங்காரம்',     200000, 1),
    ('event_decor', 'flower_decor', 'Flower decoration',        'மலர் அலங்காரம்',          300000, 2),
    ('event_decor', 'baby_shower',  'Baby shower / naming',     'வளைகாப்பு / பெயர் சூட்டு',  300000, 3),
    ('event_decor', 'festival',     'Festival lighting',        'பண்டிகை விளக்கு அலங்காரம்', 150000, 4),

    ('photographer', 'event_photo',    'Event photography',      'விழா புகைப்படம்',         500000, 1),
    ('photographer', 'baby_photo',     'Baby / kids photoshoot', 'குழந்தை புகைப்படம்',       300000, 2),
    ('photographer', 'wedding_photo',  'Wedding photo & video',  'திருமண புகைப்படம் & வீடியோ', 2500000, 3),

    ('pooja', 'griha_pravesam', 'Griha pravesam',           'கிரகப் பிரவேசம்',          300000, 1),
    ('pooja', 'homam',          'Homam',                    'ஹோமம்',                 300000, 2),
    ('pooja', 'ganapathi',      'Ganapathi pooja',          'கணபதி பூஜை',             150000, 3),
    ('pooja', 'satyanarayana',  'Satyanarayana pooja',      'சத்யநாராயண பூஜை',         200000, 4),

    ('tailor', 'blouse',        'Blouse stitching',         'பிளவுஸ் தைத்தல்',          50000, 1),
    ('tailor', 'alteration',    'Alterations',              'ஆல்டரேஷன்',              15000, 2),
    ('tailor', 'kids_wear',     'Kids wear stitching',      'குழந்தை உடை தைத்தல்',      40000, 3),
    ('tailor', 'churidar',      'Churidar / salwar stitching', 'சுடிதார் தைத்தல்',       60000, 4),

    ('pet_care', 'grooming',     'Pet grooming & bath',      'செல்லப்பிராணி குளியல் & அழகு', 60000, 1),
    ('pet_care', 'dog_walking',  'Dog walking',              'நாய் நடைப்பயிற்சி',         15000, 2),
    ('pet_care', 'pet_sitting',  'Pet sitting',              'செல்லப்பிராணி பார்த்துக்கொள்ளல்', 40000, 3),
    ('pet_care', 'training',     'Dog training',             'நாய் பயிற்சி',             80000, 4),

    ('driver', 'hourly',       'Driver (hourly)',          'ஓட்டுநர் (மணி நேரம்)',      20000, 1),
    ('driver', 'full_day',     'Full-day driver',          'முழு நாள் ஓட்டுநர்',        120000, 2),
    ('driver', 'outstation',   'Outstation trip',          'வெளியூர் பயணம்',           200000, 3)
ON DUPLICATE KEY UPDATE
    name_en = VALUES(name_en),
    name_ta = VALUES(name_ta),
    suggested_price_paise = VALUES(suggested_price_paise),
    sort_order = VALUES(sort_order);

-- Rollback (only if you need to undo 036):
-- UPDATE service_categories SET is_active = 0 WHERE code IN
--   ('carpenter','painter','cctv','tv_repair','computer','cleaning','maid','laundry','pest',
--    'gardener','cook','packers','salon_women','salon_men','bridal','spa','yoga','baby_care',
--    'babysitter','tutor','music_dance','elder_care','nurse','physio','home_decor','event_decor',
--    'photographer','pooja','tailor','pet_care','driver');
