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
}
