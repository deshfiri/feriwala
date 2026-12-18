<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Health\Actions\ManageFailedJobs;
use App\Domain\Health\Queries\BackgroundWorkHealth;
use App\Domain\Settings\Policies\BrandingPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin → System health: the queues, the workers, the scheduler and the jobs
 * that failed, read live and refreshed while the page is open — the same
 * figures the check that runs every minute alerts on. A failed job can be
 * retried or removed here, one at a time or all at once, so nothing has to be
 * run on the server.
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
                'failed_keep_days' => (int) config('health.failed_keep_days'),
            ],
        ]);
    }

    public function retry(Request $request, string $failedJob, ManageFailedJobs $jobs): RedirectResponse
    {
        $done = $jobs->retry($this->actor($request), $failedJob);

        return $this->said($done ? 'success' : 'error', $done ? 'health.failed.retried' : 'health.failed.gone');
    }

    public function destroy(Request $request, string $failedJob, ManageFailedJobs $jobs): RedirectResponse
    {
        $done = $jobs->remove($this->actor($request), $failedJob);

        return $this->said($done ? 'success' : 'error', $done ? 'health.failed.removed' : 'health.failed.gone');
    }

    public function destroyAll(Request $request, ManageFailedJobs $jobs): RedirectResponse
    {
        $validated = $request->validate(['shown_at' => ['required', 'date']]);

        $removed = $jobs->removeAll($this->actor($request), CarbonImmutable::parse($validated['shown_at']));

        return $this->said('success', 'health.failed.removed_all', ['count' => $removed]);
    }

    protected function actor(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && BrandingPolicy::canManage($user), 403);

        return $user;
    }

    /**
     * @param  array<string, int|string>  $replace
     */
    protected function said(string $type, string $line, array $replace = []): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => trans_choice($line, (int) ($replace['count'] ?? 1), $replace)]);

        return back();
    }
}
