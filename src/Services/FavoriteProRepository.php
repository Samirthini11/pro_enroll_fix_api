<?php

declare(strict_types=1);

namespace ProEnroll\Api\Services;

use PDO;
use ProEnroll\Api\Database;

/** Customer favourite professionals (migration 035). */
final class FavoriteProRepository
{
    public const MAX_PER_CUSTOMER = 50;

    private static ?bool $available = null;
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::connection();
    }

    public function isAvailable(): bool
    {
        return self::$available ??= TableCheck::exists($this->db, 'customer_favorite_pros');
    }

    /** @return list<int> professional ids, newest first */
    public function idsFor(int $customerId): array
    {
        if (!$this->isAvailable()) {
            return [];
        }
        $stmt = $this->db->prepare(
            'SELECT professional_id FROM customer_favorite_pros
             WHERE customer_id = ? ORDER BY created_at DESC'
        );
        $stmt->execute([$customerId]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function isFavorite(int $customerId, int $proId): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }
        $stmt = $this->db->prepare(
            'SELECT 1 FROM customer_favorite_pros WHERE customer_id = ? AND professional_id = ? LIMIT 1'
        );
        $stmt->execute([$customerId, $proId]);

        return (bool) $stmt->fetchColumn();
    }

    public function add(int $customerId, int $proId): void
    {
        $count = $this->db->prepare('SELECT COUNT(*) FROM customer_favorite_pros WHERE customer_id = ?');
        $count->execute([$customerId]);
        if ((int) $count->fetchColumn() >= self::MAX_PER_CUSTOMER && !$this->isFavorite($customerId, $proId)) {
            throw new \InvalidArgumentException(sprintf('You can save up to %d favourites.', self::MAX_PER_CUSTOMER));
        }
        $this->db->prepare(
            'INSERT IGNORE INTO customer_favorite_pros (customer_id, professional_id) VALUES (?, ?)'
        )->execute([$customerId, $proId]);
    }

    public function remove(int $customerId, int $proId): void
    {
        $this->db->prepare('DELETE FROM customer_favorite_pros WHERE customer_id = ? AND professional_id = ?')
            ->execute([$customerId, $proId]);
    }
}
