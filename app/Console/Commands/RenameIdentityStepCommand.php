<?php

namespace App\Console\Commands;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Exceptions\InvalidKycBatch;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycBatchGroup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `php artisan kyc:rename-identity-step` — the verification step once called
 * "Personal Information Verification" is "Identity Verification" (Project
 * Owner, 2026-12-18), in the builder and in what new rounds are asked with.
 *
 * Without `--apply` it reads only: which requirement sets have such a step, and
 * whether the rename would be their only unpublished change. `--apply` renames
 * it (and its Bangla name, where one was written), then publishes a new
 * version only where nothing else is waiting to be published, so no other
 * unfinished edit goes live with it. A repeat changes nothing.
 *
 * Rounds already begun keep the version they were opened with; applicants
 * already read that step as "Identity Verification" whatever it was called.
 */
class RenameIdentityStepCommand extends Command
{
    public const FROM = 'Personal Information Verification';

    public const TO = 'Identity Verification';

    public const TO_BN = 'পরিচয় যাচাই';

    protected $signature = 'kyc:rename-identity-step {--apply : Rename it, and publish where that is the only change}';

    protected $description = 'Rename the "Personal Information Verification" step of every requirement set to "Identity Verification"';

    public function handle(PublishKycBatchVersion $publisher, RecordAuditLog $audit): int
    {
        $groups = KycBatchGroup::query()
            ->whereRaw('lower(trim(name)) = ?', [mb_strtolower(self::FROM)])
            ->orderBy('kyc_batch_id')
            ->get();

        if ($groups->isEmpty()) {
            $this->components->info('No step is called "'.self::FROM.'". Nothing to do.');

            return self::SUCCESS;
        }

        /** @var array<int, KycBatch> $batches */
        $batches = KycBatch::query()->whereIn('id', $groups->pluck('kyc_batch_id')->unique())->get()->keyBy('id')->all();

        // Whether each set had other edits waiting before the rename touches it.
        $waiting = [];

        foreach ($batches as $id => $batch) {
            $waiting[$id] = $batch->published_version > 0 && $publisher->hasUnpublishedChanges($batch);
        }

        $this->table(
            ['Requirement set', 'Step', 'Bangla name', 'Published version', 'Other edits waiting'],
            $groups->map(fn (KycBatchGroup $group) => [
                $batches[$group->kyc_batch_id]->name,
                $group->name,
                $group->name_bn ?? '—',
                $batches[$group->kyc_batch_id]->published_version ?: 'never published',
                $waiting[$group->kyc_batch_id] ? 'yes: renamed only, not published' : 'no',
            ])->all(),
        );

        if (! $this->option('apply')) {
            $this->components->info('Each would be renamed "'.self::TO.'". Nothing was changed.');

            return self::SUCCESS;
        }

        $failed = false;

        foreach ($batches as $id => $batch) {
            $mine = $groups->where('kyc_batch_id', $id);

            DB::transaction(function () use ($mine, $batch, $audit) {
                foreach ($mine as $group) {
                    $before = ['name' => $group->name, 'name_bn' => $group->name_bn];

                    $group->forceFill([
                        'name' => self::TO,
                        'name_bn' => filled($group->name_bn) ? self::TO_BN : $group->name_bn,
                    ])->save();

                    $audit->handle(new AuditEntry(
                        action: 'kyc.batch_group_renamed',
                        actorId: null,
                        actorType: 'system',
                        auditableType: KycBatch::class,
                        auditableId: $batch->id,
                        before: $before,
                        after: ['name' => $group->name, 'name_bn' => $group->name_bn],
                        reason: 'The identity step is called "'.self::TO.'" (Project Owner, 2026-12-18).',
                        module: 'kyc',
                    ));
                }
            });

            if ($batch->published_version === 0) {
                $this->line(sprintf('RENAMED    %s (never published: nothing to publish)', $batch->name));

                continue;
            }

            if ($waiting[$id]) {
                $this->line(sprintf('RENAMED    %s (other edits are waiting: publish it in Verification requirements when they are ready)', $batch->name));

                continue;
            }

            try {
                $version = $publisher->handle($batch->refresh());
                $this->line(sprintf('PUBLISHED  %s as version %d', $batch->name, $version->version));
            } catch (InvalidKycBatch $invalid) {
                $failed = true;
                $this->line(sprintf('RENAMED    %s (not published: %s)', $batch->name, implode(' ', $invalid->problems)));
            }
        }

        $this->components->info('Done.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
