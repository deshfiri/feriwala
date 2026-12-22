<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Exceptions\SensitiveActionRefused;
use App\Domain\Backup\Actions\CheckDatabaseBackups;
use App\Domain\Backup\Actions\ConfigureDatabaseBackup;
use App\Domain\Backup\Actions\RequestDatabaseBackup;
use App\Domain\Backup\BackupSettings;
use App\Domain\Backup\Models\DatabaseBackup;
use App\Domain\Backup\Policies\BackupPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin → Backups (D97): whether last night's copy of the database was made,
 * where copies go and how long they stay, and one now. No key or password is
 * ever sent to the page, only whether each is set.
 */
class BackupController extends Controller
{
    public function index(Request $request, BackupSettings $settings, CheckDatabaseBackups $check): Response
    {
        $actor = $this->actor($request);

        abort_unless(BackupPolicy::canView($actor), 403);

        $kept = DatabaseBackup::query()->kept();

        return Inertia::render('admin/backups/index', [
            'settings' => [
                'enabled' => $settings->isEnabled(),
                'is_configured' => $settings->isConfigured(),
                'endpoint' => $settings->endpoint(),
                'bucket' => $settings->bucket(),
                'has_keys' => $settings->accessKeyId() !== null && $settings->secretAccessKey() !== null,
                'has_password' => $settings->password() !== null,
                'keep_days' => $settings->keepDays(),
            ],
            'status' => [
                'late' => $check->isLate(CarbonImmutable::now()),
                'newest_at' => DatabaseBackup::newestGood()?->finished_at?->toIso8601String(),
                'kept' => (clone $kept)->count(),
                'kept_bytes' => (int) $kept->sum('bytes'),
                'next_at' => $settings->isReady() ? $this->nextNight()->toIso8601String() : null,
            ],
            'backups' => DatabaseBackup::query()->with('requestedBy:id,name')->latest('id')->limit(15)->get()
                ->map(fn (DatabaseBackup $backup) => [
                    'id' => $backup->public_id,
                    'status' => $backup->status->value,
                    'at' => ($backup->finished_at ?? $backup->started_at ?? $backup->created_at)->toIso8601String(),
                    'bytes' => $backup->bytes,
                    'by' => $backup->requestedBy?->name,
                    'error' => $backup->error,
                    'removed' => $backup->removed_at !== null,
                ])->all(),
            'limits' => [
                'min_days' => (int) config('backup.keep_days.min'),
                'max_days' => (int) config('backup.keep_days.max'),
                'always_keep' => (int) config('backup.always_keep'),
            ],
            'can' => ['manage' => BackupPolicy::canManage($actor)],
        ]);
    }

    public function update(Request $request, ConfigureDatabaseBackup $configure): RedirectResponse
    {
        $actor = $this->manager($request);

        $validated = $request->validate([
            'endpoint' => ['nullable', 'string', 'max:2048', 'url:https'],
            'bucket' => ['nullable', 'string', 'max:255'],
            'access_key_id' => ['nullable', 'string', 'max:255'],
            'secret_access_key' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255', 'confirmed', Password::min(12)],
            'keep_days' => ['required', 'integer', 'min:'.config('backup.keep_days.min'), 'max:'.config('backup.keep_days.max')],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $this->guarded(fn () => $configure->handle($actor, $validated, true, $actor->hasEnabledTwoFactorAuthentication(), $validated['reason'] ?? null), 'bucket');

        return $this->said('backups.saved');
    }

    public function toggle(Request $request, ConfigureDatabaseBackup $configure): RedirectResponse
    {
        $actor = $this->manager($request);

        $validated = $request->validate(['enabled' => ['required', 'boolean'], 'reason' => ['nullable', 'string', 'max:500']]);
        $on = (bool) $validated['enabled'];

        $this->guarded(fn () => $configure->turn($actor, $on, true, $actor->hasEnabledTwoFactorAuthentication(), $validated['reason'] ?? null), 'enabled');

        return $this->said($on ? 'backups.turned_on' : 'backups.turned_off');
    }

    public function store(Request $request, RequestDatabaseBackup $backup): RedirectResponse
    {
        $backup->handle($this->manager($request));

        return $this->said('backups.requested');
    }

    /** What the guard refuses (no two-step sign-in, say) is told on the form. */
    protected function guarded(callable $work, string $field): void
    {
        try {
            $work();
        } catch (SensitiveActionRefused $refused) {
            throw ValidationException::withMessages([$field => $refused->getMessage()]);
        }
    }

    protected function nextNight(): CarbonImmutable
    {
        $next = CarbonImmutable::now(config('app.timezone'))->startOfDay()->addHours((int) config('backup.first_hour'));

        return $next->isPast() ? $next->addDay() : $next;
    }

    protected function said(string $line): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __($line)]);

        return back();
    }

    protected function manager(Request $request): User
    {
        $actor = $this->actor($request);

        abort_unless(BackupPolicy::canManage($actor), 403);

        return $actor;
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }
}
