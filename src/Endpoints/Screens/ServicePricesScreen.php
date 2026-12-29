<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Screens;

use ProEnroll\Api\Endpoints\ScreenHandler;
use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\Services\ServicePriceRepository;

/**
 * Flutter: ServicePricesScreen
 * GET /v1/screens/service-prices
 * PUT /v1/screens/service-prices
 *   { "services": [ { "service_id": 1, "price_paise": 50000 }, ... ] }
 *
 * PUT replaces the list: a service that is left out is no longer offered.
 */
final class ServicePricesScreen extends ScreenHandler
{
    public function handle(Request $request): void
    {
        if (!$this->requireAuth($request)) {
            return;
        }
        if (!in_array($request->method, ['GET', 'PUT'], true)) {
            Response::fail('Method not allowed', 405);
            return;
        }

        $this->ensurePro($request);
        $pro = $this->proRow($request);
        if ($pro === null) {
            Response::fail('Professional profile not found', 404, 'not_found');
            return;
        }
        $proId = (int) $pro['id'];
        $repo = new ServicePriceRepository();

        if ($request->method === 'PUT') {
            if (!$repo->isAvailable()) {
                Response::fail('Service prices are not available yet', 503, 'migration_required');
                return;
            }
            $raw = $request->input('services');
            if (!is_array($raw)) {
                Response::fail('services must be a list', 422, 'validation');
                return;
            }
            $prices = [];
            foreach ($raw as $row) {
                $id = is_array($row) ? (int) ($row['service_id'] ?? 0) : 0;
                if ($id < 1) {
                    Response::fail('Each service needs service_id and price_paise', 422, 'validation');
                    return;
                }
                $prices[$id] = (int) ($row['price_paise'] ?? 0);
            }
            try {
                $repo->savePrices($proId, $prices);
            } catch (\InvalidArgumentException $e) {
                Response::fail($e->getMessage(), 422, 'validation');
                return;
            }
        }

        Response::ok([
            'screen' => 'service_prices',
            'min_price_paise' => ServicePriceRepository::MIN_PRICE_PAISE,
            'max_price_paise' => ServicePriceRepository::MAX_PRICE_PAISE,
            'services' => $repo->catalogForProfessional($proId),
        ]);
    }
}
