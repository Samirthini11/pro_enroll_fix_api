<?php

declare(strict_types=1);

namespace ProEnroll\Api\Services;

use PDO;
use ProEnroll\Api\Database;

/**
 * Refer & Earn figures for the admin app. A "join" is a professional who signed
 * up with someone's code; plain app installs are not tracked anywhere.
 */
final class AdminReferralRepository
{
    /** A referred pro who already finished a job; `f` is pro_referrals. */
    private const JOB_DONE = "EXISTS (SELECT 1 FROM service_bookings b
        WHERE b.professional_id = f.referred_professional_id AND b.status = 'completed')";

    private PDO $db;
    private bool $ready;
    private WalletLedgerRepository $ledger;

    public function __construct()
    {
        $this->db = Database::connection();
        $this->ready = (new ReferralService())->ensureSchema();
        $this->ledger = new WalletLedgerRepository();
    }

    /**
     * Platform totals and every pro who referred someone, most joins first.
     *
     * @return array<string, mixed>
     */
    public function overview(int $page = 1, int $limit = 20): array
    {
        $summary = $this->summary(null);
        $total = 0;
        $items = [];

        if ($this->ready) {
            $total = (int) $this->db->query(
                'SELECT COUNT(DISTINCT referrer_professional_id) FROM pro_referrals'
            )->fetchColumn();
            $stmt = $this->db->prepare(
                "SELECT f.referrer_professional_id AS id, COUNT(*) AS joined_count,
                        SUM(CASE WHEN f.status = 'rewarded' THEN 1 ELSE 0 END) AS rewarded_count,
                        MAX(f.created_at) AS last_joined_at
                 FROM pro_referrals f
                 GROUP BY f.referrer_professional_id
                 ORDER BY joined_count DESC, last_joined_at DESC, id DESC
                 LIMIT ? OFFSET ?"
            );
            $stmt->bindValue(1, $limit, PDO::PARAM_INT);
            $stmt->bindValue(2, ($page - 1) * $limit, PDO::PARAM_INT);
            $stmt->execute();
            foreach ($stmt->fetchAll() as $row) {
                $id = (int) $row['id'];
                $pro = $this->professional($id);
                $items[] = [
                    'id' => $id,
                    'name' => self::name($pro),
                    'phone_e164' => (string) ($pro['phone_e164'] ?? ''),
                    'referral_code' => (string) ($pro['referral_code'] ?? ''),
                    'joined_count' => (int) $row['joined_count'],
                    'rewarded_count' => (int) $row['rewarded_count'],
                    'reward_paise' => $this->ledger->referralRewardsPaise($id),
                    'last_joined_at' => (string) $row['last_joined_at'],
                ];
            }
        }

        return ['summary' => $summary, ...self::paginated($items, $total, $page, $limit)];
    }

    /**
     * One pro: how they joined, their totals and who joined with their code.
     *
     * @return array<string, mixed>|null null when the pro does not exist
     */
    public function forProfessional(int $proId, int $page = 1, int $limit = 20): ?array
    {
        $pro = $this->professional($proId);
        if ($pro === null) {
            return null;
        }
        $summary = $this->summary($proId);
        $referrerId = (int) ($pro['referred_by_professional_id'] ?? 0);

        $items = [];
        if ($this->ready) {
            $stmt = $this->db->prepare(
                'SELECT f.referred_professional_id, f.status, f.created_at, f.rewarded_at, ' . self::JOB_DONE . ' AS job_done
                 FROM pro_referrals f
                 WHERE f.referrer_professional_id = ?
                 ORDER BY f.created_at DESC, f.id DESC
                 LIMIT ? OFFSET ?'
            );
            $stmt->bindValue(1, $proId, PDO::PARAM_INT);
            $stmt->bindValue(2, $limit, PDO::PARAM_INT);
            $stmt->bindValue(3, ($page - 1) * $limit, PDO::PARAM_INT);
            $stmt->execute();
            $bookings = new AdminRepository();
            foreach ($stmt->fetchAll() as $row) {
                $id = (int) $row['referred_professional_id'];
                $friend = $this->professional($id);
                $jobs = $bookings->bookingStatsForProfessional($id);
                $rewarded = $row['status'] === 'rewarded';
                $items[] = [
                    'id' => $id,
                    'name' => self::name($friend),
                    'phone_e164' => (string) ($friend['phone_e164'] ?? ''),
                    // no_reward: first job finished while the reward was switched off.
                    'status' => $rewarded ? 'rewarded' : ((int) $row['job_done'] === 1 ? 'no_reward' : 'waiting'),
                    'reward_paise' => $rewarded ? $this->ledger->amountForKey('REFERRAL-' . $id) : 0,
                    'work_complete_count' => $jobs['work_complete_count'],
                    'completed_amount_paise' => $jobs['completed_amount_paise'],
                    'joined_at' => (string) $row['created_at'],
                    'rewarded_at' => $row['rewarded_at'] ? (string) $row['rewarded_at'] : null,
                ];
            }
        }

        return [
            'referral_code' => (string) ($pro['referral_code'] ?? ''),
            'referred_by' => $referrerId > 0
                ? ['id' => $referrerId, 'name' => self::name($this->professional($referrerId))]
                : null,
            'summary' => $summary,
            ...self::paginated($items, $summary['joined_count'], $page, $limit),
        ];
    }

    /**
     * @param int|null $referrerId null = whole platform
     * @return array{joined_count: int, rewarded_count: int, waiting_count: int, no_reward_count: int, reward_paise: int}
     */
    private function summary(?int $referrerId): array
    {
        $row = [];
        if ($this->ready) {
            $stmt = $this->db->prepare(
                "SELECT COUNT(*) AS joined_count,
                        SUM(CASE WHEN f.status = 'rewarded' THEN 1 ELSE 0 END) AS rewarded_count,
                        SUM(CASE WHEN f.status <> 'rewarded' AND " . self::JOB_DONE . ' THEN 1 ELSE 0 END) AS no_reward_count
                 FROM pro_referrals f'
                . ($referrerId === null ? '' : ' WHERE f.referrer_professional_id = ?')
            );
            $stmt->execute($referrerId === null ? [] : [$referrerId]);
            $row = $stmt->fetch() ?: [];
        }
        $joined = (int) ($row['joined_count'] ?? 0);
        $rewarded = (int) ($row['rewarded_count'] ?? 0);
        $noReward = (int) ($row['no_reward_count'] ?? 0);

        return [
            'joined_count' => $joined,
            'rewarded_count' => $rewarded,
            'waiting_count' => $joined - $rewarded - $noReward,
            'no_reward_count' => $noReward,
            'reward_paise' => $referrerId === null
                ? $this->ledger->allReferralRewardsPaise()
                : $this->ledger->referralRewardsPaise($referrerId),
        ];
    }

    /** @return array<string, mixed>|null */
    private function professional(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM professionals WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /** @param array<string, mixed>|null $pro */
    private static function name(?array $pro): string
    {
        $display = trim((string) ($pro['display_name'] ?? ''));

        return $display !== '' ? $display : trim((string) ($pro['full_name'] ?? ''));
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private static function paginated(array $items, int $total, int $page, int $limit): array
    {
        $pages = (int) ceil($total / $limit);

        return [
            'items' => $items,
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'total_pages' => $pages,
            'has_more' => $page < $pages,
        ];
    }
}
