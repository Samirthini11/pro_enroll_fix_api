<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Customer;

use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\Middleware\JwtTokenMiddleware;
use ProEnroll\Api\ReferenceData;
use ProEnroll\Api\Services\AuthService;
use ProEnroll\Api\Services\BookingPushNotifier;
use ProEnroll\Api\Services\BookingRepository;
use ProEnroll\Api\Services\ProRepository;

/**
 * GET  /v1/customer/bookings/{id}
 * POST /v1/customer/bookings/{id}/cancel
 * POST /v1/customer/bookings/{id}/location
 * POST /v1/customer/bookings/{id}/complete
 * POST /v1/customer/bookings/{id}/pay-visit-fee
 * POST /v1/customer/bookings/{id}/rating
 */
final class BookingDetailEndpoint
{
    public function handle(Request $request, int $bookingId): void
    {
        if (!JwtTokenMiddleware::require($request)) {
            return;
        }

        $auth = new AuthService();
        $customerId = $auth->resolveCustomerId($request);
        if ($customerId === null) {
            Response::fail('Customer account required', 403, 'forbidden');
            return;
        }

        $bookings = new BookingRepository();
        $path = $request->path;

        if (str_ends_with($path, '/cancel') && $request->method === 'POST') {
            $before = $bookings->findByIdForCustomer($bookingId, $customerId);
            if ($before === null) {
                Response::fail('Booking not found', 404, 'not_found');
                return;
            }
            if (!$bookings->cancelForCustomer($bookingId, $customerId)) {
                if ($bookings->customerDailyCancelsRemaining($customerId) <= 0) {
                    Response::fail(
                        $bookings->dailyCancelLimitMessage('customer'),
                        400,
                        'daily_cancel_limit',
                    );
                    return;
                }
                $status = (string) ($before['status'] ?? '');
                $msg = $status === 'en_route'
                    ? 'Cancel unlocks after the technician stays in the same place for '
                        . BookingRepository::STUCK_CANCEL_MINUTES
                        . ' minutes'
                    : 'Cannot cancel this booking in its current state';
                Response::fail($msg, 400, 'invalid_state');
                return;
            }
            $row = $bookings->findByIdForCustomer($bookingId, $customerId);
            if ($row !== null) {
                BookingPushNotifier::cancelledForPro($row);
            }
            Response::ok(['booking' => $bookings->bookingPayload($row ?? [])]);
            return;
        }

        if (str_ends_with($path, '/location') && $request->method === 'POST') {
            $this->relocate($request, $bookings, $bookingId, $customerId);
            return;
        }

        if (str_ends_with($path, '/pay-visit-fee') && $request->method === 'POST') {
            $method = strtolower(trim((string) $request->input('visit_fee_payment_method', 'upi')));
            if (!in_array($method, ['upi', 'card', 'netbanking'], true)) {
                Response::fail('visit_fee_payment_method must be upi, card, or netbanking', 422, 'validation');
                return;
            }
            $before = $bookings->findByIdForCustomer($bookingId, $customerId);
            if ($before === null) {
                Response::fail('Booking not found', 404, 'not_found');
                return;
            }
            $row = $bookings->payVisitFeeForCustomer($bookingId, $customerId, $method);
            if ($row === null) {
                Response::fail(
                    'Visit fee can be paid after the technician finishes the job',
                    400,
                    'invalid_state',
                );
                return;
            }
            if (empty($before['visit_fee_paid'])) {
                // Customer just paid — notify pro only (communication to the other party).
                BookingPushNotifier::visitFeePaidForPro($row);
            }
            Response::ok(['booking' => $bookings->bookingPayload($row)]);
            return;
        }

        if (str_ends_with($path, '/complete') && $request->method === 'POST') {
            Response::fail(
                'Pay the visit fee to confirm work and complete this booking',
                400,
                'pay_to_complete',
            );
            return;
        }

        if (str_ends_with($path, '/rating') && $request->method === 'POST') {
            $stars = (int) $request->input('stars', 0);
            $review = (string) $request->input('review_text', '');
            if ($stars < 1 || $stars > 5) {
                Response::fail('stars must be 1-5', 422, 'validation');
                return;
            }
            if (!$bookings->addRating($bookingId, $customerId, $stars, $review !== '' ? $review : null)) {
                Response::fail('Cannot rate this booking', 400, 'invalid_state');
                return;
            }
            $row = $bookings->findByIdForCustomer($bookingId, $customerId);
            Response::ok(['booking' => $bookings->bookingPayload($row ?? [])]);
            return;
        }

        if ($request->method !== 'GET') {
            Response::fail('Method not allowed', 405);
            return;
        }

        $bookings->expireStaleConfirmedOffers();
        $bookings->autoCompleteStaleAwaitingPayments();
        $row = $bookings->findByIdForCustomer($bookingId, $customerId);
        if ($row === null) {
            Response::fail('Booking not found', 404, 'not_found');
            return;
        }

        Response::ok(['booking' => $bookings->bookingPayload($row)]);
    }

    /** Customer moves the service pin; allowed until the technician arrives. */
    private function relocate(
        Request $request,
        BookingRepository $bookings,
        int $bookingId,
        int $customerId,
    ): void {
        $before = $bookings->findByIdForCustomer($bookingId, $customerId);
        if ($before === null) {
            Response::fail('Booking not found', 404, 'not_found');
            return;
        }

        try {
            [$lat, $lng] = BookingRepository::parseGeoInput(
                $request->input('address_lat'),
                $request->input('address_lng'),
            );
        } catch (\InvalidArgumentException $e) {
            Response::fail($e->getMessage(), 422, 'validation');
            return;
        }
        if ($lat === null || $lng === null) {
            Response::fail('address_lat and address_lng are required', 422, 'location_required');
            return;
        }

        // Optional: the written address and city stay as booked when not sent.
        $address = trim((string) $request->input('address_text', ''));
        if ($address === '') {
            $address = (string) $before['address_text'];
        }
        if (mb_strlen($address) > 255) {
            Response::fail('Address is too long (max 255 characters)', 422, 'validation');
            return;
        }
        $cityId = (int) $request->input('city_id', 0);
        if ($cityId < 1 || ReferenceData::cityById($cityId) === null) {
            $cityId = (int) $before['city_id'];
        }

        $tooLate = 'The location can be changed only until the technician arrives';
        if (!BookingRepository::canCustomerRelocate($before)) {
            Response::fail($tooLate, 400, 'invalid_state');
            return;
        }

        $pro = (new ProRepository())->findById((int) $before['professional_id']);
        $areaError = $pro !== null ? ProRepository::serviceAreaError($pro, $lat, $lng) : null;
        if ($areaError !== null) {
            Response::fail($areaError, 422, 'outside_service_area');
            return;
        }

        if (!$bookings->relocateForCustomer($bookingId, $customerId, $lat, $lng, $address, $cityId)) {
            Response::fail($tooLate, 400, 'invalid_state');
            return;
        }

        $row = $bookings->findByIdForCustomer($bookingId, $customerId) ?? $before;
        $moved = (string) $row['address_text'] !== (string) $before['address_text']
            || (float) $row['address_lat'] !== (float) $before['address_lat']
            || (float) $row['address_lng'] !== (float) $before['address_lng'];
        if ($moved) {
            BookingPushNotifier::relocatedForPro($row);
        }
        Response::ok(['booking' => $bookings->bookingPayload($row)]);
    }
}
