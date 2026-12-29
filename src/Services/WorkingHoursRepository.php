<?php

declare(strict_types=1);

namespace ProEnroll\Api\Services;

use PDO;
use ProEnroll\Api\Database;

/**
 * Pro working hours, India time (migration 035).
 *
 * One row per working day. A pro with no rows works any time (the old
 * behaviour). Outside their hours a pro is hidden from customer search
 * even while their online switch is on.
 */
final class WorkingHoursRepository
{
    private const DAY_NAMES = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    private static ?bool $available = null;
    private PDO $db;

    public function __construct()
    {
        $this->db = Database::connection();
    }

    public function isAvailable(): bool
    {
        return self::$available ??= TableCheck::exists($this->db, 'professional_working_hours');
    }

    /**
     * All seven days, Monday first.
     *
     * @return array{set: bool, days: list<array{day: int, name: string, enabled: bool, start: string, end: string}>}
     */
    public function get(int $proId): array
    {
        $rows = [];
        if ($this->isAvailable()) {
            $stmt = $this->db->prepare(
                'SELECT day_of_week, start_time, end_time FROM professional_working_hours WHERE professional_id = ?'
            );
            $stmt->execute([$proId]);
            foreach ($stmt->fetchAll() as $r) {
                $rows[(int) $r['day_of_week']] = $r;
            }
        }
        $days = [];
        foreach (self::DAY_NAMES as $day => $name) {
            $r = $rows[$day] ?? null;
            $days[] = [
                'day' => $day,
                'name' => $name,
                'enabled' => $r !== null,
                'start' => $r !== null ? substr((string) $r['start_time'], 0, 5) : '09:00',
                'end' => $r !== null ? substr((string) $r['end_time'], 0, 5) : '18:00',
            ];
        }

        return ['set' => $rows !== [], 'days' => $days];
    }

    /**
     * Replace the pro's hours. Each entry: day (1-7), enabled, start "HH:MM", end "HH:MM".
     * Disabling every day clears the schedule (= any time).
     *
     * @param list<array<string, mixed>> $days
     */
    public function save(int $proId, array $days): void
    {
        $clean = [];
        foreach ($days as $d) {
            if (!is_array($d)) {
                throw new \InvalidArgumentException('Each day needs day, enabled, start and end.');
            }
            $day = (int) ($d['day'] ?? 0);
            if (!isset(self::DAY_NAMES[$day])) {
                throw new \InvalidArgumentException('day must be 1 (Mon) to 7 (Sun).');
            }
            if (!filter_var($d['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }
            $start = self::time((string) ($d['start'] ?? ''));
            $end = self::time((string) ($d['end'] ?? ''));
            if ($start === null || $end === null) {
                throw new \InvalidArgumentException('Times must look like 09:00.');
            }
            if ($end <= $start) {
                throw new \InvalidArgumentException(self::DAY_NAMES[$day] . ': end time must be after start time.');
            }
            $clean[$day] = [$start, $end];
        }

        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM professional_working_hours WHERE professional_id = ?')->execute([$proId]);
            $ins = $this->db->prepare(
                'INSERT INTO professional_working_hours (professional_id, day_of_week, start_time, end_time)
                 VALUES (?, ?, ?, ?)'
            );
            foreach ($clean as $day => [$start, $end]) {
                $ins->execute([$proId, $day, $start . ':00', $end . ':00']);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** True when the pro has no schedule or "now" (IST) is inside today's hours. */
    public function isWorkingNow(int $proId, ?\DateTimeImmutable $now = null): bool
    {
        if (!$this->isAvailable()) {
            return true;
        }
        $hours = $this->get($proId);
        if (!$hours['set']) {
            return true;
        }
        $now ??= self::now();
        $day = (int) $now->format('N');
        $time = $now->format('H:i');
        foreach ($hours['days'] as $d) {
            if ($d['day'] === $day && $d['enabled']) {
                return $time >= $d['start'] && $time < $d['end'];
            }
        }

        return false;
    }

    /**
     * SQL condition (for alias p = professionals) that keeps pros who are
     * within their working hours right now, or have none set. Empty string
     * before migration 035.
     */
    public function sqlNowFilter(string $alias = 'p'): string
    {
        if (!$this->isAvailable()) {
            return '';
        }
        $now = self::now();
        $day = (int) $now->format('N');
        $time = $now->format('H:i:s'); // generated here, safe to inline

        return " AND (
            NOT EXISTS (SELECT 1 FROM professional_working_hours wh0 WHERE wh0.professional_id = {$alias}.id)
            OR EXISTS (
                SELECT 1 FROM professional_working_hours wh1
                WHERE wh1.professional_id = {$alias}.id AND wh1.day_of_week = {$day}
                  AND wh1.start_time <= '{$time}' AND wh1.end_time > '{$time}'
            )
        )";
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kolkata'));
    }

    private static function time(string $raw): ?string
    {
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', trim($raw), $m)) {
            return null;
        }

        return $m[1] . ':' . $m[2];
    }
}
