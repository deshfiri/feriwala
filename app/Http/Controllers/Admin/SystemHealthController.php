<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Health\Queries\BackgroundWorkHealth;
use App\Domain\Settings\Policies\BrandingPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin → System health: the queues, the workers, the scheduler and the jobs
 * that failed, read live and refreshed while the page is open — the same
 * figures the check that runs every minute alerts on. Nothing to approve and
 * nothing to run on the server.
 *
 * For the Super Admin and staff who manage System settings.
 */
class SystemHealthController extends Controller
{
    public function index(Request $request, BackgroundWorkHealth $health): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User && BrandingPolicy::canManage($user), 403);

        return Inertia::render('admin/system-health', [
            'health' => $health->snapshot(),
            'limits' => [
                'backlog_alert' => (int) config('health.backlog_alert'),
                'failed_alert' => (int) config('health.failed_alert'),
                'worker_quiet_minutes' => (int) config('health.worker_quiet_minutes'),
                'fallback' => config('health.fallback.enabled') === true,
            ],
        ]);
    }
}
