<?php

declare(strict_types=1);

namespace ProEnroll\Api\Services;

use PDO;
use ProEnroll\Api\Database;

/**
 * Services inside a category (AC → General service, Deep cleaning, …) and the
 * price each professional charges for them. Migration 034.
 */
final class ServicePriceRepository
{
    /** ₹10 – ₹50,000 per service. */
    public const MIN_PRICE_PAISE = 1000;
    public const MAX_PRICE_PAISE = 5000000;

    private static ?bool $available = null;

    private PDO $db;

    public function __construct()
    {
        $this->db = Database::connection();
    }

    /** False until migration 034 (and 009) has run; the API then works as before. */
    public function isAvailable(): bool
    {
        if (self::$available !== null) {
            return self::$available;
        }
        try {
            $tables = (int) $this->db->query(
                "SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME IN ('category_services', 'professional_service_prices', 'booking_services')"
            )->fetchColumn();
            $columns = (int) $this->db->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'service_bookings'
                   AND COLUMN_NAME IN ('services_total_paise', 'final_amount_paise')"
            )->fetchColumn();
            self::$available = $tables === 3 && $columns === 2;
        } catch (\Throwable) {
            self::$available = false;
        }

        return self::$available;
    }

    /**
     * Full catalog for the pro's enrolled categories, with their own prices.
     *
     * @return list<array<string, mixed>>
     */
    public function catalogForProfessional(int $professionalId): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        // Bind the codes instead of joining professional_skills: older tables may use
        // a different collation, and MySQL rejects a join across the two.
        $skills = $this->db->prepare(
            'SELECT category_code FROM professional_skills
             WHERE professional_id = ? ORDER BY is_primary DESC, category_code'
        );
        $skills->execute([$professionalId]);
        $codes = $skills->fetchAll(PDO::FETCH_COLUMN);
        if ($codes === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($codes), '?'));
        $stmt = $this->db->prepare(
            "SELECT s.id, s.category_code, s.code, s.name_en, s.name_ta,
                    s.suggested_price_paise, p.price_paise
             FROM category_services s
             LEFT JOIN professional_service_prices p
                    ON p.service_id = s.id AND p.professional_id = ?
             WHERE s.is_active = 1 AND s.category_code IN ($in)
             ORDER BY FIELD(s.category_code, $in), s.sort_order, s.id"
        );
        $stmt->execute([$professionalId, ...$codes, ...$codes]);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'category_code' => (string) $r['category_code'],
            'code' => (string) $r['code'],
            'name_en' => (string) $r['name_en'],
            'name_ta' => (string) $r['name_ta'],
            'suggested_price_paise' => (int) $r['suggested_price_paise'],
            'offered' => $r['price_paise'] !== null,
            'price_paise' => $r['price_paise'] !== null ? (int) $r['price_paise'] : null,
        ], $stmt->fetchAll());
    }

    /**
     * Only the services this pro offers — what customers can book.
     *
     * @return list<array<string, mixed>>
     */
    public function offeredByProfessional(int $professionalId, ?string $categoryCode = null): array
    {
        $out = [];
        foreach ($this->catalogForProfessional($professionalId) as $s) {
            if (!$s['offered'] || ($categoryCode !== null && $s['category_code'] !== $categoryCode)) {
                continue;
            }
            unset($s['offered'], $s['suggested_price_paise']);
            $out[] = $s;
        }

        return $out;
    }

    /**
     * Replace the pro's price list for their enrolled categories. Prices of
     * categories the pro has since removed are left alone.
     *
     * @param array<int, int> $pricesByServiceId service id → price in paise
     */
    public function savePrices(int $professionalId, array $pricesByServiceId): void
    {
        $allowed = array_column($this->catalogForProfessional($professionalId), 'id');
        foreach ($pricesByServiceId as $serviceId => $price) {
            if (!in_array($serviceId, $allowed, true)) {
                throw new \InvalidArgumentException('Service is not part of your enrolled categories');
            }
            if ($price < self::MIN_PRICE_PAISE || $price > self::MAX_PRICE_PAISE) {
                throw new \InvalidArgumentException(sprintf(
                    'Service price must be between ₹%d and ₹%d',
                    intdiv(self::MIN_PRICE_PAISE, 100),
                    intdiv(self::MAX_PRICE_PAISE, 100),
                ));
            }
        }

        $upsert = $this->db->prepare(
            'INSERT INTO professional_service_prices (professional_id, service_id, price_paise)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE price_paise = VALUES(price_paise)'
        );
        $delete = $this->db->prepare(
            'DELETE FROM professional_service_prices WHERE professional_id = ? AND service_id = ?'
        );

        $this->db->beginTransaction();
        try {
            foreach ($allowed as $serviceId) {
                if (isset($pricesByServiceId[$serviceId])) {
                    $upsert->execute([$professionalId, $serviceId, $pricesByServiceId[$serviceId]]);
                } else {
                    $delete->execute([$professionalId, $serviceId]);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return list<array<string, mixed>> */
    public function forBooking(int $bookingId): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        $stmt = $this->db->prepare(
            'SELECT service_id, name_en, name_ta, price_paise
             FROM booking_services WHERE booking_id = ? ORDER BY id'
        );
        $stmt->execute([$bookingId]);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['service_id'],
            'name_en' => (string) $r['name_en'],
            'name_ta' => (string) $r['name_ta'],
            'price_paise' => (int) $r['price_paise'],
        ], $stmt->fetchAll());
    }

    /**
     * Copy selected services onto a booking and set its total
     * (final_amount_paise = visit fee + services). Call inside a transaction.
     *
     * @param list<array<string, mixed>> $services rows from offeredByProfessional()
     */
    public function attachToBooking(int $bookingId, array $services): void
    {
        $insert = $this->db->prepare(
            'INSERT INTO booking_services (booking_id, service_id, name_en, name_ta, price_paise)
             VALUES (?, ?, ?, ?, ?)'
        );
        $total = 0;
        foreach ($services as $s) {
            $insert->execute([$bookingId, $s['id'], $s['name_en'], $s['name_ta'], $s['price_paise']]);
            $total += (int) $s['price_paise'];
        }
        $this->db->prepare(
            'UPDATE service_bookings
             SET services_total_paise = ?, final_amount_paise = visit_fee_paise + ?
             WHERE id = ?'
        )->execute([$total, $total, $bookingId]);
    }

    // ---- Admin catalog editor -------------------------------------------

    /**
     * Whole catalog (inactive too) with how many pros offer each service.
     *
     * @return list<array<string, mixed>>
     */
    public function adminList(?string $categoryCode = null): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        $where = $categoryCode !== null && $categoryCode !== '' ? 'WHERE s.category_code = ?' : '';
        $stmt = $this->db->prepare(
            "SELECT s.*, COUNT(p.id) AS pro_count
             FROM category_services s
             LEFT JOIN professional_service_prices p ON p.service_id = s.id
             {$where}
             GROUP BY s.id
             ORDER BY s.category_code, s.sort_order, s.id"
        );
        $stmt->execute($where === '' ? [] : [$categoryCode]);

        return array_map([self::class, 'adminPayload'], $stmt->fetchAll());
    }

    /**
     * @param array<string, mixed> $d category_code, name_en, name_ta?, suggested_price_paise, sort_order?, is_active?
     * @return array<string, mixed>
     */
    public function adminCreate(array $d): array
    {
        $category = trim((string) ($d['category_code'] ?? ''));
        if (!(new CategoryRepository())->isValidCode($category)) {
            throw new \InvalidArgumentException('Unknown or inactive category_code');
        }
        $clean = self::adminValidate($d, null);
        $code = self::slug((string) ($d['code'] ?? '') !== '' ? (string) $d['code'] : $clean['name_en']);
        if ($code === '') {
            throw new \InvalidArgumentException('Could not make a code from the name; pass code (a-z, 0-9, _).');
        }
        $dup = $this->db->prepare('SELECT 1 FROM category_services WHERE category_code = ? AND code = ?');
        $dup->execute([$category, $code]);
        if ($dup->fetchColumn()) {
            throw new \InvalidArgumentException("A service with code '{$code}' already exists in this category");
        }
        if ($clean['sort_order'] === null) {
            $max = $this->db->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM category_services WHERE category_code = ?');
            $max->execute([$category]);
            $clean['sort_order'] = (int) $max->fetchColumn() + 10;
        }
        $this->db->prepare(
            'INSERT INTO category_services
                (category_code, code, name_en, name_ta, suggested_price_paise, sort_order, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $category, $code, $clean['name_en'], $clean['name_ta'], $clean['suggested_price_paise'],
            $clean['sort_order'], $clean['is_active'] ? 1 : 0,
        ]);

        return $this->adminFind((int) $this->db->lastInsertId()) ?? [];
    }

    /**
     * Rename, re-price the suggestion, reorder or switch a service on/off.
     * Pros' own prices are never changed. Switching off hides it from new
     * bookings; existing bookings keep their copy.
     *
     * @param array<string, mixed> $d
     * @return array<string, mixed>|null
     */
    public function adminUpdate(int $id, array $d): ?array
    {
        $existing = $this->adminFind($id);
        if ($existing === null) {
            return null;
        }
        $clean = self::adminValidate($d, $existing);
        $this->db->prepare(
            'UPDATE category_services
             SET name_en = ?, name_ta = ?, suggested_price_paise = ?, sort_order = ?, is_active = ?
             WHERE id = ?'
        )->execute([
            $clean['name_en'], $clean['name_ta'], $clean['suggested_price_paise'],
            $clean['sort_order'] ?? $existing['sort_order'], $clean['is_active'] ? 1 : 0, $id,
        ]);

        return $this->adminFind($id);
    }

    /** @return array<string, mixed>|null */
    private function adminFind(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT s.*, (SELECT COUNT(*) FROM professional_service_prices p WHERE p.service_id = s.id) AS pro_count
             FROM category_services s WHERE s.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row ? self::adminPayload($row) : null;
    }

    /**
     * @param array<string, mixed> $d
     * @param array<string, mixed>|null $existing
     * @return array{name_en: string, name_ta: string, suggested_price_paise: int, sort_order: ?int, is_active: bool}
     */
    private static function adminValidate(array $d, ?array $existing): array
    {
        $name = trim((string) ($d['name_en'] ?? $existing['name_en'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new \InvalidArgumentException('name_en is required (up to 100 characters)');
        }
        $nameTa = trim((string) ($d['name_ta'] ?? $existing['name_ta'] ?? ''));
        if (mb_strlen($nameTa) > 160) {
            throw new \InvalidArgumentException('name_ta is too long (up to 160 characters)');
        }
        $price = (int) ($d['suggested_price_paise'] ?? $existing['suggested_price_paise'] ?? 0);
        if ($price < self::MIN_PRICE_PAISE || $price > self::MAX_PRICE_PAISE) {
            throw new \InvalidArgumentException(sprintf(
                'Suggested price must be between ₹%d and ₹%d',
                intdiv(self::MIN_PRICE_PAISE, 100),
                intdiv(self::MAX_PRICE_PAISE, 100),
            ));
        }
        $sort = isset($d['sort_order']) && is_numeric($d['sort_order'])
            ? max(0, min(65535, (int) $d['sort_order'])) : null;
        $active = array_key_exists('is_active', $d)
            ? filter_var($d['is_active'], FILTER_VALIDATE_BOOLEAN)
            : (bool) ($existing['is_active'] ?? true);

        return [
            'name_en' => $name,
            'name_ta' => $nameTa,
            'suggested_price_paise' => $price,
            'sort_order' => $sort,
            'is_active' => $active,
        ];
    }

    private static function slug(string $s): string
    {
        $s = strtolower(trim($s));
        $s = (string) preg_replace('/[^a-z0-9]+/', '_', $s);

        return substr(trim($s, '_'), 0, 48);
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function adminPayload(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'category_code' => (string) $r['category_code'],
            'code' => (string) $r['code'],
            'name_en' => (string) $r['name_en'],
            'name_ta' => (string) $r['name_ta'],
            'suggested_price_paise' => (int) $r['suggested_price_paise'],
            'sort_order' => (int) $r['sort_order'],
            'is_active' => (bool) $r['is_active'],
            'pro_count' => (int) ($r['pro_count'] ?? 0),
        ];
    }
}
