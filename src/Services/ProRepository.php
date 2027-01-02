<?php

declare(strict_types=1);

namespace ProEnroll\Api\Services;

use PDO;
use ProEnroll\Api\Database;

/**
 * Persists professional profile data keyed by auth UID (JWT `sub`).
 */
final class ProRepository
{
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::connection();
    }

    public function findByFirebaseUid(string $uid): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM professionals WHERE firebase_uid = ? LIMIT 1');
        $stmt->execute([$uid]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findByPhone(string $phoneE164): ?array
    {
        $variants = DeviceTokenRepository::phoneVariants($phoneE164);
        if ($variants === []) {
            return null;
        }

        $placeholders = implode(',', array_fill(0, count($variants), '?'));
        $stmt = $this->db->prepare(
            "SELECT * FROM professionals WHERE phone_e164 IN ({$placeholders}) LIMIT 1"
        );
        $stmt->execute($variants);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function upsertFromPhone(string $phoneE164): array
    {
        $existing = $this->findByPhone($phoneE164);
        if ($existing !== null) {
            return $existing;
        }

        $uid = 'pro_' . bin2hex(random_bytes(12));
        $stmt = $this->db->prepare(
            'INSERT INTO professionals (firebase_uid, phone_e164, kyc_status, created_at, updated_at)
             VALUES (?, ?, ?, NOW(), NOW())'
        );
        $stmt->execute([$uid, $phoneE164, 'not_started']);

        return $this->findByFirebaseUid($uid) ?? [];
    }

    public function upsertFromAuth(string $uid, ?string $phoneE164): array
    {
        $existing = $this->findByFirebaseUid($uid);
        if ($existing !== null) {
            if ($phoneE164 !== null && ($existing['phone_e164'] ?? '') !== $phoneE164) {
                $stmt = $this->db->prepare(
                    'UPDATE professionals SET phone_e164 = ?, updated_at = NOW() WHERE firebase_uid = ?'
                );
                $stmt->execute([$phoneE164, $uid]);
            }
            return $this->findByFirebaseUid($uid) ?? $existing;
        }

        if ($phoneE164 !== null) {
            $byPhone = $this->findByPhone($phoneE164);
            if ($byPhone !== null) {
                return $byPhone;
            }
        }

        $stmt = $this->db->prepare(
            'INSERT INTO professionals (firebase_uid, phone_e164, kyc_status, created_at, updated_at)
             VALUES (?, ?, ?, NOW(), NOW())'
        );
        $stmt->execute([$uid, $phoneE164, 'not_started']);

        return $this->findByFirebaseUid($uid) ?? [];
    }

    /** @deprecated Use upsertFromAuth */
    public function upsertFromFirebase(string $uid, ?string $phoneE164): array
    {
        return $this->upsertFromAuth($uid, $phoneE164);
    }

  /** @param array<string, mixed> $fields */
    public function updateProfile(string $uid, array $fields): array
    {
        $allowed = [
            'full_name', 'display_name', 'city_id', 'home_lat', 'home_lng',
            'work_radius_km', 'visit_fee_paise',
            'is_available', 'kyc_status', 'kyc_rejected_reason',
            'listing_held', 'free_bookings_used', 'can_edit_experience',
            'aadhaar_last4', 'face_match_score', 'upi_id',
            'bank_account_no', 'bank_ifsc', 'language_code',
        ];
        $sets = [];
        $params = [];
        foreach ($fields as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            if ($key === 'visit_fee_paise') {
                $value = (new PlatformSettingsRepository())->clampVisitFeePaise((int) $value);
            }
            $sets[] = "$key = ?";
            $params[] = $value;
        }

        // Going online refreshes presence so customer search includes them.
        if (
            array_key_exists('is_available', $fields)
            && (int) $fields['is_available'] === 1
            && $this->hasLastSeenColumn()
        ) {
            $sets[] = 'last_seen_at = NOW()';
        }

        if ($sets === []) {
            return $this->findByFirebaseUid($uid) ?? [];
        }
        $sets[] = 'updated_at = NOW()';
        $params[] = $uid;
        $sql = 'UPDATE professionals SET ' . implode(', ', $sets) . ' WHERE firebase_uid = ?';
        $this->db->prepare($sql)->execute($params);
        $updated = $this->findByFirebaseUid($uid) ?? [];

        if (
            $updated !== []
            && (
                array_key_exists('kyc_status', $fields)
                || array_key_exists('face_match_score', $fields)
                || array_key_exists('aadhaar_last4', $fields)
            )
        ) {
            (new ProScoreService($this->db))->recalculate((int) $updated['id']);
            $updated = $this->findByFirebaseUid($uid) ?? $updated;
        }

        return $updated;
    }

    /** Minutes without heartbeat before an "online" pro is hidden from customers. */
    public const ONLINE_PRESENCE_TTL_MINUTES = 15;

    /** Offline pros seen within this time can be booked in advance. */
    public const ADVANCE_LAST_SEEN_DAYS = 30;

    /** Upper bound of a pro's work radius (onboard_location clamps to 1..25 km). */
    public const MAX_WORK_RADIUS_KM = 25;

    /**
     * IDs of reference cities whose centre is within $km of the point.
     *
     * @return list<int>
     */
    private static function cityIdsNear(float $lat, float $lng, float $km): array
    {
        $ids = [];
        foreach (\ProEnroll\Api\ReferenceData::cities() as $c) {
            if (!isset($c['latitude'], $c['longitude'])) {
                continue;
            }
            if (self::haversineKm($lat, $lng, (float) $c['latitude'], (float) $c['longitude']) <= $km) {
                $ids[] = (int) $c['id'];
            }
        }
        return $ids;
    }

    /** @var bool|null */
    private static ?bool $hasLastSeenColumn = null;

    public function hasLastSeenColumn(): bool
    {
        if (self::$hasLastSeenColumn !== null) {
            return self::$hasLastSeenColumn;
        }

        try {
            $stmt = $this->db->query("SHOW COLUMNS FROM professionals LIKE 'last_seen_at'");
            self::$hasLastSeenColumn = $stmt !== false && (bool) $stmt->fetch();
        } catch (\Throwable) {
            self::$hasLastSeenColumn = false;
        }

        return self::$hasLastSeenColumn;
    }

    /** Heartbeat while pro app is open and available. */
    public function touchPresence(string $uid): bool
    {
        if (!$this->hasLastSeenColumn()) {
            return false;
        }

        $stmt = $this->db->prepare(
            'UPDATE professionals
             SET last_seen_at = NOW(), updated_at = NOW()
             WHERE firebase_uid = ? AND is_available = 1'
        );
        $stmt->execute([$uid]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Mark pros offline if they stopped heartbeating (uninstall / kill / crash).
     */
    public function expireStaleOnlinePresence(): int
    {
        if (!$this->hasLastSeenColumn()) {
            return 0;
        }

        $ttl = self::ONLINE_PRESENCE_TTL_MINUTES;
        $stmt = $this->db->prepare(
            "UPDATE professionals
             SET is_available = 0, updated_at = NOW()
             WHERE is_available = 1
               AND (
                 last_seen_at IS NULL
                 OR last_seen_at < (NOW() - INTERVAL {$ttl} MINUTE)
               )"
        );
        $stmt->execute();

        return $stmt->rowCount();
    }

    /**
     * @param list<array{
     *   category_code: string,
     *   experience_years?: int,
     *   experience_start_year?: int,
     *   is_primary: bool,
     *   visit_fee_paise?: int
     * }> $skills
     */
    public function replaceSkills(string $uid, array $skills): void
    {
        $pro = $this->findByFirebaseUid($uid);
        if ($pro === null) {
            return;
        }
        $proId = (int) $pro['id'];
        $settings = new PlatformSettingsRepository();
        $fallbackFee = $settings->clampVisitFeePaise((int) ($pro['visit_fee_paise'] ?? 15000));

        $existingFees = [];
        $existingStarts = [];
        foreach ($this->getSkills($proId) as $row) {
            $code = (string) ($row['category_code'] ?? '');
            if ($code === '') {
                continue;
            }
            if ($this->hasSkillVisitFeeColumn()) {
                $existingFees[$code] = (int) ($row['visit_fee_paise'] ?? $fallbackFee);
            }
            $existingStarts[$code] = (int) ($row['experience_start_year']
                ?? \ProEnroll\Api\IstTime::startYearFromExperienceYears((int) ($row['experience_years'] ?? 0)));
        }

        $yearsChanging = false;
        foreach ($skills as $s) {
            $code = (string) ($s['category_code'] ?? '');
            if ($code === '' || !isset($existingStarts[$code])) {
                continue;
            }
            $newStart = $this->resolveStartYearFromSkillInput($s, $existingStarts[$code]);
            if ($newStart !== (int) $existingStarts[$code]) {
                $yearsChanging = true;
                break;
            }
        }

        if ($yearsChanging && !$this->isExperienceEditAllowed($pro)) {
            throw new \RuntimeException('EXPERIENCE_EDIT_LOCKED');
        }

        $this->db->prepare('DELETE FROM professional_skills WHERE professional_id = ?')->execute([$proId]);

        $hasStart = $this->hasExperienceStartYearColumn();
        $hasFee = $this->hasSkillVisitFeeColumn();

        if ($hasStart && $hasFee) {
            $stmt = $this->db->prepare(
                'INSERT INTO professional_skills
                 (professional_id, category_code, experience_years, experience_start_year, is_primary, visit_fee_paise)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
        } elseif ($hasStart) {
            $stmt = $this->db->prepare(
                'INSERT INTO professional_skills
                 (professional_id, category_code, experience_years, experience_start_year, is_primary)
                 VALUES (?, ?, ?, ?, ?)'
            );
        } elseif ($hasFee) {
            $stmt = $this->db->prepare(
                'INSERT INTO professional_skills
                 (professional_id, category_code, experience_years, is_primary, visit_fee_paise)
                 VALUES (?, ?, ?, ?, ?)'
            );
        } else {
            $stmt = $this->db->prepare(
                'INSERT INTO professional_skills (professional_id, category_code, experience_years, is_primary)
                 VALUES (?, ?, ?, ?)'
            );
        }

        foreach ($skills as $s) {
            $code = (string) $s['category_code'];
            $startYear = $this->resolveStartYearFromSkillInput($s, $existingStarts[$code] ?? null);
            $years = \ProEnroll\Api\IstTime::experienceYearsFromStart($startYear);
            $fee = isset($s['visit_fee_paise'])
                ? (int) $s['visit_fee_paise']
                : ($existingFees[$code] ?? $this->categoryDefaultFeePaise($code) ?? $fallbackFee);
            $fee = $settings->clampVisitFeePaise($fee);
            $primary = !empty($s['is_primary']) ? 1 : 0;

            if ($hasStart && $hasFee) {
                $stmt->execute([$proId, $code, $years, $startYear, $primary, $fee]);
            } elseif ($hasStart) {
                $stmt->execute([$proId, $code, $years, $startYear, $primary]);
            } elseif ($hasFee) {
                $stmt->execute([$proId, $code, $years, $primary, $fee]);
            } else {
                $stmt->execute([$proId, $code, $years, $primary]);
            }
        }

        $this->syncLegacyVisitFeeFromSkills($proId);

        if ($yearsChanging && $this->canEditExperienceFlag($pro)) {
            $this->setCanEditExperience($proId, false);
            (new ExperienceEditRequestRepository())->markApprovedUsedForPro($proId);
        }
    }

    /**
     * @param array<string, mixed> $skill
     */
    private function resolveStartYearFromSkillInput(array $skill, ?int $existingStart): int
    {
        if (isset($skill['experience_start_year']) && (int) $skill['experience_start_year'] > 0) {
            return \ProEnroll\Api\IstTime::clampStartYear((int) $skill['experience_start_year']);
        }
        if (isset($skill['experience_years'])) {
            return \ProEnroll\Api\IstTime::startYearFromExperienceYears((int) $skill['experience_years']);
        }
        if ($existingStart !== null && $existingStart > 0) {
            return \ProEnroll\Api\IstTime::clampStartYear($existingStart);
        }

        return \ProEnroll\Api\IstTime::currentYear();
    }

    /**
     * Save per-service visiting charges. Also syncs professionals.visit_fee_paise.
     *
     * @param list<array{category_code: string, visit_fee_paise: int}> $fees
     */
    public function updateSkillVisitFees(string $uid, array $fees): void
    {
        $pro = $this->findByFirebaseUid($uid);
        if ($pro === null || $fees === []) {
            return;
        }
        $proId = (int) $pro['id'];
        $settings = new PlatformSettingsRepository();

        if ($this->hasSkillVisitFeeColumn()) {
            $stmt = $this->db->prepare(
                'UPDATE professional_skills
                 SET visit_fee_paise = ?
                 WHERE professional_id = ? AND category_code = ?'
            );
            foreach ($fees as $row) {
                $code = trim((string) ($row['category_code'] ?? ''));
                if ($code === '') {
                    continue;
                }
                $fee = $settings->clampVisitFeePaise((int) ($row['visit_fee_paise'] ?? 0));
                $stmt->execute([$fee, $proId, $code]);
            }
        }

        // Always keep legacy column in sync (primary skill fee, else first fee).
        $legacy = null;
        foreach ($fees as $row) {
            $fee = $settings->clampVisitFeePaise((int) ($row['visit_fee_paise'] ?? 0));
            if ($legacy === null) {
                $legacy = $fee;
            }
        }
        $skills = $this->getSkills($proId);
        foreach ($skills as $s) {
            if (!empty($s['is_primary'])) {
                $legacy = $settings->clampVisitFeePaise((int) ($s['visit_fee_paise'] ?? $legacy ?? 15000));
                break;
            }
        }
        if ($legacy !== null) {
            $this->updateProfile($uid, ['visit_fee_paise' => $legacy]);
        } else {
            $this->syncLegacyVisitFeeFromSkills($proId);
        }
    }

    /** Resolve visit fee for a category (skill fee → profile fee → category default). */
    public function resolveVisitFeePaise(int $professionalId, ?string $categoryCode = null): int
    {
        $settings = new PlatformSettingsRepository();
        $pro = $this->findById($professionalId);
        $fallback = $settings->clampVisitFeePaise((int) ($pro['visit_fee_paise'] ?? 15000));

        if ($categoryCode === null || $categoryCode === '') {
            return $fallback;
        }

        foreach ($this->getSkills($professionalId) as $s) {
            if ((string) ($s['category_code'] ?? '') !== $categoryCode) {
                continue;
            }
            if (isset($s['visit_fee_paise']) && (int) $s['visit_fee_paise'] > 0) {
                return $settings->clampVisitFeePaise((int) $s['visit_fee_paise']);
            }
            break;
        }

        return $settings->clampVisitFeePaise(
            $this->categoryDefaultFeePaise($categoryCode) ?? $fallback,
        );
    }

    /** @return list<array<string, mixed>> */
    public function getSkills(int $professionalId): array
    {
        $cols = ['category_code', 'experience_years', 'is_primary'];
        if ($this->hasExperienceStartYearColumn()) {
            $cols[] = 'experience_start_year';
        }
        if ($this->hasSkillVisitFeeColumn()) {
            $cols[] = 'visit_fee_paise';
        }
        $sql = 'SELECT ' . implode(', ', $cols)
            . ' FROM professional_skills WHERE professional_id = ?';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$professionalId]);
        $rows = $stmt->fetchAll();
        if (!is_array($rows)) {
            return [];
        }

        $settings = new PlatformSettingsRepository();
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $code = (string) ($row['category_code'] ?? '');
            $fee = isset($row['visit_fee_paise'])
                ? (int) $row['visit_fee_paise']
                : ($this->categoryDefaultFeePaise($code) ?? 15000);

            if (isset($row['experience_start_year']) && (int) $row['experience_start_year'] > 0) {
                $startYear = \ProEnroll\Api\IstTime::clampStartYear((int) $row['experience_start_year']);
            } else {
                $startYear = \ProEnroll\Api\IstTime::startYearFromExperienceYears(
                    (int) ($row['experience_years'] ?? 0),
                );
            }
            $years = \ProEnroll\Api\IstTime::experienceYearsFromStart($startYear);

            $out[] = [
                'category_code' => $code,
                'experience_start_year' => $startYear,
                'experience_years' => $years,
                'is_primary' => (bool) ($row['is_primary'] ?? false),
                'visit_fee_paise' => $settings->clampVisitFeePaise($fee > 0 ? $fee : 15000),
            ];
        }

        return $out;
    }

    private function hasExperienceStartYearColumn(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $stmt = $this->db->query("SHOW COLUMNS FROM professional_skills LIKE 'experience_start_year'");
            $cached = $stmt !== false && (bool) $stmt->fetch();
        } catch (\Throwable) {
            $cached = false;
        }

        return $cached;
    }

    private function syncLegacyVisitFeeFromSkills(int $professionalId): void
    {
        $skills = $this->getSkills($professionalId);
        if ($skills === []) {
            return;
        }
        $settings = new PlatformSettingsRepository();
        $fee = null;
        foreach ($skills as $s) {
            if (!empty($s['is_primary'])) {
                $fee = (int) $s['visit_fee_paise'];
                break;
            }
        }
        $fee ??= (int) $skills[0]['visit_fee_paise'];
        $fee = $settings->clampVisitFeePaise($fee);
        $stmt = $this->db->prepare(
            'UPDATE professionals SET visit_fee_paise = ?, updated_at = NOW() WHERE id = ?'
        );
        $stmt->execute([$fee, $professionalId]);
    }

    private function categoryDefaultFeePaise(string $code): ?int
    {
        foreach (\ProEnroll\Api\ReferenceData::staticCategories() as $c) {
            if (($c['code'] ?? '') === $code) {
                return (int) ($c['default_visit_fee_paise'] ?? 15000);
            }
        }

        return null;
    }

    private function hasSkillVisitFeeColumn(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $stmt = $this->db->query("SHOW COLUMNS FROM professional_skills LIKE 'visit_fee_paise'");
            $cached = $stmt !== false && (bool) $stmt->fetch();
        } catch (\Throwable) {
            $cached = false;
        }

        return $cached;
    }

    /**
     * Post-login / post-OTP route for enrolled professionals (sign-in or sign-up).
     *
     * @param array<string, mixed> $profile From [profilePayload]
     */
    public function resolveNextRouteFromProfile(array $profile): string
    {
        if (($profile['registered'] ?? false) !== true) {
            return '/onboard/category';
        }

        $skills = $profile['skills'] ?? [];
        if (!is_array($skills) || $skills === []) {
            return '/onboard/category';
        }

        $fullName = $profile['full_name'] ?? null;
        if (!is_string($fullName) || trim($fullName) === '') {
            return '/onboard/experience';
        }

        if (($profile['city_id'] ?? null) === null) {
            return '/onboard/location';
        }

        return match ((string) ($profile['kyc_status'] ?? 'not_started')) {
            'verified' => '/home',
            'in_review' => '/kyc/pending',
            'aadhaar_pending' => '/kyc/aadhaar',
            'selfie_pending' => '/kyc/selfie',
            default => '/kyc',
        };
    }

    /**
     * Search enrolled technicians for customer app (online + verified KYC only).
     *
     * @return list<array<string, mixed>>
     */
    public function searchForCustomer(
        int $cityId,
        ?string $categoryCode = null,
        ?string $query = null,
        ?float $customerLat = null,
        ?float $customerLng = null,
        ?int $excludeCustomerId = null,
        ?int $excludeProfessionalId = null,
        bool $offlineOnly = false,
    ): array {
        $useGeo = $customerLat !== null && $customerLng !== null;

        $heldFilter = $this->hasListingHeldColumn()
            ? ' AND COALESCE(p.listing_held, 0) = 0'
            : '';

        // Drop ghost-online pros (app uninstalled / no heartbeat).
        $this->expireStaleOnlinePresence();

        $presenceFilter = '';
        if ($this->hasLastSeenColumn()) {
            $ttl = self::ONLINE_PRESENCE_TTL_MINUTES;
            $presenceFilter = " AND p.last_seen_at IS NOT NULL
              AND p.last_seen_at >= (NOW() - INTERVAL {$ttl} MINUTE)";
        }

        $onlineFilter = 'p.is_available = 1' . $presenceFilter . (new WorkingHoursRepository())->sqlNowFilter('p');
        if ($offlineOnly) {
            $onlineFilter = "NOT ({$onlineFilter})";
            if ($this->hasLastSeenColumn()) {
                // Long gone pros would never see the request.
                $days = self::ADVANCE_LAST_SEEN_DAYS;
                $onlineFilter .= " AND p.last_seen_at >= (NOW() - INTERVAL {$days} DAY)";
            }
        }

        // Hide pros this customer already has an in-process booking with.
        $busyProFilter = '';
        $params = [];
        if ($excludeCustomerId !== null && $excludeCustomerId > 0) {
            $busyProFilter = " AND p.id NOT IN (
                SELECT DISTINCT sb.professional_id
                FROM service_bookings sb
                WHERE sb.customer_id = ?
                  AND sb.status IN (
                    'confirmed', 'en_route', 'arrived', 'in_progress', 'awaiting_payment'
                  )
            )";
            $params[] = $excludeCustomerId;
        }

        // Same phone / dual-role user: never list yourself when booking a service.
        $selfFilter = '';
        if ($excludeProfessionalId !== null && $excludeProfessionalId > 0) {
            $selfFilter = ' AND p.id <> ?';
            $params[] = $excludeProfessionalId;
        }

        $sql = 'SELECT DISTINCT p.* FROM professionals p
                INNER JOIN professional_skills ps ON ps.professional_id = p.id
                WHERE p.full_name IS NOT NULL
                  AND p.kyc_status = \'verified\''
            . $heldFilter
            . ' AND ' . $onlineFilter
            . $busyProFilter
            . $selfFilter;

        if (!$useGeo) {
            $sql .= ' AND p.city_id = ?';
            $params[] = $cityId;
        } else {
            // Cheap bounding-box prefilter (max work radius + margin). The exact
            // per-pro work-radius check runs below; this just keeps far-away pros
            // (other cities/states) out of the PHP loop.
            $boxKm = self::MAX_WORK_RADIUS_KM + 5;
            $dLat = $boxKm / 111.0;
            $dLng = $boxKm / max(0.01, 111.0 * cos(deg2rad($customerLat)));
            // Pros without a saved home pin are placed at their city centre.
            $nearCityIds = self::cityIdsNear($customerLat, $customerLng, $boxKm);
            if ($nearCityIds === []) {
                $nearCityIds = [0];
            }
            $cityPlaceholders = implode(',', array_fill(0, count($nearCityIds), '?'));
            $sql .= " AND (
                (p.home_lat IS NOT NULL AND p.home_lng IS NOT NULL
                  AND p.home_lat BETWEEN ? AND ? AND p.home_lng BETWEEN ? AND ?)
                OR ((p.home_lat IS NULL OR p.home_lng IS NULL) AND p.city_id IN ({$cityPlaceholders}))
            )";
            array_push(
                $params,
                $customerLat - $dLat,
                $customerLat + $dLat,
                $customerLng - $dLng,
                $customerLng + $dLng,
                ...$nearCityIds,
            );
        }

        if ($categoryCode !== null && $categoryCode !== '') {
            $sql .= ' AND ps.category_code = ?';
            $params[] = $categoryCode;
        }
        if ($query !== null && trim($query) !== '') {
            $sql .= ' AND (p.full_name LIKE ? OR ps.category_code LIKE ?)';
            $q = '%' . trim($query) . '%';
            $params[] = $q;
            $params[] = $q;
        }

        $sql .= ' ORDER BY p.is_available DESC, p.kyc_status = \'verified\' DESC,
                  p.rating_avg DESC, p.jobs_completed DESC';

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        // City-only search: use city center for distance labels/sorting, but do NOT
        // drop pros by work-radius (that wrongly hides e.g. Tindivanam after switching
        // from Pondicherry). Radius enforce is only for live GPS "near me" search:
        // there we only list pros whose work area covers the customer, matching the
        // "outside service area" check at booking time.
        $hadCustomerGps = $useGeo;
        if ($customerLat === null || $customerLng === null) {
            $city = \ProEnroll\Api\ReferenceData::cityById($cityId);
            if ($city !== null) {
                $customerLat = (float) $city['latitude'];
                $customerLng = (float) $city['longitude'];
            }
        }

        $out = [];
        foreach ($rows as $pro) {
            $item = $this->buildCustomerProPayload(
                $pro,
                $categoryCode,
                $customerLat,
                $customerLng,
                enforceRadius: $hadCustomerGps,
            );
            if ($item !== null) {
                $out[] = $item;
            }
        }
        usort($out, static function (array $a, array $b): int {
            $da = $a['distance_km'] ?? PHP_FLOAT_MAX;
            $db = $b['distance_km'] ?? PHP_FLOAT_MAX;
            return $da <=> $db;
        });
        return $out;
    }

    /**
     * Customer-facing pro card / detail payload.
     *
     * @param array<string, mixed> $pro Row from professionals table
     * @return array<string, mixed>|null
     */
    public function buildCustomerProPayload(
        array $pro,
        ?string $categoryCode = null,
        ?float $customerLat = null,
        ?float $customerLng = null,
        bool $enforceRadius = false,
    ): ?array {
        $skills = $this->getSkills((int) $pro['id']);
        if ($skills === []) {
            return null;
        }

        $primary = null;
        foreach ($skills as $s) {
            if ($s['is_primary']) {
                $primary = $s['category_code'];
                break;
            }
        }
        $primary ??= $skills[0]['category_code'] ?? 'ac';

        if ($categoryCode !== null && $categoryCode !== '') {
            $hasCat = false;
            foreach ($skills as $s) {
                if ($s['category_code'] === $categoryCode) {
                    $hasCat = true;
                    $primary = $categoryCode;
                    break;
                }
            }
            if (!$hasCat) {
                return null;
            }
        }

        $cityId = (int) $pro['city_id'];
        if ($customerLat === null || $customerLng === null) {
            $city = \ProEnroll\Api\ReferenceData::cityById($cityId);
            if ($city !== null) {
                $customerLat = (float) $city['latitude'];
                $customerLng = (float) $city['longitude'];
            }
        }

        $proLat = $pro['home_lat'] !== null ? (float) $pro['home_lat'] : null;
        $proLng = $pro['home_lng'] !== null ? (float) $pro['home_lng'] : null;

        $dist = null;
        if ($customerLat !== null && $customerLng !== null) {
            if ($proLat !== null && $proLng !== null) {
                $dist = self::haversineKm($customerLat, $customerLng, $proLat, $proLng);
            } else {
                $city = \ProEnroll\Api\ReferenceData::cityById($cityId);
                if ($city !== null) {
                    $dist = self::haversineKm(
                        $customerLat,
                        $customerLng,
                        (float) $city['latitude'],
                        (float) $city['longitude'],
                    );
                }
            }
            if ($dist !== null && $enforceRadius && $dist > (int) $pro['work_radius_km']) {
                return null;
            }
        }

        return [
            'id' => (string) $pro['id'],
            'full_name' => $pro['full_name'],
            // Public payload (search / pro page, no login needed): never the full
            // number. Customers get it on their booking once they've booked.
            'phone_e164' => null,
            'phone_masked' => self::maskPhone($pro['phone_e164'] ?? ''),
            'city_id' => $cityId,
            'work_radius_km' => (int) $pro['work_radius_km'],
            // Same rule as resolveVisitFeePaise(), from the rows already loaded
            // (avoids 2–3 extra queries per pro in search lists).
            'visit_fee_paise' => $this->visitFeeFromSkills(
                $pro,
                $skills,
                is_string($categoryCode) && $categoryCode !== '' ? $categoryCode : (string) $primary,
            ),
            'is_available' => (bool) $pro['is_available'],
            'kyc_verified' => $pro['kyc_status'] === 'verified',
            'kyc_status' => $pro['kyc_status'],
            'rating_avg' => (float) $pro['rating_avg'],
            'rating_count' => (int) $pro['rating_count'],
            'jobs_completed' => (int) $pro['jobs_completed'],
            'pro_score' => (int) $pro['pro_score'],
            'profile_photo_url' => $this->resolveProfilePhotoUrl((int) $pro['id']),
            'distance_km' => $dist,
            // Service-area centre, rounded to 2 decimals (~1 km) so a pro's
            // exact home is never published. Distances above use the exact pin.
            'home_lat' => $proLat !== null ? round($proLat, 2) : null,
            'home_lng' => $proLng !== null ? round($proLng, 2) : null,
            'primary_category_code' => $primary,
            'skills' => array_map(fn ($s) => [
                'category_code' => $s['category_code'],
                'experience_years' => (int) $s['experience_years'],
                'experience_start_year' => (int) ($s['experience_start_year'] ?? \ProEnroll\Api\IstTime::currentYear()),
                'is_primary' => (bool) $s['is_primary'],
                'visit_fee_paise' => $this->visitFeeFromSkills($pro, $skills, (string) $s['category_code']),
            ], $skills),
        ];
    }

    private ?PlatformSettingsRepository $feeSettings = null;

    /**
     * Visit fee for one category: skill fee → category default → profile fee,
     * clamped to platform limits. Mirrors resolveVisitFeePaise().
     *
     * @param array<string, mixed> $pro
     * @param list<array<string, mixed>> $skills
     */
    private function visitFeeFromSkills(array $pro, array $skills, string $categoryCode): int
    {
        $this->feeSettings ??= new PlatformSettingsRepository();
        $settings = $this->feeSettings;
        $fallback = $settings->clampVisitFeePaise((int) ($pro['visit_fee_paise'] ?? 15000));
        if ($categoryCode === '') {
            return $fallback;
        }
        foreach ($skills as $s) {
            if ((string) ($s['category_code'] ?? '') !== $categoryCode) {
                continue;
            }
            if (isset($s['visit_fee_paise']) && (int) $s['visit_fee_paise'] > 0) {
                return $settings->clampVisitFeePaise((int) $s['visit_fee_paise']);
            }
            break;
        }
        return $settings->clampVisitFeePaise(
            $this->categoryDefaultFeePaise($categoryCode) ?? $fallback,
        );
    }

    public static function haversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        return round($r * $c, 1);
    }

    /**
     * Why this pro cannot serve the point, or null when it is in their area.
     * The app only knows a rounded centre, so 1 km is allowed on top of the radius.
     *
     * @param array<string, mixed> $pro
     */
    public static function serviceAreaError(array $pro, float $lat, float $lng): ?string
    {
        $pinLat = isset($pro['home_lat']) ? (float) $pro['home_lat'] : null;
        $pinLng = isset($pro['home_lng']) ? (float) $pro['home_lng'] : null;
        if ($pinLat === null || $pinLng === null) {
            $city = \ProEnroll\Api\ReferenceData::cityById((int) $pro['city_id']);
            if ($city === null) {
                return null;
            }
            $pinLat = (float) $city['latitude'];
            $pinLng = (float) $city['longitude'];
        }

        $km = self::haversineKm($lat, $lng, $pinLat, $pinLng);
        $radiusKm = max(1, (int) ($pro['work_radius_km'] ?? 5));
        if ($km <= $radiusKm + 1.0) {
            return null;
        }

        return sprintf('This address is outside the professional\'s service area (%.1f km, max %d km).', $km, $radiusKm);
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM professionals WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Which categories a customer at this location can book.
     *
     * A category is available when at least one approved (KYC verified, not
     * paused) professional with that skill covers the customer: the distance
     * from the pro's home pin (or their city centre) to the customer is within
     * the pro's own work radius. Online status is reported separately so tiles
     * don't flicker as pros go online/offline.
     *
     * Without GPS the city centre stands in for the customer.
     *
     * @return array{available: list<string>, pros: array<string, int>, online: array<string, int>}
     */
    public function categoryAvailability(int $cityId, ?float $lat, ?float $lng): array
    {
        // City-only (no GPS): also count every pro in that city, matching the
        // city search (which does not apply work radius).
        $sameCityCounts = $lat === null || $lng === null;
        if ($lat === null || $lng === null) {
            $city = \ProEnroll\Api\ReferenceData::cityById($cityId);
            if ($city === null) {
                return ['available' => [], 'pros' => [], 'online' => []];
            }
            $lat = (float) $city['latitude'];
            $lng = (float) $city['longitude'];
        }

        $heldFilter = $this->hasListingHeldColumn() ? ' AND COALESCE(p.listing_held, 0) = 0' : '';
        $onlineExpr = 'p.is_available = 1';
        if ($this->hasLastSeenColumn()) {
            $ttl = self::ONLINE_PRESENCE_TTL_MINUTES;
            $onlineExpr .= " AND p.last_seen_at IS NOT NULL AND p.last_seen_at >= (NOW() - INTERVAL {$ttl} MINUTE)";
        }
        // Outside working hours a pro still covers the area (tile stays on)
        // but does not count as online.
        $hoursFilter = (new WorkingHoursRepository())->sqlNowFilter('p');
        if ($hoursFilter !== '') {
            $onlineExpr .= ' ' . $hoursFilter;
        }

        // Same bounding-box prefilter as the GPS search.
        $boxKm = self::MAX_WORK_RADIUS_KM + 5;
        $dLat = $boxKm / 111.0;
        $dLng = $boxKm / max(0.01, 111.0 * cos(deg2rad($lat)));
        $nearCityIds = self::cityIdsNear($lat, $lng, $boxKm);
        if ($nearCityIds === []) {
            $nearCityIds = [0];
        }
        $cityPlaceholders = implode(',', array_fill(0, count($nearCityIds), '?'));

        $sql = "SELECT p.id, p.city_id, p.home_lat, p.home_lng, p.work_radius_km,
                       ({$onlineExpr}) AS is_online, ps.category_code
                FROM professionals p
                INNER JOIN professional_skills ps ON ps.professional_id = p.id
                WHERE p.full_name IS NOT NULL
                  AND p.kyc_status = 'verified'{$heldFilter}
                  AND (
                    (p.home_lat IS NOT NULL AND p.home_lng IS NOT NULL
                      AND p.home_lat BETWEEN ? AND ? AND p.home_lng BETWEEN ? AND ?)
                    OR ((p.home_lat IS NULL OR p.home_lng IS NULL) AND p.city_id IN ({$cityPlaceholders}))
                    OR p.city_id = ?
                  )";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            $lat - $dLat, $lat + $dLat, $lng - $dLng, $lng + $dLng,
            ...$nearCityIds,
            $sameCityCounts ? $cityId : 0,
        ]);

        $pros = [];
        $online = [];
        $distanceCache = [];
        foreach ($stmt->fetchAll() as $r) {
            $proId = (int) $r['id'];
            if (!array_key_exists($proId, $distanceCache)) {
                $pLat = $r['home_lat'] !== null ? (float) $r['home_lat'] : null;
                $pLng = $r['home_lng'] !== null ? (float) $r['home_lng'] : null;
                if ($pLat === null || $pLng === null) {
                    $c = \ProEnroll\Api\ReferenceData::cityById((int) $r['city_id']);
                    $pLat = $c !== null ? (float) $c['latitude'] : null;
                    $pLng = $c !== null ? (float) $c['longitude'] : null;
                }
                $distanceCache[$proId] = ($pLat === null || $pLng === null)
                    ? null
                    : self::haversineKm($lat, $lng, $pLat, $pLng);
            }
            $dist = $distanceCache[$proId];
            $radius = max(1, (int) $r['work_radius_km']);
            $inCity = $sameCityCounts && (int) $r['city_id'] === $cityId;
            if (!$inCity && ($dist === null || $dist > $radius)) {
                continue;
            }
            $code = (string) $r['category_code'];
            $pros[$code] = ($pros[$code] ?? 0) + 1;
            if ((int) $r['is_online'] === 1) {
                $online[$code] = ($online[$code] ?? 0) + 1;
            }
        }

        // Keep the catalog order.
        $available = [];
        foreach (\ProEnroll\Api\ReferenceData::categories() as $c) {
            if (isset($pros[$c['code']])) {
                $available[] = (string) $c['code'];
            }
        }

        return ['available' => $available, 'pros' => $pros, 'online' => $online];
    }

    /** @return array<string, mixed>|null */
    public function customerDetail(
        int $id,
        ?string $categoryCode = null,
        ?float $customerLat = null,
        ?float $customerLng = null,
    ): ?array {
        $pro = $this->findById($id);
        if ($pro === null || $pro['full_name'] === null || trim((string) $pro['full_name']) === '') {
            return null;
        }

        $payload = $this->buildCustomerProPayload(
            $pro,
            $categoryCode,
            $customerLat,
            $customerLng,
            enforceRadius: false,
        );
        if ($payload !== null) {
            $payload['services'] = (new ServicePriceRepository())->offeredByProfessional($id);
            $payload['online_now'] = $this->isOnlineNow($pro);
            $payload['bookable'] = self::isBookable($pro);
            $hours = (new WorkingHoursRepository())->get($id);
            $payload['working_hours'] = $hours['set'] ? $hours['days'] : null;
        }

        return $payload;
    }

    /**
     * Approved and not paused; may be offline (advance booking).
     *
     * @param array<string, mixed> $pro Row from professionals
     */
    public static function isBookable(array $pro): bool
    {
        return ($pro['kyc_status'] ?? '') === 'verified' && (int) ($pro['listing_held'] ?? 0) !== 1;
    }

    /**
     * Bookable right now: switch on, recent heartbeat, approved, not paused,
     * and inside their working hours (if they set any).
     *
     * @param array<string, mixed> $pro Row from professionals
     */
    public function isOnlineNow(array $pro): bool
    {
        if ((int) ($pro['is_available'] ?? 0) !== 1 || ($pro['kyc_status'] ?? '') !== 'verified') {
            return false;
        }
        if ((int) ($pro['listing_held'] ?? 0) === 1) {
            return false;
        }
        if ($this->hasLastSeenColumn()) {
            $seen = $pro['last_seen_at'] ?? null;
            if ($seen === null || strtotime((string) $seen) < time() - self::ONLINE_PRESENCE_TTL_MINUTES * 60) {
                return false;
            }
        }

        return (new WorkingHoursRepository())->isWorkingNow((int) $pro['id']);
    }

    public static function maskPhone(string $phone): string
    {
        if (strlen($phone) < 8) {
            return $phone;
        }
        return substr($phone, 0, 4) . ' xxx xx' . substr($phone, -2);
    }

    public function profilePayload(string $uid): array
    {
        $pro = $this->findByFirebaseUid($uid);
        if ($pro === null) {
            return ['registered' => false];
        }
        $proId = (int) $pro['id'];
        $proScore = (new ProScoreService($this->db))->recalculate($proId);
        $skills = $this->getSkills($proId);
        return [
            'registered' => true,
            'full_name' => $pro['full_name'],
            'phone_e164' => $pro['phone_e164'],
            'city_id' => $pro['city_id'] !== null ? (int) $pro['city_id'] : null,
            'work_radius_km' => (int) $pro['work_radius_km'],
            'visit_fee_paise' => (int) $pro['visit_fee_paise'],
            'is_available' => (bool) $pro['is_available'],
            'kyc_status' => $pro['kyc_status'],
            'aadhaar_last4' => $pro['aadhaar_last4'],
            'upi_id' => $pro['upi_id'],
            'bank_account_no' => $pro['bank_account_no'],
            'bank_ifsc' => $pro['bank_ifsc'],
            'rating_avg' => (float) $pro['rating_avg'],
            'rating_count' => (int) $pro['rating_count'],
            'jobs_completed' => (int) $pro['jobs_completed'],
            'pro_score' => $proScore,
            'profile_photo_url' => $this->resolveProfilePhotoUrl($proId),
            'language_code' => $pro['language_code'] ?? 'en',
            'free_bookings_used' => (int) ($pro['free_bookings_used'] ?? 0),
            'listing_held' => (bool) ($pro['listing_held'] ?? false),
            'can_edit_experience' => $this->isExperienceEditAllowed($pro),
            'experience_edit_request_status' => $this->latestExperienceEditRequestStatus((int) $pro['id']),
            'skills' => array_map(static fn ($s) => [
                'category_code' => $s['category_code'],
                'experience_years' => (int) $s['experience_years'],
                'experience_start_year' => (int) ($s['experience_start_year'] ?? \ProEnroll\Api\IstTime::currentYear()),
                'is_primary' => (bool) $s['is_primary'],
                'visit_fee_paise' => (int) ($s['visit_fee_paise'] ?? 15000),
            ], $skills),
        ];
    }

    /**
     * Prefer uploaded profile photo; fall back to KYC selfie.
     * Returns a viewable URL (presigned when S3 is private).
     */
    public function resolveProfilePhotoUrl(int $professionalId): ?string
    {
        try {
            if ($this->ensureProfilePhotoColumn()) {
                $stmt = $this->db->prepare(
                    'SELECT profile_photo_url FROM professionals WHERE id = ? LIMIT 1'
                );
                $stmt->execute([$professionalId]);
                $stored = trim((string) ($stmt->fetchColumn() ?: ''));
                if ($stored !== '') {
                    return $this->viewableUrl($stored);
                }
            }

            $hasFileUrl = false;
            try {
                $col = $this->db->query("SHOW COLUMNS FROM pro_documents LIKE 'file_url'");
                $hasFileUrl = $col && $col->fetch() !== false;
            } catch (\Throwable) {
            }

            $select = $hasFileUrl
                ? 'SELECT file_url, thumbnail_url FROM pro_documents
                   WHERE professional_id = ? AND kind = \'selfie\'
                   ORDER BY CASE status WHEN \'approved\' THEN 0 WHEN \'pending\' THEN 1 ELSE 2 END,
                            uploaded_at DESC
                   LIMIT 1'
                : 'SELECT thumbnail_url FROM pro_documents
                   WHERE professional_id = ? AND kind = \'selfie\'
                   ORDER BY CASE status WHEN \'approved\' THEN 0 WHEN \'pending\' THEN 1 ELSE 2 END,
                            uploaded_at DESC
                   LIMIT 1';
            $doc = $this->db->prepare($select);
            $doc->execute([$professionalId]);
            $row = $doc->fetch();
            if (!$row) {
                return null;
            }

            $raw = '';
            if ($hasFileUrl) {
                $raw = trim((string) ($row['file_url'] ?? ''));
            }
            if ($raw === '') {
                $raw = trim((string) ($row['thumbnail_url'] ?? ''));
            }
            if ($raw === '') {
                return null;
            }

            return $this->viewableUrl($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    public function setProfilePhotoUrl(int $professionalId, string $url): void
    {
        if (!$this->ensureProfilePhotoColumn()) {
            throw new \RuntimeException('profile_photo_url column is not available');
        }
        $this->db->prepare(
            'UPDATE professionals
             SET profile_photo_url = ?, updated_at = NOW()
             WHERE id = ?'
        )->execute([trim($url), $professionalId]);
    }

    private function viewableUrl(string $raw): string
    {
        try {
            $s3 = new S3StorageService();
            if ($s3->isConfigured()) {
                $signed = $s3->presignGetUrl($raw, 3600);
                if (is_string($signed) && $signed !== '') {
                    return $signed;
                }
            }
        } catch (\Throwable) {
        }

        return $raw;
    }

    private static ?bool $hasProfilePhotoColumn = null;

    private function ensureProfilePhotoColumn(): bool
    {
        if (self::$hasProfilePhotoColumn !== null) {
            return self::$hasProfilePhotoColumn;
        }
        try {
            $stmt = $this->db->query("SHOW COLUMNS FROM professionals LIKE 'profile_photo_url'");
            if ($stmt && $stmt->fetch()) {
                self::$hasProfilePhotoColumn = true;
                return true;
            }
            $this->db->exec(
                'ALTER TABLE professionals
                 ADD COLUMN profile_photo_url VARCHAR(1024) NULL AFTER face_match_score'
            );
            self::$hasProfilePhotoColumn = true;
            return true;
        } catch (\Throwable) {
            self::$hasProfilePhotoColumn = false;
            return false;
        }
    }

    public function incrementJobsCompleted(int $professionalId): void
    {
        $this->db->prepare(
            'UPDATE professionals SET jobs_completed = jobs_completed + 1, updated_at = NOW() WHERE id = ?'
        )->execute([$professionalId]);
        (new ProScoreService($this->db))->recalculate($professionalId);
    }

    public function incrementFreeBookingsUsed(int $professionalId): void
    {
        if (!$this->hasFreeBookingsUsedColumn()) {
            return;
        }
        $this->db->prepare(
            'UPDATE professionals
             SET free_bookings_used = free_bookings_used + 1, updated_at = NOW()
             WHERE id = ?'
        )->execute([$professionalId]);
    }

    /** Hold listing: go offline and hide from customer search. */
    public function holdListing(int $professionalId): void
    {
        if ($this->hasListingHeldColumn()) {
            $this->db->prepare(
                'UPDATE professionals
                 SET listing_held = 1, is_available = 0, updated_at = NOW()
                 WHERE id = ?'
            )->execute([$professionalId]);
        } else {
            $this->db->prepare(
                'UPDATE professionals SET is_available = 0, updated_at = NOW() WHERE id = ?'
            )->execute([$professionalId]);
        }
    }

    /** Clear listing hold (does not force online). */
    public function releaseListing(int $professionalId): void
    {
        if (!$this->hasListingHeldColumn()) {
            return;
        }
        $this->db->prepare(
            'UPDATE professionals
             SET listing_held = 0, updated_at = NOW()
             WHERE id = ? AND listing_held = 1'
        )->execute([$professionalId]);
    }

    public function isListingHeld(int $professionalId): bool
    {
        if (!$this->hasListingHeldColumn()) {
            return false;
        }
        $stmt = $this->db->prepare('SELECT listing_held FROM professionals WHERE id = ? LIMIT 1');
        $stmt->execute([$professionalId]);
        $v = $stmt->fetchColumn();

        return (int) $v === 1;
    }

    /**
     * After enrollment (name + city set), experience years are locked unless admin unlocks.
     *
     * @param array<string, mixed> $pro
     */
    public function isExperienceEditAllowed(array $pro): bool
    {
        // Feature off until migration 028 is applied.
        if (!$this->hasCanEditExperienceColumn()) {
            return true;
        }

        $enrolled = $pro['city_id'] !== null
            && trim((string) ($pro['full_name'] ?? '')) !== '';
        if (!$enrolled) {
            return true;
        }

        return $this->canEditExperienceFlag($pro);
    }

    /** @param array<string, mixed> $pro */
    public function canEditExperienceFlag(array $pro): bool
    {
        if (!$this->hasCanEditExperienceColumn()) {
            return false;
        }

        return (int) ($pro['can_edit_experience'] ?? 0) === 1;
    }

    public function setCanEditExperience(int $professionalId, bool $allowed): void
    {
        if (!$this->hasCanEditExperienceColumn()) {
            return;
        }
        $this->db->prepare(
            'UPDATE professionals
             SET can_edit_experience = ?, updated_at = NOW()
             WHERE id = ?'
        )->execute([$allowed ? 1 : 0, $professionalId]);
    }

    private function latestExperienceEditRequestStatus(int $professionalId): ?string
    {
        $row = (new ExperienceEditRequestRepository())->latestForProfessional($professionalId);
        if ($row === null) {
            return null;
        }
        $status = (string) ($row['status'] ?? '');

        return $status !== '' ? $status : null;
    }

    private function hasCanEditExperienceColumn(): bool
    {
        try {
            $stmt = $this->db->query("SHOW COLUMNS FROM professionals LIKE 'can_edit_experience'");

            return $stmt !== false && (bool) $stmt->fetch();
        } catch (\Throwable) {
            return false;
        }
    }

    private function hasListingHeldColumn(): bool
    {
        try {
            $stmt = $this->db->query("SHOW COLUMNS FROM professionals LIKE 'listing_held'");

            return $stmt !== false && (bool) $stmt->fetch();
        } catch (\Throwable) {
            return false;
        }
    }

    private function hasFreeBookingsUsedColumn(): bool
    {
        try {
            $stmt = $this->db->query("SHOW COLUMNS FROM professionals LIKE 'free_bookings_used'");

            return $stmt !== false && (bool) $stmt->fetch();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @var bool|null */
    private static ?bool $hasLastLocationColumns = null;

    public function hasLastLocationColumns(): bool
    {
        if (self::$hasLastLocationColumns !== null) {
            return self::$hasLastLocationColumns;
        }

        try {
            $stmt = $this->db->query("SHOW COLUMNS FROM professionals LIKE 'last_lat'");
            self::$hasLastLocationColumns = $stmt !== false && (bool) $stmt->fetch();
        } catch (\Throwable) {
            self::$hasLastLocationColumns = false;
        }

        return self::$hasLastLocationColumns;
    }

    public function updateLastLocation(int $professionalId, float $lat, float $lng): bool
    {
        if (!$this->hasLastLocationColumns()) {
            return false;
        }

        $stmt = $this->db->prepare(
            'UPDATE professionals
             SET last_lat = ?, last_lng = ?, last_location_at = NOW(), updated_at = NOW()
             WHERE id = ?'
        );
        $stmt->execute([$lat, $lng, $professionalId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Prefer fresh live GPS; fall back to home base.
     *
     * @param array<string, mixed> $pro
     * @return array{0: ?float, 1: ?float}
     */
    public static function resolveCoords(array $pro, int $maxAgeSeconds = 600): array
    {
        $lastLat = isset($pro['last_lat']) && $pro['last_lat'] !== null ? (float) $pro['last_lat'] : null;
        $lastLng = isset($pro['last_lng']) && $pro['last_lng'] !== null ? (float) $pro['last_lng'] : null;
        $lastAt = $pro['last_location_at'] ?? null;

        if ($lastLat !== null && $lastLng !== null && $lastAt !== null) {
            $age = time() - strtotime((string) $lastAt);
            if ($age >= 0 && $age <= $maxAgeSeconds) {
                return [$lastLat, $lastLng];
            }
        }

        $homeLat = isset($pro['home_lat']) && $pro['home_lat'] !== null ? (float) $pro['home_lat'] : null;
        $homeLng = isset($pro['home_lng']) && $pro['home_lng'] !== null ? (float) $pro['home_lng'] : null;

        return [$homeLat, $homeLng];
    }

    /** Rough ETA in minutes from distance (urban ~25 km/h). */
    public static function etaMinutesFromDistanceKm(float $distanceKm): int
    {
        if ($distanceKm <= 0.1) {
            return 5;
        }

        return max(5, (int) round(($distanceKm / 25.0) * 60.0));
    }
}
