<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Customer;

use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\Middleware\JwtTokenMiddleware;
use ProEnroll\Api\Services\AuthService;
use ProEnroll\Api\Services\CustomerAddressRepository;

/**
 * GET    /v1/customer/addresses
 * POST   /v1/customer/addresses        { label, address_text, lat, lng, city_id?, is_default? }
 * PUT    /v1/customer/addresses/{id}   (same fields, all optional)
 * DELETE /v1/customer/addresses/{id}
 *
 * Every call answers with the full list: { "items": [...], "max": 10 }.
 */
final class AddressesEndpoint
{
    public function handle(Request $request, ?int $id = null): void
    {
        if (!JwtTokenMiddleware::require($request)) {
            return;
        }
        $customerId = (new AuthService())->resolveCustomerId($request);
        if ($customerId === null) {
            Response::fail('Customer account required', 403, 'forbidden');
            return;
        }

        $repo = new CustomerAddressRepository();
        if ($request->method !== 'GET' && !$repo->isAvailable()) {
            Response::fail('Saved addresses are not available yet', 503, 'migration_required');
            return;
        }

        try {
            if ($request->method === 'POST' && $id === null) {
                $repo->create($customerId, $request->body);
            } elseif ($request->method === 'PUT' && $id !== null) {
                if ($repo->update($customerId, $id, $request->body) === null) {
                    Response::fail('Address not found', 404, 'not_found');
                    return;
                }
            } elseif ($request->method === 'DELETE' && $id !== null) {
                if (!$repo->delete($customerId, $id)) {
                    Response::fail('Address not found', 404, 'not_found');
                    return;
                }
            } elseif ($request->method !== 'GET' || $id !== null) {
                Response::fail('Method not allowed', 405);
                return;
            }
        } catch (\InvalidArgumentException $e) {
            Response::fail($e->getMessage(), 422, 'validation');
            return;
        }

        Response::ok([
            'items' => $repo->listFor($customerId),
            'max' => CustomerAddressRepository::MAX_PER_CUSTOMER,
        ]);
    }
}
