<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Screens;

use ProEnroll\Api\Endpoints\ScreenHandler;
use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\ReferenceData;
use ProEnroll\Api\Services\CustomerRepository;
use ProEnroll\Api\Services\DemandRepository;

/**
 * Flutter: "Demand in my area" card
 * GET /v1/screens/demand?days=7
 *
 * What customers inside the pro's work radius looked for. Counts only —
 * no customer data. "unserved" = nobody was available when they looked.
 */
final class ProDemandScreen extends ScreenHandler
{
    public function handle(Request $request): void
    {
        if (!$this->requireAuth($request)) {
            return;
        }
        if ($request->method !== 'GET') {
            Response::fail('Method not allowed', 405);
            return;
        }

        $this->ensurePro($request);
        $pro = $this->proRow($request);
        if ($pro === null) {
            Response::fail('Professional profile not found', 404, 'not_found');
            return;
        }

        $days = max(1, min(30, (int) ($request->query['days'] ?? 7)));
        $radius = max(1, (int) ($pro['work_radius_km'] ?? 10));

        $lat = $pro['home_lat'] !== null ? (float) $pro['home_lat'] : null;
        $lng = $pro['home_lng'] !== null ? (float) $pro['home_lng'] : null;
        if ($lat === null || $lng === null) {
            $city = ReferenceData::cityById((int) $pro['city_id']);
            $lat = $city !== null ? (float) $city['latitude'] : null;
            $lng = $city !== null ? (float) $city['longitude'] : null;
        }

        $myCodes = array_map(
            static fn (array $s): string => (string) $s['category_code'],
            $this->pros->getSkills((int) $pro['id']),
        );

        // The pro's own look-ups as a customer (same phone) are not demand.
        $phone = (string) ($pro['phone_e164'] ?? '');
        $own = $phone !== '' ? (new CustomerRepository())->findByPhone($phone) : null;

        $myCustomers = 0;
        $items = [];
        $repo = new DemandRepository();
        if ($lat !== null && $lng !== null) {
            $names = [];
            foreach (ReferenceData::categories() as $c) {
                $names[(string) $c['code']] = (string) $c['name_en'];
            }
            foreach ($repo->near($lat, $lng, $radius, $myCodes, $days, $own !== null ? (int) $own['id'] : null, $myCustomers) as $row) {
                $row['category_name'] = $names[$row['category_code']] ?? $row['category_code'];
                $items[] = $row;
            }
        }

        $mine = array_values(array_filter($items, static fn (array $r): bool => $r['mine']));
        Response::ok([
            'screen' => 'demand',
            'available' => $repo->isAvailable(),
            'days' => $days,
            'radius_km' => $radius,
            'my_total' => array_sum(array_map(static fn (array $r): int => $r['searches'] + $r['bookings'], $mine)),
            // Different people; my_total counts every search and booking.
            'my_customers' => $myCustomers,
            'items' => $items,
        ]);
    }
}
