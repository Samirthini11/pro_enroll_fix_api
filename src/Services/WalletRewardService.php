<?php

declare(strict_types=1);

namespace ProEnroll\Api\Services;

use PDO;
use ProEnroll\Api\Database;

/**
 * Promotional wallet credits for professionals. All three are switched on/off
 * and priced from the admin app (platform_settings):
 *
 *  - joining credit, joined directly (no referral code)
 *  - joining credit, joined with a referral code
 *  - reward for the referrer, once the new pro completes their first job
 *
 * Credits go to the prepaid wallet: they pay platform fees and cannot be
 * withdrawn. Each one has a fixed key in the ledger's unique `utr` column, so
 * it can never be paid twice. Recharge UTRs are letters and digits only, so
 * they cannot clash with these keys.
 */
final class WalletRewardService
{
    /** A code entered after sign-up still earns joining credit for this long. */
    private const LATE_CODE_DAYS = 7;

    private PDO $db;
    private WalletLedgerRepository $ledger;
    private PlatformSettingsRepository $settings;

    public function __construct()
    {
        $this->db = Database::connection();
        $this->ledger = new WalletLedgerRepository();
        $this->settings = new PlatformSettingsRepository();
    }

    /** New pro without a referral code. Returns the paise credited now. */
    public function creditDirectJoin(int $professionalId): int
    {
        $amount = $this->settings->joiningCreditPaise();
        if ($amount <= 0) {
            return 0;
        }

        return $this->ledger->creditReward(
            $professionalId,
            WalletLedgerRepository::JOINING_CREDIT,
            $amount,
            'WELCOME-' . $professionalId,
            'Joining credit',
        ) ? $amount : 0;
    }

    /**
     * New pro who used a referral code. Someone who joined first and entered
     * the code later only gets the difference, never both credits.
     */
    public function creditReferralJoin(int $professionalId): int
    {
        $amount = $this->settings->referralJoiningCreditPaise()
            - $this->ledger->joiningCreditPaise($professionalId);
        if ($amount <= 0 || !$this->joinedRecently($professionalId)) {
            return 0;
        }

        return $this->ledger->creditReward(
            $professionalId,
            WalletLedgerRepository::JOINING_CREDIT,
            $amount,
            'WELCOMEREF-' . $professionalId,
            'Joining credit with referral code',
        ) ? $amount : 0;
    }

    /** Referrer's reward for one referred pro. True when paid (now or before). */
    public function creditReferrer(int $referrerId, int $referredProfessionalId): bool
    {
        $amount = $this->settings->referrerRewardPaise();
        if ($amount <= 0) {
            return false;
        }
        $key = 'REFERRAL-' . $referredProfessionalId;
        $paid = $this->ledger->creditReward(
            $referrerId,
            WalletLedgerRepository::REFERRAL_REWARD,
            $amount,
            $key,
            'Referral reward: your friend completed their first job',
        );
        if ($paid) {
            // The credit may lift the balance back over the minimum.
            (new BookingRepository())->syncListingHoldForWallet($referrerId);
        }

        return $paid || $this->ledger->hasKey($key);
    }

    private function joinedRecently(int $professionalId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM professionals
             WHERE id = ? AND created_at >= (NOW() - INTERVAL ' . self::LATE_CODE_DAYS . ' DAY)'
        );
        $stmt->execute([$professionalId]);

        return (bool) $stmt->fetchColumn();
    }
}
