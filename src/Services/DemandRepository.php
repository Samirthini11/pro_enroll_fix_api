<?php

declare(strict_types=1);

namespace ProEnroll\Api\Services;

use PDO;
use ProEnroll\Api\Database;
use ProEnroll\Api\ReferenceData;

/**
 * What customers look for, and where (migration 035).
 *
 * Locations are stored rounded to 2 decimals (~1 km), never an exact
 * address. Used for the pro "Demand in my area" card and the admin
 * coverage-gaps view.
 */
final class DemandRepository
{
    public const SOURCES = ['tap', 'search', 'booking'];
    private const DEDUPE_MINUTES = 10;

    private static ?bool $available = null;
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::connection();
    }

    public function isAvailable(): bool
    {
        return self::$available ??= TableCheck::exists($this->db, 'customer_demand_events');
    }

    /**
     * Record one look-up. Repeats by the same customer (or, signed out, the
     * same ~1 km spot) for the same category within 10 minutes count once.
     * Never throws: demand logging must not break a booking or a search.
     */
    public function log(
        string $categoryCode,
        ?int $cityId,
        ?float $lat,
        ?float $lng,
        ?int $customerId,
        string $source,
        bool $wasAvailable,
    ): bool {
        if (!$this->isAvailable() || $categoryCode === '' || strlen($categoryCode) > 32) {
            return false;
        }
        if (!in_array($source, self::SOURCES, true)) {
            $source = 'tap';
        }
        if ($cityId !== null && ReferenceData::cityById($cityId) === null) {
            $cityId = null;
        }
        if ($lat === null || $lng === null || abs($lat) > 90 || abs($lng) > 180) {
            $lat = $lng = null;
        } else {
            $lat = round($lat, 2);
            $lng = round($lng, 2);
        }
        if ($cityId === null && $lat === null) {
            return false; // nowhere to place it
        }

        try {
            $window = self::DEDUPE_MINUTES;
            if ($customerId !== null) {
                $dup = $this->db->prepare(
                    "SELECT 1 FROM customer_demand_events
                     WHERE customer_id = ? AND category_code = ? AND source = ?
                       AND created_at >= (NOW() - INTERVAL {$window} MINUTE) LIMIT 1"
                );
                $dup->execute([$customerId, $categoryCode, $source]);
            } else {
                $dup = $this->db->prepare(
                    "SELECT 1 FROM customer_demand_events
                     WHERE customer_id IS NULL AND category_code = ? AND source = ?
                       AND city_id <=> ? AND lat <=> ? AND lng <=> ?
                       AND created_at >= (NOW() - INTERVAL {$window} MINUTE) LIMIT 1"
                );
                $dup->execute([$categoryCode, $source, $cityId, $lat, $lng]);
            }
            if ($dup->fetchColumn()) {
                return false;
            }
            $this->db->prepare(
                'INSERT INTO customer_demand_events
                    (category_code, city_id, lat, lng, customer_id, source, was_available)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$categoryCode, $cityId, $lat, $lng, $customerId, $source, $wasAvailable ? 1 : 0]);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Demand around a professional for the last $days days, per category.
     * Events without GPS are placed at their city centre.
     *
     * @param list<string> $myCodes the pro's own categories (flagged in the result)
     * @param ?int $skipCustomerId the pro's own customer account (their taps are not demand)
     * @param int $myCustomers out: different customers behind the pro's own categories
     * @return list<array{category_code: string, searches: int, bookings: int, unserved: int, customers: int, mine: bool}>
     */
    public function near(
        float $lat,
        float $lng,
        int $radiusKm,
        array $myCodes,
        int $days = 7,
        ?int $skipCustomerId = null,
        int &$myCustomers = 0,
    ): array {
        $myCustomers = 0;
        if (!$this->isAvailable()) {
            return [];
        }
        $days = max(1, min(90, $days));
        $radiusKm = max(1, min(ProRepository::MAX_WORK_RADIUS_KM, $radiusKm));

        $dLat = ($radiusKm + 2) / 111.0;
        $dLng = ($radiusKm + 2) / max(0.01, 111.0 * cos(deg2rad($lat)));
        $nearCities = [];
        foreach (ReferenceData::cities() as $c) {
            if (ProRepository::haversineKm($lat, $lng, (float) $c['latitude'], (float) $c['longitude']) <= $radiusKm + 2) {
                $nearCities[] = (int) $c['id'];
            }
        }
        $cityIn = $nearCities === [] ? '0' : implode(',', $nearCities);

        $stmt = $this->db->prepare(
            "SELECT category_code, city_id, lat, lng, customer_id, source, was_available
             FROM customer_demand_events
             WHERE created_at >= (NOW() - INTERVAL {$days} DAY)
               AND (
                 (lat IS NOT NULL AND lat BETWEEN ? AND ? AND lng BETWEEN ? AND ?)
                 OR (lat IS NULL AND city_id IN ({$cityIn}))
               )"
        );
        $stmt->execute([$lat - $dLat, $lat + $dLat, $lng - $dLng, $lng + $dLng]);

        $by = [];
        $people = [];
        foreach ($stmt->fetchAll() as $r) {
            if ($skipCustomerId !== null && (int) ($r['customer_id'] ?? 0) === $skipCustomerId) {
                continue;
            }
            $eLat = $r['lat'] !== null ? (float) $r['lat'] : null;
            $eLng = $r['lng'] !== null ? (float) $r['lng'] : null;
            if ($eLat === null || $eLng === null) {
                $c = ReferenceData::cityById((int) $r['city_id']);
                if ($c === null) {
                    continue;
                }
                $eLat = (float) $c['latitude'];
                $eLng = (float) $c['longitude'];
            }
            if (ProRepository::haversineKm($lat, $lng, $eLat, $eLng) > $radiusKm) {
                continue;
            }
            $code = (string) $r['category_code'];
            $by[$code] ??= ['category_code' => $code, 'searches' => 0, 'bookings' => 0, 'unserved' => 0, 'customers' => 0, 'mine' => in_array($code, $myCodes, true)];
            if ($r['source'] === 'booking') {
                $by[$code]['bookings']++;
            } else {
                $by[$code]['searches']++;
            }
            if ((int) $r['was_available'] === 0) {
                $by[$code]['unserved']++;
            }
            // Signed out: the same ~1 km spot counts as one customer.
            $people[$code][$r['customer_id'] !== null ? 'c' . $r['customer_id'] : "s{$eLat},{$eLng}"] = true;
        }
        $mine = [];
        foreach ($people as $code => $keys) {
            $by[$code]['customers'] = count($keys);
            if ($by[$code]['mine']) {
                $mine += $keys;
            }
        }
        $myCustomers = count($mine);

        $out = array_values($by);
        usort($out, static fn (array $a, array $b): int => ($b['searches'] + $b['bookings']) <=> ($a['searches'] + $a['bookings']));

        return $out;
    }

    /**
     * Admin: demand per city and category, with how much of it found nobody,
     * and how many approved pros there are in that city with the skill.
     *
     * @return list<array<string, mixed>>
     */
    public function coverage(int $days = 30): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        $days = max(1, min(365, $days));
        $rows = $this->db->query(
            "SELECT city_id, category_code,
                    COUNT(*) AS total,
                    SUM(was_available = 0) AS unserved,
                    SUM(source = 'booking') AS bookings,
                    COUNT(DISTINCT customer_id) AS customers,
                    MAX(created_at) AS last_seen_at
             FROM customer_demand_events
             WHERE created_at >= (NOW() - INTERVAL {$days} DAY) AND city_id IS NOT NULL
             GROUP BY city_id, category_code"
        )->fetchAll();

        $proCounts = [];
        try {
            $pc = $this->db->query(
                "SELECT p.city_id, ps.category_code, COUNT(DISTINCT p.id) AS pros
                 FROM professionals p
                 INNER JOIN professional_skills ps ON ps.professional_id = p.id
                 WHERE p.kyc_status = 'verified'
                 GROUP BY p.city_id, ps.category_code"
            )->fetchAll();
            foreach ($pc as $r) {
                $proCounts[(int) $r['city_id'] . '|' . $r['category_code']] = (int) $r['pros'];
            }
        } catch (\Throwable) {
            // counts stay empty
        }

        $names = [];
        foreach (ReferenceData::categories() as $c) {
            $names[(string) $c['code']] = (string) $c['name_en'];
        }

        $out = [];
        foreach ($rows as $r) {
            $cityId = (int) $r['city_id'];
            $code = (string) $r['category_code'];
            $city = ReferenceData::cityById($cityId);
            $out[] = [
                'city_id' => $cityId,
                'city_name' => $city['name'] ?? ('City ' . $cityId),
                'category_code' => $code,
                'category_name' => $names[$code] ?? $code,
                'total' => (int) $r['total'],
                'unserved' => (int) $r['unserved'],
                'bookings' => (int) $r['bookings'],
                'customers' => (int) $r['customers'],
                'pros_in_city' => $proCounts[$cityId . '|' . $code] ?? 0,
                'last_seen_at' => (string) $r['last_seen_at'],
            ];
        }
        // Biggest gaps first.
        usort($out, static fn (array $a, array $b): int => [$b['unserved'], $b['total']] <=> [$a['unserved'], $a['total']]);

        return $out;
    }
}
