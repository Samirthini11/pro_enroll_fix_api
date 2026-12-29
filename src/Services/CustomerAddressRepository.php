<?php

declare(strict_types=1);

namespace ProEnroll\Api\Services;

use PDO;
use ProEnroll\Api\Database;

/** Customer saved addresses (migration 035). */
final class CustomerAddressRepository
{
    public const MAX_PER_CUSTOMER = 10;

    private static ?bool $available = null;
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::connection();
    }

    public function isAvailable(): bool
    {
        return self::$available ??= TableCheck::exists($this->db, 'customer_addresses');
    }

    /** @return list<array<string, mixed>> */
    public function listFor(int $customerId): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        $stmt = $this->db->prepare(
            'SELECT * FROM customer_addresses WHERE customer_id = ?
             ORDER BY is_default DESC, updated_at DESC, id DESC'
        );
        $stmt->execute([$customerId]);

        return array_map([self::class, 'payload'], $stmt->fetchAll());
    }

    /**
     * @param array<string, mixed> $data label, address_text, lat, lng, city_id?, is_default?
     * @return array<string, mixed>
     */
    public function create(int $customerId, array $data): array
    {
        $clean = self::validate($data);
        $existing = $this->countFor($customerId);
        if ($existing >= self::MAX_PER_CUSTOMER) {
            throw new \InvalidArgumentException(sprintf('You can save up to %d addresses.', self::MAX_PER_CUSTOMER));
        }

        $this->db->beginTransaction();
        try {
            // The first address becomes the default automatically.
            $makeDefault = $clean['is_default'] || $existing === 0;
            if ($makeDefault) {
                $this->clearDefault($customerId);
            }
            $this->db->prepare(
                'INSERT INTO customer_addresses (customer_id, label, address_text, lat, lng, city_id, is_default)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $customerId, $clean['label'], $clean['address_text'], $clean['lat'], $clean['lng'],
                $clean['city_id'], $makeDefault ? 1 : 0,
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $this->find($customerId, $id) ?? [];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function update(int $customerId, int $id, array $data): ?array
    {
        $existing = $this->find($customerId, $id);
        if ($existing === null) {
            return null;
        }
        $clean = self::validate($data + [
            'label' => $existing['label'],
            'address_text' => $existing['address_text'],
            'lat' => $existing['lat'],
            'lng' => $existing['lng'],
            'city_id' => $existing['city_id'],
        ]);

        $this->db->beginTransaction();
        try {
            if ($clean['is_default']) {
                $this->clearDefault($customerId);
            }
            $this->db->prepare(
                'UPDATE customer_addresses
                 SET label = ?, address_text = ?, lat = ?, lng = ?, city_id = ?,
                     is_default = IF(?, 1, is_default)
                 WHERE id = ? AND customer_id = ?'
            )->execute([
                $clean['label'], $clean['address_text'], $clean['lat'], $clean['lng'], $clean['city_id'],
                $clean['is_default'] ? 1 : 0, $id, $customerId,
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $this->find($customerId, $id);
    }

    public function delete(int $customerId, int $id): bool
    {
        $existing = $this->find($customerId, $id);
        if ($existing === null) {
            return false;
        }
        $this->db->prepare('DELETE FROM customer_addresses WHERE id = ? AND customer_id = ?')
            ->execute([$id, $customerId]);
        // Keep one default if any address is left.
        if ($existing['is_default']) {
            $this->db->prepare(
                'UPDATE customer_addresses SET is_default = 1
                 WHERE customer_id = ? ORDER BY updated_at DESC, id DESC LIMIT 1'
            )->execute([$customerId]);
        }

        return true;
    }

    /** @return array<string, mixed>|null */
    private function find(int $customerId, int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM customer_addresses WHERE id = ? AND customer_id = ? LIMIT 1');
        $stmt->execute([$id, $customerId]);
        $row = $stmt->fetch();

        return $row ? self::payload($row) : null;
    }

    private function countFor(int $customerId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = ?');
        $stmt->execute([$customerId]);

        return (int) $stmt->fetchColumn();
    }

    private function clearDefault(int $customerId): void
    {
        $this->db->prepare('UPDATE customer_addresses SET is_default = 0 WHERE customer_id = ?')
            ->execute([$customerId]);
    }

    /**
     * @param array<string, mixed> $d
     * @return array{label: string, address_text: string, lat: float, lng: float, city_id: ?int, is_default: bool}
     */
    private static function validate(array $d): array
    {
        $label = trim((string) ($d['label'] ?? ''));
        $text = trim((string) ($d['address_text'] ?? ''));
        $lat = $d['lat'] ?? null;
        $lng = $d['lng'] ?? null;
        if ($label === '' || mb_strlen($label) > 40) {
            throw new \InvalidArgumentException('Give the address a short name (e.g. Home), up to 40 letters.');
        }
        if ($text === '' || mb_strlen($text) > 500) {
            throw new \InvalidArgumentException('Address is required (up to 500 characters).');
        }
        if (!is_numeric($lat) || !is_numeric($lng)
            || (float) $lat < -90 || (float) $lat > 90 || (float) $lng < -180 || (float) $lng > 180
        ) {
            throw new \InvalidArgumentException('Pin the address on the map (lat / lng required).');
        }
        $cityId = isset($d['city_id']) && is_numeric($d['city_id']) && (int) $d['city_id'] > 0
            ? (int) $d['city_id'] : null;

        return [
            'label' => $label,
            'address_text' => $text,
            'lat' => (float) $lat,
            'lng' => (float) $lng,
            'city_id' => $cityId,
            'is_default' => filter_var($d['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function payload(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'label' => (string) $r['label'],
            'address_text' => (string) $r['address_text'],
            'lat' => (float) $r['lat'],
            'lng' => (float) $r['lng'],
            'city_id' => $r['city_id'] !== null ? (int) $r['city_id'] : null,
            'is_default' => (bool) $r['is_default'],
        ];
    }
}
