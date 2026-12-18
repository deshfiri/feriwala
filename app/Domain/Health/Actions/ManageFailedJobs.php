<?php

namespace App\Domain\Health\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Settings\Policies\BrandingPolicy;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Retry or remove failed jobs from Admin → System health (2026-12-18), so
 * nobody needs the server or a GitHub workflow to deal with one.
 *
 * For the Super Admin and staff who manage System settings, the same people
 * who may open the page. Each step is written to the activity log with the
 * job's name, never its payload, which can hold a customer's details.
 */
class ManageFailedJobs
{
    public function __construct(
        protected FailedJobProviderInterface $failer,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * Put the job back on its queue to run again. False when it is no longer
     * there (already retried, removed, or cleared overnight).
     */
    public function retry(User $actor, string $id): bool
    {
        $job = $this->find($actor, $id);

        if ($job === null) {
            return false;
        }

        Artisan::call('queue:retry', ['id' => [$id]]);

        $this->record($actor, 'health.failed_job_retried', $id, $job);

        return true;
    }

    /**
     * Delete the record of a failed job without running it again.
     */
    public function remove(User $actor, string $id): bool
    {
        $job = $this->find($actor, $id);

        if ($job === null) {
            return false;
        }

        $this->failer->forget($id);

        $this->record($actor, 'health.failed_job_removed', $id, $job);

        return true;
    }

    /**
     * Delete every failed job that had failed by `$shownAt`, the moment the
     * page was read: what the person saw and agreed to. One that fails after
     * that stays, so new trouble is never cleared unseen.
     */
    public function removeAll(User $actor, CarbonImmutable $shownAt): int
    {
        $this->authorize($actor);

        $removed = DB::table('failed_jobs')->where('failed_at', '<=', $shownAt)->delete();

        $this->audit->handle(new AuditEntry(
            action: 'health.failed_jobs_removed',
            actorId: $actor->id,
            after: ['removed' => $removed, 'failed_by' => $shownAt->toIso8601String()],
            module: 'health',
        ));

        return $removed;
    }

    /**
     * @return array{job: string, queue: string}|null
     */
    protected function find(User $actor, string $id): ?array
    {
        $this->authorize($actor);

        $row = $this->failer->find($id);

        if ($row === null) {
            return null;
        }

        $fields = (array) $row;
        $payload = json_decode(is_string($fields['payload'] ?? null) ? $fields['payload'] : '', true);
        $job = is_array($payload) && is_string($payload['displayName'] ?? null) ? $payload['displayName'] : '?';

        return ['job' => class_basename($job), 'queue' => is_string($fields['queue'] ?? null) ? $fields['queue'] : ''];
    }

    /**
     * @param  array{job: string, queue: string}  $job
     */
    protected function record(User $actor, string $action, string $id, array $job): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            // A failed job's id is a UUID; the log's subject id is a number.
            before: ['failed_job' => $id, ...$job],
            module: 'health',
        ));
    }

    protected function authorize(User $actor): void
    {
        if (! BrandingPolicy::canManage($actor)) {
            throw new AuthorizationException('You may not manage failed jobs.');
        }
    }
}
