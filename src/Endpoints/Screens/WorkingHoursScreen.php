<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Screens;

use ProEnroll\Api\Endpoints\ScreenHandler;
use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\Services\WorkingHoursRepository;

/**
 * Flutter: WorkingHoursScreen (India time)
 * GET /v1/screens/working-hours
 * PUT /v1/screens/working-hours
 *   { "days": [ { "day": 1, "enabled": true, "start": "09:00", "end": "18:00" }, ... ] }
 *
 * No working day at all = available any time (customers see you whenever
 * you are online). Outside your hours you are hidden from search.
 */
final class WorkingHoursScreen extends ScreenHandler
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
        $repo = new WorkingHoursRepository();

        if ($request->method === 'PUT') {
            if (!$repo->isAvailable()) {
                Response::fail('Working hours are not available yet', 503, 'migration_required');
                return;
            }
            $days = $request->input('days');
            if (!is_array($days)) {
                Response::fail('days must be a list', 422, 'validation');
                return;
            }
            try {
                $repo->save($proId, array_values($days));
            } catch (\InvalidArgumentException $e) {
                Response::fail($e->getMessage(), 422, 'validation');
                return;
            }
        }

        $hours = $repo->get($proId);
        Response::ok([
            'screen' => 'working_hours',
            'timezone' => 'Asia/Kolkata',
            'set' => $hours['set'],
            'working_now' => $repo->isWorkingNow($proId),
            'days' => $hours['days'],
        ]);
    }
}
