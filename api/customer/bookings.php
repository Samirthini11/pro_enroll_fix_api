<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Customer;

use ProEnroll\Api\Config;
use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\Middleware\JwtTokenMiddleware;
use ProEnroll\Api\Services\AuthService;
use ProEnroll\Api\Services\BookingPushNotifier;
use ProEnroll\Api\Services\BookingRepository;
use ProEnroll\Api\Services\ProRepository;
use ProEnroll\Api\Services\DemandRepository;
use ProEnroll\Api\Services\ServicePriceRepository;
use ProEnroll\Api\Services\WorkingHoursRepository;

/**
 * GET  /v1/customer/bookings
 * POST /v1/customer/bookings
 */
final class BookingsEndpoint
{
    public function handle(Request $request): void
    {
        if (!JwtTokenMiddleware::require($request)) {
            return;
        }

        $auth = new AuthService();
        $customerId = $auth->resolveCustomerId($request);
        if ($customerId === null) {
            Response::fail('Customer account required. Sign in with OTP first.', 403, 'forbidden');
            return;
        }

        $bookings = new BookingRepository();

        if ($request->method === 'GET') {
            $bookings->expireStaleConfirmedOffers();
            $bookings->autoCompleteStaleAwaitingPayments();
            $rows = $bookings->listForCustomer($customerId);
            $list = array_map(static fn ($r) => $bookings->bookingPayload($r), $rows);
            Response::ok(['bookings' => $list]);
            return;
        }

        if ($request->method !== 'POST') {
            Response::fail('Method not allowed', 405);
            return;
        }

        try {
            $proId = (int) $request->input('professional_id', 0);
            $category = (string) $request->input('category_code', '');
            $problem = trim((string) $request->input('problem_description', ''));
            $address = trim((string) $request->input('address_text', ''));
            $cityId = (int) $request->input('city_id', 1);
            $scheduled = (string) $request->input('scheduled_at', '');

            if ($proId < 1 || $category === '' || $problem === '' || $address === '') {
                Response::fail('Missing required booking fields', 422, 'validation');
                return;
            }

            if ($scheduled === '') {
                $scheduledTs = time() + 3600;
            } else {
                $scheduledTs = strtotime($scheduled);
                if ($scheduledTs === false) {
                    Response::fail('Invalid scheduled_at datetime', 422, 'validation');
                    return;
                }
            }

            // Prefer visit at least 30 minutes from now (IST server clock).
            $minTs = time() + 30 * 60;
            if ($scheduledTs < $minTs) {
                Response::fail(
                    'scheduled_at must be at least 30 minutes from now',
                    422,
                    'scheduled_too_soon',
                );
                return;
            }

            $pros = new ProRepository();
            $pro = $pros->findById($proId);
            if ($pro === null) {
                Response::fail('Technician not found', 404, 'not_found');
                return;
            }

            // Dual-role: cannot book yourself.
            $callerPhone = (string) ($request->authUser['phone'] ?? '');
            $proPhone = (string) ($pro['phone_e164'] ?? '');
            if ($callerPhone !== '' && $proPhone !== '') {
                $selfPro = $pros->findByPhone($callerPhone);
                if ($selfPro !== null && (int) $selfPro['id'] === $proId) {
                    Response::fail(
                        'You cannot book yourself. Choose another professional.',
                        422,
                        'cannot_book_self',
                    );
                    return;
                }
            }

            try {
                [$addressLat, $addressLng] = BookingRepository::parseGeoInput(
                    $request->input('address_lat'),
                    $request->input('address_lng'),
                );
            } catch (\InvalidArgumentException $e) {
                Response::fail($e->getMessage(), 422, 'validation');
                return;
            }

            if ($addressLat === null || $addressLng === null) {
                Response::fail(
                    'Confirm service location on the map (address_lat / address_lng required)',
                    422,
                    'location_required',
                );
                return;
            }

            // Server-authoritative service area: exact pro pin (or city centre)
            // vs the confirmed address. The app only gets a rounded centre, so
            // allow 1 km on top of the pro's radius.
            $proPinLat = $pro['home_lat'] !== null ? (float) $pro['home_lat'] : null;
            $proPinLng = $pro['home_lng'] !== null ? (float) $pro['home_lng'] : null;
            if ($proPinLat === null || $proPinLng === null) {
                $proCity = \ProEnroll\Api\ReferenceData::cityById((int) $pro['city_id']);
                $proPinLat = $proCity !== null ? (float) $proCity['latitude'] : null;
                $proPinLng = $proCity !== null ? (float) $proCity['longitude'] : null;
            }
            if ($proPinLat !== null && $proPinLng !== null) {
                $km = ProRepository::haversineKm($addressLat, $addressLng, $proPinLat, $proPinLng);
                $radiusKm = max(1, (int) ($pro['work_radius_km'] ?? 5));
                if ($km > $radiusKm + 1.0) {
                    Response::fail(
                        sprintf('This address is outside the professional\'s service area (%.1f km, max %d km).', $km, $radiusKm),
                        422,
                        'outside_service_area',
                    );
                    return;
                }
            }

            // The visit must fall inside the pro's working hours (if they set any).
            $hoursRepo = new WorkingHoursRepository();
            $visitAt = (new \DateTimeImmutable('@' . $scheduledTs))->setTimezone(new \DateTimeZone('Asia/Kolkata'));
            if (!$hoursRepo->isWorkingNow($proId, $visitAt)) {
                Response::fail(
                    'The professional does not work at that time. '
                    . self::hoursSummary($hoursRepo->get($proId)['days']),
                    422,
                    'outside_working_hours',
                );
                return;
            }

            $settings = new \ProEnroll\Api\Services\PlatformSettingsRepository();
            // Server-authoritative: use the pro's fee for this service category.
            $visitFeePaise = $settings->clampVisitFeePaise(
                $pros->resolveVisitFeePaise($proId, $category),
            );
            if ($visitFeePaise < $settings->visitFeeMinPaise()) {
                Response::fail('visit_fee_paise required', 422, 'validation');
                return;
            }

            $existing = $bookings->findActiveForCustomerProCategory($customerId, $proId, $category);
            if ($existing !== null) {
                Response::fail(
                    'You already have an active booking with this professional for this service. Complete or cancel it before booking again.',
                    409,
                    'booking_in_progress',
                );
                return;
            }

            // Optional services picked by the customer; prices always come from the DB.
            $services = [];
            $serviceIds = $request->input('service_ids');
            if (is_array($serviceIds) && $serviceIds !== []) {
                $wanted = array_values(array_unique(array_map('intval', $serviceIds)));
                $services = array_values(array_filter(
                    (new ServicePriceRepository())->offeredByProfessional($proId, $category),
                    static fn (array $s): bool => in_array($s['id'], $wanted, true),
                ));
                if (count($services) !== count($wanted)) {
                    Response::fail(
                        'A selected service is no longer offered. Go back and choose again.',
                        409,
                        'service_unavailable',
                    );
                    return;
                }
                $expected = $request->input('services_total_paise');
                if (is_numeric($expected)
                    && (int) $expected !== array_sum(array_column($services, 'price_paise'))
                ) {
                    Response::fail(
                        'Service prices have changed. Go back and check the new price.',
                        409,
                        'service_price_changed',
                    );
                    return;
                }
            }

            // Visit fee is collected after work is completed — not at booking time.
            $row = $bookings->create([
                'customer_id' => $customerId,
                'professional_id' => $proId,
                'category_code' => $category,
                'problem_description' => $problem,
                'address_text' => $address,
                'address_lat' => $addressLat,
                'address_lng' => $addressLng,
                'city_id' => $cityId,
                'visit_fee_paise' => $visitFeePaise,
                'visit_fee_paid' => false,
                'visit_fee_payment_method' => null,
                'scheduled_at' => date('Y-m-d H:i:s', $scheduledTs),
                'services' => $services,
            ]);

            BookingPushNotifier::newBookingForPro($pro, $row);

            (new DemandRepository())->log(
                $category,
                $cityId,
                $addressLat,
                $addressLng,
                $customerId,
                'booking',
                true,
            );

            Response::ok(['booking' => $bookings->bookingPayload($row)], 201);
        } catch (\Throwable $e) {
            Response::fail(
                Config::bool('APP_DEBUG') ? $e->getMessage() : 'Could not create booking',
                500,
                'booking_create_failed',
            );
        }
    }

    /**
     * "Working hours: Mon 09:00–18:00, Tue 09:00–18:00."
     *
     * @param list<array<string, mixed>> $days
     */
    private static function hoursSummary(array $days): string
    {
        $parts = [];
        foreach ($days as $d) {
            if ($d['enabled']) {
                $parts[] = $d['name'] . ' ' . $d['start'] . '–' . $d['end'];
            }
        }

        return $parts === [] ? '' : 'Working hours: ' . implode(', ', $parts) . '.';
    }
}
