<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Admin;

use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\Middleware\AdminMiddleware;
use ProEnroll\Api\Services\PlatformSettingsRepository;

/**
 * Joining credit and referral reward switches.
 *
 * GET /v1/admin/wallet-rewards
 * PUT /v1/admin/wallet-rewards
 *   { "joining": {"enabled": true, "amount_paise": 10000},
 *     "referral_joining": {...}, "referrer": {...} }   (any subset)
 */
final class AdminWalletRewardsEndpoint
{
    public function handle(Request $request): void
    {
        if (!AdminMiddleware::require($request)) {
            return;
        }

        try {
            $settings = new PlatformSettingsRepository();
            if ($request->method === 'GET') {
                Response::ok(['rewards' => $settings->walletRewards()]);
                return;
            }
            if ($request->method === 'PUT') {
                Response::ok(['rewards' => $settings->updateWalletRewards($request->body)]);
                return;
            }
        } catch (\InvalidArgumentException $e) {
            Response::fail($e->getMessage(), 422, 'validation');
            return;
        } catch (\Throwable $e) {
            Response::fail('Could not save wallet rewards', 500, 'admin_wallet_rewards_failed');
            return;
        }

        Response::fail('Method not allowed', 405);
    }
}
