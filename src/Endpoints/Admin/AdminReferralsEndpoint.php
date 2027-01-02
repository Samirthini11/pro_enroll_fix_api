<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Admin;

use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\Middleware\AdminMiddleware;
use ProEnroll\Api\Services\AdminReferralRepository;

/**
 * GET /v1/admin/referrals?page=1&limit=20
 * GET /v1/admin/professionals/{id}/referrals?page=1&limit=20
 */
final class AdminReferralsEndpoint
{
    public function handle(Request $request, ?int $proId = null): void
    {
        if (!AdminMiddleware::require($request)) {
            return;
        }

        $page = max(1, (int) ($request->query['page'] ?? 1));
        $limit = max(1, min(50, (int) ($request->query['limit'] ?? 20)));

        try {
            $repo = new AdminReferralRepository();
            $data = $proId === null
                ? $repo->overview($page, $limit)
                : $repo->forProfessional($proId, $page, $limit);
        } catch (\Throwable $e) {
            error_log('Admin referrals failed: ' . $e->getMessage());
            Response::fail('Could not load referrals', 500, 'admin_referrals_failed');
            return;
        }

        if ($data === null) {
            Response::fail('Professional not found', 404, 'not_found');
            return;
        }
        Response::ok($data);
    }
}
