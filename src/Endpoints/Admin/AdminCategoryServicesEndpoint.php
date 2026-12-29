<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Admin;

use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\Middleware\AdminMiddleware;
use ProEnroll\Api\Services\ServicePriceRepository;

/**
 * Service list inside each category (what pros price and customers pick).
 *
 * GET  /v1/admin/category-services?category_code=ac
 * POST /v1/admin/category-services
 *      { category_code, name_en, name_ta?, suggested_price_paise, code?, sort_order?, is_active? }
 * PUT  /v1/admin/category-services/{id}
 *      { name_en?, name_ta?, suggested_price_paise?, sort_order?, is_active? }
 */
final class AdminCategoryServicesEndpoint
{
    public function handle(Request $request, ?int $id = null): void
    {
        if (!AdminMiddleware::require($request)) {
            return;
        }
        $repo = new ServicePriceRepository();
        if (!$repo->isAvailable()) {
            Response::fail('Service catalog needs migration 034', 503, 'migration_required');
            return;
        }

        try {
            if ($request->method === 'GET' && $id === null) {
                $code = trim((string) ($request->query['category_code'] ?? ''));
                $items = $repo->adminList($code !== '' ? $code : null);
                Response::ok(['items' => $items, 'total' => count($items)]);
                return;
            }
            if ($request->method === 'POST' && $id === null) {
                Response::ok(['item' => $repo->adminCreate($request->body), 'created' => true]);
                return;
            }
            if ($request->method === 'PUT' && $id !== null) {
                $item = $repo->adminUpdate($id, $request->body);
                if ($item === null) {
                    Response::fail('Service not found', 404, 'not_found');
                    return;
                }
                Response::ok(['item' => $item]);
                return;
            }
        } catch (\InvalidArgumentException $e) {
            Response::fail($e->getMessage(), 422, 'validation');
            return;
        } catch (\Throwable $e) {
            Response::fail('Service catalog request failed', 500, 'admin_category_services_failed');
            return;
        }

        Response::fail('Method not allowed', 405);
    }
}
