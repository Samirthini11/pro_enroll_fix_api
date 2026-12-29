<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Admin;

use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\Middleware\AdminMiddleware;
use ProEnroll\Api\Services\DemandRepository;

/**
 * Coverage gaps: where customers look for a service nobody offers.
 *
 * GET /v1/admin/coverage?days=30
 * { available, days, items: [ { city_name, category_name, total, unserved,
 *   bookings, customers, pros_in_city, last_seen_at } ] }   biggest gaps first
 */
final class AdminCoverageEndpoint
{
    public function handle(Request $request): void
    {
        if (!AdminMiddleware::require($request)) {
            return;
        }
        if ($request->method !== 'GET') {
            Response::fail('Method not allowed', 405);
            return;
        }
        $days = max(1, min(365, (int) ($request->query['days'] ?? 30)));
        $repo = new DemandRepository();
        try {
            $items = $repo->coverage($days);
        } catch (\Throwable) {
            Response::fail('Coverage request failed', 500, 'admin_coverage_failed');
            return;
        }

        Response::ok([
            'available' => $repo->isAvailable(),
            'days' => $days,
            'items' => $items,
            'total' => count($items),
        ]);
    }
}
