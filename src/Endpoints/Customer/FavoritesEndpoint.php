<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Customer;

use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\Middleware\JwtTokenMiddleware;
use ProEnroll\Api\Services\AuthService;
use ProEnroll\Api\Services\FavoriteProRepository;
use ProEnroll\Api\Services\ProRepository;

/**
 * GET    /v1/customer/favorites?lat=&lng=   → { items: [pro card + online_now], ids: [...] }
 * POST   /v1/customer/favorites/{proId}
 * DELETE /v1/customer/favorites/{proId}
 *
 * POST / DELETE answer { favorite: bool, ids: [...] }.
 */
final class FavoritesEndpoint
{
    public function handle(Request $request, ?int $proId = null): void
    {
        if (!JwtTokenMiddleware::require($request)) {
            return;
        }
        $customerId = (new AuthService())->resolveCustomerId($request);
        if ($customerId === null) {
            Response::fail('Customer account required', 403, 'forbidden');
            return;
        }

        $favs = new FavoriteProRepository();
        $pros = new ProRepository();

        if ($proId !== null && in_array($request->method, ['POST', 'DELETE'], true)) {
            if (!$favs->isAvailable()) {
                Response::fail('Favourites are not available yet', 503, 'migration_required');
                return;
            }
            if ($request->method === 'POST') {
                if ($pros->findById($proId) === null) {
                    Response::fail('Technician not found', 404, 'not_found');
                    return;
                }
                try {
                    $favs->add($customerId, $proId);
                } catch (\InvalidArgumentException $e) {
                    Response::fail($e->getMessage(), 422, 'validation');
                    return;
                }
            } else {
                $favs->remove($customerId, $proId);
            }
            Response::ok([
                'favorite' => $request->method === 'POST',
                'ids' => array_map('strval', $favs->idsFor($customerId)),
            ]);
            return;
        }

        if ($request->method !== 'GET' || $proId !== null) {
            Response::fail('Method not allowed', 405);
            return;
        }

        $rawLat = $request->input('lat');
        $rawLng = $request->input('lng');
        $lat = is_numeric($rawLat) && is_numeric($rawLng) ? (float) $rawLat : null;
        $lng = $lat !== null ? (float) $rawLng : null;

        $ids = $favs->idsFor($customerId);
        $items = [];
        foreach ($ids as $id) {
            $row = $pros->findById($id);
            // Hide pros that were removed or are no longer approved.
            if ($row === null || ($row['kyc_status'] ?? '') !== 'verified') {
                continue;
            }
            $card = $pros->buildCustomerProPayload($row, null, $lat, $lng);
            if ($card === null) {
                continue;
            }
            $card['online_now'] = $pros->isOnlineNow($row);
            $items[] = $card;
        }

        Response::ok([
            'items' => $items,
            'ids' => array_map('strval', $ids),
        ]);
    }
}
