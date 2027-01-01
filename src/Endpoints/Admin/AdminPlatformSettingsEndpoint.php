<?php

declare(strict_types=1);

namespace ProEnroll\Api\Endpoints\Admin;

use ProEnroll\Api\Http\Request;
use ProEnroll\Api\Http\Response;
use ProEnroll\Api\Middleware\AdminMiddleware;
use ProEnroll\Api\Services\PlatformSettingsRepository;

/**
 * Fees, wallet limits and company UPI.
 *
 * GET /v1/admin/platform-settings
 * PUT /v1/admin/platform-settings   { "visit_commission_percent": 10, ... }  (any subset)
 */
final class AdminPlatformSettingsEndpoint
{
    public function handle(Request $request): void
    {
        if (!AdminMiddleware::require($request)) {
            return;
        }

        try {
            $settings = new PlatformSettingsRepository();
            if ($request->method === 'GET') {
                Response::ok($settings->adminSettings());
                return;
            }
            if ($request->method === 'PUT') {
                Response::ok($settings->updateAdminSettings($request->body));
                return;
            }
        } catch (\InvalidArgumentException $e) {
            Response::fail($e->getMessage(), 422, 'validation');
            return;
        } catch (\Throwable $e) {
            error_log('Platform settings failed: ' . $e->getMessage());
            Response::fail('Could not save platform settings', 500, 'admin_platform_settings_failed');
            return;
        }

        Response::fail('Method not allowed', 405);
    }
}
