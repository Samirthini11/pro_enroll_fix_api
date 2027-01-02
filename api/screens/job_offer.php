<?php



declare(strict_types=1);



namespace ProEnroll\Api\Endpoints\Screens;



use ProEnroll\Api\Endpoints\ScreenHandler;

use ProEnroll\Api\Http\Request;

use ProEnroll\Api\Http\Response;

use ProEnroll\Api\Services\BookingPushNotifier;
use ProEnroll\Api\Services\BookingRepository;



/**

 * Flutter: OfferDetailScreen

 * GET /v1/screens/job-offer/{id}

 * POST /v1/screens/job-offer/{id}/accept

 * POST /v1/screens/job-offer/{id}/reject
 * POST /v1/screens/job-offer/{id}/start   (scheduled visit → on the way)

 */

final class JobOfferScreen extends ScreenHandler

{

    public function handle(Request $request): void

    {

        if (!$this->requireAuth($request)) {

            return;

        }



        $pro = $this->proRow($request);

        if ($pro === null) {

            Response::fail('Professional profile not found', 404);

            return;

        }



        $offerId = null;

        if (preg_match('#/job-offer/([^/]+)#', $request->path, $m)) {

            $offerId = $m[1];

        }



        if ($offerId === null || !ctype_digit($offerId)) {

            Response::fail('Offer not found', 404);

            return;

        }



        $bookingId = (int) $offerId;

        $proId = (int) $pro['id'];

        [$proLat, $proLng] = $this->proCoords($pro);

        $bookings = new BookingRepository();



        if ($request->method === 'GET') {

            $row = $bookings->findOfferForProfessional($bookingId, $proId);

            if ($row === null) {

                Response::fail('Offer not found', 404);

                return;

            }



            Response::ok([

                'screen' => 'job_offer',

                'offer' => $bookings->offerPayload($row, $proLat, $proLng),

            ]);

            return;

        }



        if ($request->method === 'POST' && str_ends_with($request->path, '/accept')) {

            // A visit later than ~2 h is only reserved (older apps don't know
            // scheduled jobs, so they keep the old behaviour).
            $offer = $bookings->findOfferForProfessional($bookingId, $proId);
            $schedule = $offer !== null
                && $request->input('supports_schedule') === true
                && $bookings->isAdvanceVisit($offer);

            // Block accept until the current job is completed / cancelled.
            $current = $schedule ? null : $bookings->findActiveForProfessional($proId);
            if ($current !== null) {
                Response::fail(
                    'Finish your current job before accepting a new one.',
                    409,
                    'job_in_progress',
                );
                return;
            }

            if ($offer === null) {
                Response::fail('Offer expired or already handled', 410, 'offer_expired');
                return;
            }

            $visitFee = (int) ($offer['visit_fee_paise'] ?? 0);
            $gate = $bookings->acceptWalletGate($proId, $visitFee);
            if (!$gate['ok']) {
                Response::fail($gate['message'], 403, 'wallet_limit');
                return;
            }

            if ($schedule) {
                if ($bookings->hasScheduleConflict($proId, $offer)) {
                    Response::fail(
                        'You already have a scheduled job around this time.',
                        409,
                        'schedule_conflict',
                    );
                    return;
                }
                $row = $bookings->scheduleOffer($bookingId, $proId);
                if ($row === null) {
                    Response::fail('Offer expired or already handled', 410, 'offer_expired');
                    return;
                }
                BookingPushNotifier::acceptedForCustomer($row, $pro);
                Response::ok([
                    'screen' => 'job_offer',
                    'accepted' => true,
                    'scheduled_job' => $bookings->scheduledPayload($row, $proLat, $proLng),
                    'next_route' => '/home',
                ]);
                return;
            }

            $acceptedRow = $bookings->acceptOffer($bookingId, $proId);

            if ($acceptedRow === null) {

                Response::fail('Offer expired or already handled', 410, 'offer_expired');

                return;

            }

            $active = $bookings->activeJobPayload($acceptedRow, $proLat, $proLng);
            $active['status'] = 'accepted';

            BookingPushNotifier::acceptedForCustomer($acceptedRow, $pro);

            Response::ok([

                'screen' => 'job_offer',

                'accepted' => true,

                'active_job' => $active,

                'next_route' => '/job/active',

            ]);

            return;

        }



        if ($request->method === 'POST' && str_ends_with($request->path, '/start')) {
            $row = $bookings->findScheduled($bookingId, $proId);
            if ($row === null) {
                Response::fail('This job is no longer scheduled', 410, 'offer_expired');
                return;
            }
            if ($bookings->findActiveForProfessional($proId) !== null) {
                Response::fail('Finish your current job before starting this one.', 409, 'job_in_progress');
                return;
            }
            $from = BookingRepository::startAllowedFrom($row);
            if (time() < $from) {
                Response::fail('You can start from ' . date('j M, g:i A', $from) . '.', 409, 'too_early');
                return;
            }
            $started = $bookings->startScheduled($bookingId, $proId);
            if ($started === null) {
                Response::fail('This job is no longer scheduled', 410, 'offer_expired');
                return;
            }
            BookingPushNotifier::statusForCustomer($started, 'on_the_way', $pro);
            Response::ok([
                'screen' => 'job_offer',
                'active_job' => $bookings->activeJobPayload($started, $proLat, $proLng),
                'next_route' => '/job/active',
            ]);
            return;
        }

        if ($request->method === 'POST' && str_ends_with($request->path, '/reject')) {

            if ($bookings->professionalDailyCancelsRemaining($proId) <= 0) {
                Response::fail(
                    $bookings->dailyCancelLimitMessage('professional'),
                    400,
                    'daily_cancel_limit',
                );
                return;
            }

            $offerRow = $bookings->findOfferForProfessional($bookingId, $proId)
                ?? $bookings->findScheduled($bookingId, $proId);
            if (!$bookings->rejectOffer($bookingId, $proId)) {

                Response::fail('Offer not found or already handled', 404);

                return;

            }

            if ($offerRow !== null) {
                BookingPushNotifier::rejectedForCustomer($offerRow, $pro);
            }

            Response::ok(['screen' => 'job_offer', 'rejected' => true]);

            return;

        }



        Response::fail('Method not allowed', 405);

    }

}

