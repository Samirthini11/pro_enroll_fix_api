<?php

declare(strict_types=1);

namespace ProEnroll\Api\Services;

use PDO;
use ProEnroll\Api\Database;
use ProEnroll\Api\IstTime;

/**
 * Refer & Earn: pro shares a code; when the referred pro completes one customer
 * job, the referrer receives a wallet reward (amount set in the admin app).
 * Bonus free bookings earned under the old reward can still be used.
 */
final class ReferralService
{
    private PDO $db;

    private static ?bool $schemaReady = null;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::connection();
    }

    public function ensureSchema(): bool
    {
        if (self::$schemaReady === true) {
            return true;
        }
        if (self::$schemaReady === false) {
            return false;
        }

        try {
            $this->addColumnIfMissing(
                'professionals',
                'referral_code',
                'VARCHAR(16) NULL'
            );
            $this->addColumnIfMissing(
                'professionals',
                'referred_by_professional_id',
                'INT UNSIGNED NULL'
            );
            $this->addColumnIfMissing(
                'professionals',
                'bonus_free_bookings',
                'INT UNSIGNED NOT NULL DEFAULT 0'
            );

            $this->db->exec(
                "CREATE TABLE IF NOT EXISTS pro_referrals (
                  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                  referrer_professional_id INT UNSIGNED NOT NULL,
                  referred_professional_id INT UNSIGNED NOT NULL,
                  referral_code VARCHAR(16) NOT NULL,
                  status ENUM('pending', 'rewarded') NOT NULL DEFAULT 'pending',
                  rewarded_at DATETIME NULL,
                  created_at DATETIME NOT NULL,
                  updated_at DATETIME NOT NULL,
                  PRIMARY KEY (id),
                  UNIQUE KEY uq_pro_referrals_referred (referred_professional_id),
                  KEY idx_pro_referrals_referrer (referrer_professional_id),
                  KEY idx_pro_referrals_status (status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            try {
                $this->db->exec(
                    'CREATE UNIQUE INDEX uq_professionals_referral_code
                     ON professionals (referral_code)'
                );
            } catch (\Throwable) {
                // Index may already exist.
            }

            self::$schemaReady = true;
            return true;
        } catch (\Throwable) {
            self::$schemaReady = false;
            return false;
        }
    }

    private function addColumnIfMissing(string $table, string $column, string $definition): void
    {
        $col = $this->db->query("SHOW COLUMNS FROM {$table} LIKE " . $this->db->quote($column));
        if ($col && $col->fetch()) {
            return;
        }
        $this->db->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }

    public function ensureReferralCode(int $professionalId): string
    {
        if (!$this->ensureSchema()) {
            return '';
        }

        $stmt = $this->db->prepare(
            'SELECT referral_code FROM professionals WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$professionalId]);
        $existing = $stmt->fetchColumn();
        if (is_string($existing) && $existing !== '') {
            return strtoupper($existing);
        }

        for ($i = 0; $i < 8; $i++) {
            $code = 'PE' . strtoupper(bin2hex(random_bytes(3)));
            try {
                $upd = $this->db->prepare(
                    'UPDATE professionals
                     SET referral_code = ?, updated_at = NOW()
                     WHERE id = ? AND (referral_code IS NULL OR referral_code = \'\')'
                );
                $upd->execute([$code, $professionalId]);
                if ($upd->rowCount() > 0) {
                    return $code;
                }
                $stmt->execute([$professionalId]);
                $again = $stmt->fetchColumn();
                if (is_string($again) && $again !== '') {
                    return strtoupper($again);
                }
            } catch (\Throwable) {
                // Collision — retry.
            }
        }

        return '';
    }

    public function bonusFreeBookings(int $professionalId): int
    {
        if (!$this->ensureSchema()) {
            return 0;
        }
        $stmt = $this->db->prepare(
            'SELECT COALESCE(bonus_free_bookings, 0) FROM professionals WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$professionalId]);

        return (int) $stmt->fetchColumn();
    }

    public function consumeBonusFreeBooking(int $professionalId): bool
    {
        if (!$this->ensureSchema()) {
            return false;
        }
        $stmt = $this->db->prepare(
            'UPDATE professionals
             SET bonus_free_bookings = bonus_free_bookings - 1, updated_at = NOW()
             WHERE id = ? AND bonus_free_bookings > 0'
        );
        $stmt->execute([$professionalId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Link a new (or not-yet-referred) pro to a referrer via share code.
     *
     * @return array{ok: bool, message: string, credited_paise?: int}
     */
    public function applyReferralCode(int $referredProfessionalId, string $rawCode): array
    {
        if (!$this->ensureSchema()) {
            return ['ok' => false, 'message' => 'Referral is temporarily unavailable'];
        }

        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $rawCode) ?? '');
        if (strlen($code) < 4) {
            return ['ok' => false, 'message' => 'Enter a valid referral code'];
        }

        $me = $this->db->prepare(
            'SELECT id, referral_code, referred_by_professional_id, jobs_completed
             FROM professionals WHERE id = ? LIMIT 1'
        );
        $me->execute([$referredProfessionalId]);
        $row = $me->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return ['ok' => false, 'message' => 'Professional not found'];
        }

        if (!empty($row['referred_by_professional_id'])) {
            return ['ok' => false, 'message' => 'You already used a referral code'];
        }

        if ((int) ($row['jobs_completed'] ?? 0) > 0) {
            return ['ok' => false, 'message' => 'Referral codes can only be applied before your first completed job'];
        }

        $own = strtoupper((string) ($row['referral_code'] ?? ''));
        if ($own !== '' && $own === $code) {
            return ['ok' => false, 'message' => 'You cannot use your own referral code'];
        }

        $ref = $this->db->prepare(
            'SELECT id, referral_code FROM professionals
             WHERE UPPER(referral_code) = ? LIMIT 1'
        );
        $ref->execute([$code]);
        $referrer = $ref->fetch(PDO::FETCH_ASSOC);
        if ($referrer === false) {
            return ['ok' => false, 'message' => 'Referral code not found'];
        }

        $referrerId = (int) $referrer['id'];
        if ($referrerId === $referredProfessionalId) {
            return ['ok' => false, 'message' => 'You cannot use your own referral code'];
        }

        try {
            $this->db->beginTransaction();
            $upd = $this->db->prepare(
                'UPDATE professionals
                 SET referred_by_professional_id = ?, updated_at = NOW()
                 WHERE id = ? AND referred_by_professional_id IS NULL'
            );
            $upd->execute([$referrerId, $referredProfessionalId]);
            if ($upd->rowCount() === 0) {
                $this->db->rollBack();
                return ['ok' => false, 'message' => 'You already used a referral code'];
            }

            $ins = $this->db->prepare(
                'INSERT INTO pro_referrals
                   (referrer_professional_id, referred_professional_id, referral_code, status, created_at, updated_at)
                 VALUES (?, ?, ?, \'pending\', NOW(), NOW())'
            );
            $ins->execute([
                $referrerId,
                $referredProfessionalId,
                strtoupper((string) $referrer['referral_code']),
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            return ['ok' => false, 'message' => 'Could not apply referral code'];
        }

        $credited = 0;
        try {
            $credited = (new WalletRewardService())->creditReferralJoin($referredProfessionalId);
        } catch (\Throwable $e) {
            error_log('Referral joining credit failed for pro ' . $referredProfessionalId . ': ' . $e->getMessage());
        }

        return [
            'ok' => true,
            'message' => $credited > 0
                ? sprintf('Referral applied. %s added to your wallet.', self::rupees($credited))
                : 'Referral applied.',
            'credited_paise' => $credited,
        ];
    }

    /**
     * After a referred pro's first completed job settles, credit the referrer's
     * wallet. While the reward is switched off nothing is paid or marked paid.
     */
    public function onReferredProJobSettled(int $referredProfessionalId): void
    {
        if (!$this->ensureSchema()) {
            return;
        }
        $rewards = new WalletRewardService();

        $stmt = $this->db->prepare(
            'SELECT id, referrer_professional_id, status
             FROM pro_referrals
             WHERE referred_professional_id = ? AND status = \'pending\'
             LIMIT 1'
        );
        $stmt->execute([$referredProfessionalId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            // Fallback: link from professionals.referred_by if referral row missing.
            $pro = $this->db->prepare(
                'SELECT referred_by_professional_id, jobs_completed
                 FROM professionals WHERE id = ? LIMIT 1'
            );
            $pro->execute([$referredProfessionalId]);
            $p = $pro->fetch(PDO::FETCH_ASSOC);
            if ($p === false || empty($p['referred_by_professional_id'])) {
                return;
            }
            if ((int) ($p['jobs_completed'] ?? 0) !== 1) {
                return;
            }
            $referrerId = (int) $p['referred_by_professional_id'];
            $code = $this->ensureReferralCode($referrerId);
            if (!$rewards->creditReferrer($referrerId, $referredProfessionalId)) {
                return;
            }
            try {
                $this->db->prepare(
                    'INSERT INTO pro_referrals
                       (referrer_professional_id, referred_professional_id, referral_code, status, rewarded_at, created_at, updated_at)
                     VALUES (?, ?, ?, \'rewarded\', NOW(), NOW(), NOW())'
                )->execute([$referrerId, $referredProfessionalId, $code !== '' ? $code : 'LEGACY']);
            } catch (\Throwable) {
                // Already rewarded or race.
            }
            return;
        }

        $completed = (new BookingRepository())->completedJobsCount($referredProfessionalId);
        // Reward only on the referred pro's first completed customer job.
        if ($completed !== 1) {
            return;
        }

        // Pay first: the ledger key stops a second payment if this runs again.
        if (!$rewards->creditReferrer((int) $row['referrer_professional_id'], $referredProfessionalId)) {
            return;
        }
        $this->db->prepare(
            'UPDATE pro_referrals
             SET status = \'rewarded\', rewarded_at = NOW(), updated_at = NOW()
             WHERE id = ? AND status = \'pending\''
        )->execute([(int) $row['id']]);
    }

    private static function rupees(int $paise): string
    {
        return '₹' . ($paise % 100 === 0 ? (string) intdiv($paise, 100) : number_format($paise / 100, 2));
    }

    /**
     * How this pro joined, who invited them and the credit they got.
     *
     * @return array{type: string, referrer_name: ?string, credit_paise: int, joined_at: ?string}|null
     */
    private function joiningDetails(int $professionalId): ?array
    {
        try {
            $stmt = $this->db->prepare(
                'SELECT p.created_at, p.referred_by_professional_id, r.full_name AS referrer_name
                 FROM professionals p
                 LEFT JOIN professionals r ON r.id = p.referred_by_professional_id
                 WHERE p.id = ? LIMIT 1'
            );
            $stmt->execute([$professionalId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return null;
        }
        if ($row === false) {
            return null;
        }
        $referred = !empty($row['referred_by_professional_id']);

        return [
            'type' => $referred ? 'referral' : 'direct',
            'referrer_name' => $referred ? self::shortName($row['referrer_name'] ?? null) : null,
            'credit_paise' => (new WalletLedgerRepository())->joiningCreditPaise($professionalId),
            'joined_at' => !empty($row['created_at']) ? IstTime::format((string) $row['created_at']) : null,
        ];
    }

    /**
     * Pros who joined with this pro's code, newest first.
     * status: waiting (first job not done) | rewarded | no_reward (job done while the reward was off)
     *
     * @return list<array{name: ?string, status: string, reward_paise: int, joined_at: ?string, rewarded_at: ?string}>
     */
    private function friends(int $professionalId): array
    {
        if (!$this->ensureSchema()) {
            return [];
        }
        try {
            $stmt = $this->db->prepare(
                "SELECT f.referred_professional_id, f.status, f.created_at, f.rewarded_at, p.full_name,
                        EXISTS (SELECT 1 FROM service_bookings b
                                WHERE b.professional_id = f.referred_professional_id
                                  AND b.status = 'completed') AS job_done
                 FROM pro_referrals f
                 LEFT JOIN professionals p ON p.id = f.referred_professional_id
                 WHERE f.referrer_professional_id = ?
                 ORDER BY f.created_at DESC, f.id DESC
                 LIMIT 50"
            );
            $stmt->execute([$professionalId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable) {
            return [];
        }
        $ledger = new WalletLedgerRepository();

        return array_map(static function (array $row) use ($ledger): array {
            $rewarded = $row['status'] === 'rewarded';

            return [
                'name' => self::shortName($row['full_name'] ?? null),
                'status' => $rewarded ? 'rewarded' : ((int) $row['job_done'] === 1 ? 'no_reward' : 'waiting'),
                'reward_paise' => $rewarded
                    ? $ledger->amountForKey('REFERRAL-' . $row['referred_professional_id'])
                    : 0,
                'joined_at' => IstTime::format((string) $row['created_at']),
                'rewarded_at' => !empty($row['rewarded_at']) ? IstTime::format((string) $row['rewarded_at']) : null,
            ];
        }, $rows);
    }

    /** "Ravi Kumar" → "Ravi K."; null when the pro has not entered a name yet. */
    private static function shortName(?string $name): ?string
    {
        $parts = preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($parts === []) {
            return null;
        }

        return count($parts) === 1
            ? $parts[0]
            : $parts[0] . ' ' . mb_substr($parts[count($parts) - 1], 0, 1) . '.';
    }

    /** @return array<string, mixed> */
    public function payloadForProfessional(int $professionalId): array
    {
        $code = $this->ensureReferralCode($professionalId);
        $bonus = $this->bonusFreeBookings($professionalId);

        $invited = 0;
        $rewarded = 0;
        $pending = 0;
        if ($this->ensureSchema()) {
            $c = $this->db->prepare(
                'SELECT
                   COUNT(*) AS invited,
                   SUM(CASE WHEN status = \'rewarded\' THEN 1 ELSE 0 END) AS rewarded,
                   SUM(CASE WHEN status = \'pending\' THEN 1 ELSE 0 END) AS pending
                 FROM pro_referrals
                 WHERE referrer_professional_id = ?'
            );
            $c->execute([$professionalId]);
            $stats = $c->fetch(PDO::FETCH_ASSOC) ?: [];
            $invited = (int) ($stats['invited'] ?? 0);
            $rewarded = (int) ($stats['rewarded'] ?? 0);
            $pending = (int) ($stats['pending'] ?? 0);
        }

        $referredBy = null;
        try {
            $me = $this->db->prepare(
                'SELECT referred_by_professional_id FROM professionals WHERE id = ? LIMIT 1'
            );
            $me->execute([$professionalId]);
            $referredBy = $me->fetchColumn();
        } catch (\Throwable) {
            $referredBy = null;
        }

        $settings = new PlatformSettingsRepository();
        $joinCredit = $settings->referralJoiningCreditPaise();
        $reward = $settings->referrerRewardPaise();

        $shareText = $code === ''
            ? 'Join BookMyPro — get verified, get local jobs, get paid daily.'
            : "Join BookMyPro as a professional with my code {$code}"
                . ($joinCredit > 0 ? ' and get ' . self::rupees($joinCredit) . ' in your wallet' : '')
                . '. Get verified and start earning nearby!';

        $howItWorks = [
            'Share your referral code with another professional.',
            $joinCredit > 0
                ? sprintf('They join with your code and get %s in their wallet.', self::rupees($joinCredit))
                : 'They join with your code.',
        ];
        if ($reward > 0) {
            $howItWorks[] = sprintf(
                'When they complete their first customer job, you get %s in your wallet.',
                self::rupees($reward),
            );
        }
        $howItWorks[] = 'Wallet credit pays your platform fees. It cannot be withdrawn as cash.';

        return [
            'referral_code' => $code,
            'share_text' => $shareText,
            'invited_count' => $invited,
            'rewarded_count' => $rewarded,
            'pending_count' => $pending,
            'bonus_free_bookings' => $bonus,
            'has_referrer' => $referredBy !== false && $referredBy !== null && (string) $referredBy !== '',
            'referrer_reward_paise' => $reward,
            'referral_joining_credit_paise' => $joinCredit,
            'reward_earned_paise' => (new WalletLedgerRepository())->referralRewardsPaise($professionalId),
            'how_it_works' => $howItWorks,
            'joining' => $this->joiningDetails($professionalId),
            'friends' => $this->friends($professionalId),
        ];
    }
}
