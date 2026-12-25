<?php

namespace App\Console\Commands;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Actions\BuildBatchDefinition;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycBatchGroup;
use App\Domain\Kyc\Models\KycDocumentType;
use App\Domain\Kyc\Models\KycRequirementSlot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * `php artisan kyc:restore-documents {set}` — puts back, in a requirement set's
 * draft, every document its newest published version asks for but the draft
 * has lost (Project Owner, 2026-12-18: "add the three documents back").
 *
 * The builder never deletes a document: taking one out of a group drops its
 * place there and archives it. So restoring one is unarchiving it, switching it
 * on, giving it its place in its group again — required and ordered as the
 * published version had it — and unarchiving any of its files that version
 * asked for. Nothing is created and nothing is published; publishing is
 * `kyc:publish-set`.
 *
 * Without `--apply` it reads only. A repeat finds nothing to restore.
 */
class RestoreKycDocumentsCommand extends Command
{
    protected $signature = 'kyc:restore-documents {set : The requirement set\'s name or key} {--apply : Restore them}';

    protected $description = 'Restore, in a requirement set\'s draft, the documents its published version asks for but the draft has lost';

    public function handle(BuildBatchDefinition $definitions, RecordAuditLog $audit): int
    {
        $wanted = $this->argument('set');
        $wanted = trim(is_string($wanted) ? $wanted : '');
        $batch = KycBatch::query()->where('key', $wanted)->first()
            ?? KycBatch::query()->where('name', $wanted)->first();

        if (! $batch instanceof KycBatch) {
            $this->components->error('No requirement set has that name or key.');

            return self::FAILURE;
        }

        $published = $batch->latestVersion();

        if ($published === null) {
            $this->components->error($batch->name.' was never published: there is nothing to restore from.');

            return self::FAILURE;
        }

        $draft = $definitions->handle($batch);
        $draftGroups = [];

        foreach ($draft['groups'] as $group) {
            $draftGroups[$group['key']] = array_column($group['requirements'], 'key');
        }

        /** @var list<array{group: KycBatchGroup, type: KycDocumentType, required: bool, sort: int, slots: list<string>, name: string}> $restore */
        $restore = [];
        $problems = [];

        foreach ($published->definition['groups'] as $group) {
            foreach ($group['requirements'] as $requirement) {
                if (in_array($requirement['key'], $draftGroups[$group['key']] ?? [], true)) {
                    continue;
                }

                $home = KycBatchGroup::query()->where('kyc_batch_id', $batch->id)->where('key', $group['key'])->first();
                $type = KycDocumentType::query()->where('kyc_batch_id', $batch->id)->where('key', $requirement['key'])->first();

                if ($home === null || $type === null) {
                    $problems[] = sprintf('"%s" in "%s": %s', $requirement['name'], $group['name'], $home === null ? 'the group is gone from the draft' : 'the document no longer exists');

                    continue;
                }

                $restore[] = [
                    'group' => $home,
                    'type' => $type,
                    'required' => (bool) $requirement['required'],
                    'sort' => (int) ($requirement['sort'] ?? 0),
                    'slots' => array_column($requirement['slots'], 'key'),
                    'name' => (string) $requirement['name'],
                ];
            }
        }

        if ($restore === [] && $problems === []) {
            $this->components->info($batch->name.' has every document its version '.$published->version.' asks for. Nothing to restore.');

            return self::SUCCESS;
        }

        $this->table(['Group', 'Document', 'Now', 'Required'], array_map(fn (array $item) => [
            $item['group']->name,
            $item['name'],
            $item['type']->isArchived() ? 'removed (archived)' : ($item['type']->is_active ? 'not in the group' : 'switched off'),
            $item['required'] ? 'yes' : 'no',
        ], $restore));

        foreach ($problems as $problem) {
            $this->components->warn('Cannot restore '.$problem.'.');
        }

        if (! $this->option('apply')) {
            $this->components->info(count($restore).' to restore from version '.$published->version.'. Nothing was changed.');

            return $problems === [] ? self::SUCCESS : self::FAILURE;
        }

        DB::transaction(function () use ($restore, $batch, $published, $audit) {
            foreach ($restore as $item) {
                $item['type']->forceFill(['archived_at' => null, 'is_active' => true])->save();

                $item['group']->items()->updateOrCreate(
                    ['kyc_document_type_id' => $item['type']->id],
                    ['is_required' => $item['required'], 'sort_order' => $item['sort']],
                );

                KycRequirementSlot::query()
                    ->where('kyc_document_type_id', $item['type']->id)
                    ->whereIn('key', $item['slots'])
                    ->whereNotNull('archived_at')
                    ->update(['archived_at' => null]);
            }

            // Which documents came back, never their wording.
            $audit->handle(new AuditEntry(
                action: 'kyc.batch_documents_restored',
                actorId: null,
                actorType: 'system',
                auditableType: KycBatch::class,
                auditableId: $batch->id,
                after: [
                    'batch' => $batch->key,
                    'from_version' => $published->version,
                    'requirements' => array_map(fn (array $item) => $item['type']->key, $restore),
                ],
                reason: 'Documents restored from the published version (Project Owner, 2026-12-18).',
                module: 'kyc',
            ));
        });

        $this->components->info(count($restore).' restored in '.$batch->name.'. Not published: run kyc:publish-set to publish it.');

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
