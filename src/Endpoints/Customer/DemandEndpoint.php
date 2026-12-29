<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Customer;

use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\Middleware\JwtTokenMiddleware;
use ProEnroll\Api\Services\AuthService;
use ProEnroll\Api\Services\CategoryRepository;
use ProEnroll\Api\Services\DemandRepository;

/**
 * POST /v1/customer/demand
 *   { category_code, city_id, lat?, lng?, source?: tap|search, available?: bool }
 *
 * Fire-and-forget from the app when a customer taps a category (also a
 * greyed-out one). Login optional. Always answers 200 so the app never
 * shows an error for it.
 */
final class DemandEndpoint
{
    public function handle(Request $request): void
    {
        if ($request->method !== 'POST') {
            Response::fail('Method not allowed', 405);
            return;
        }

        $code = trim((string) $request->input('category_code', ''));
        if (!(new CategoryRepository())->isValidCode($code)) {
            Response::fail('Invalid category_code', 422, 'validation');
            return;
        }

        $customerId = null;
        if (JwtTokenMiddleware::optional($request) && !empty($request->authUser['sub'])) {
            try {
                $customerId = (new AuthService())->resolveCustomerId($request);
            } catch (\Throwable) {
                $customerId = null;
            }
        }

        $cityRaw = $request->input('city_id');
        $latRaw = $request->input('lat');
        $lngRaw = $request->input('lng');
        $source = (string) $request->input('source', 'tap');
        if ($source === 'booking') {
            $source = 'tap'; // bookings are logged by the server itself
        }

        $logged = (new DemandRepository())->log(
            $code,
            is_numeric($cityRaw) ? (int) $cityRaw : null,
            is_numeric($latRaw) ? (float) $latRaw : null,
            is_numeric($lngRaw) ? (float) $lngRaw : null,
            $customerId,
            $source,
            filter_var($request->input('available', true), FILTER_VALIDATE_BOOLEAN),
        );

        Response::ok(['logged' => $logged]);
    }
}
