<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Customer;

use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\ReferenceData;
use ProEnroll\Api\Services\ProRepository;

/**
 * GET /v1/customer/categories/availability?city_id=2&lat=10.92&lng=79.83
 *
 * Which service categories a customer here can book: a category is listed
 * when at least one approved professional with that skill covers this
 * location within their own work radius. Public (no auth), like pros/search.
 *
 * Response:
 * {
 *   "city_id": 2,
 *   "available": ["car"],            // catalog order
 *   "pros":   { "car": 1 },           // approved pros covering this spot
 *   "online": { "car": 1 }            // of those, online right now
 * }
 *
 * No individual professional data is returned.
 */
final class CategoryAvailabilityEndpoint
{
    public function handle(Request $request): void
    {
        if ($request->method !== 'GET') {
            Response::fail('Method not allowed', 405);
            return;
        }

        $cityId = (int) $request->input('city_id', '1');
        if (ReferenceData::cityById($cityId) === null) {
            Response::fail('Invalid city_id', 422, 'validation');
            return;
        }

        $rawLat = $request->input('lat');
        $rawLng = $request->input('lng');
        $lat = is_numeric($rawLat) ? (float) $rawLat : null;
        $lng = is_numeric($rawLng) ? (float) $rawLng : null;
        if ($lat !== null && ($lat < -90 || $lat > 90)) {
            $lat = null;
        }
        if ($lng !== null && ($lng < -180 || $lng > 180)) {
            $lng = null;
        }
        if ($lat === null || $lng === null) {
            $lat = $lng = null;
        }

        $result = (new ProRepository())->categoryAvailability($cityId, $lat, $lng);

        Response::ok([
            'city_id' => $cityId,
            'uses_gps' => $lat !== null,
            'available' => $result['available'],
            'pros' => (object) $result['pros'],
            'online' => (object) $result['online'],
        ]);
    }
}
