<?php

declare(strict_types=1);

namespace ProEnroll\Api\Services;

use PDO;

/** Lets features degrade gracefully until their migration has run. */
final class TableCheck
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function exists(PDO $db, string $table): bool
    {
        if (isset(self::$cache[$table])) {
            return self::$cache[$table];
        }
        try {
            $stmt = $db->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            );
            $stmt->execute([$table]);
            $ok = (int) $stmt->fetchColumn() > 0;
        } catch (\Throwable) {
            $ok = false;
        }

        return self::$cache[$table] = $ok;
    }
}
