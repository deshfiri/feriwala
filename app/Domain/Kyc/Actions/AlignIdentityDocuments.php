<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Kyc\Enums\KycCompletionRule;
use App\Domain\Kyc\Enums\KycEvidenceType;
use App\Domain\Kyc\Enums\KycValueFormat;
use App\Domain\Kyc\IdentityDocuments;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycBatchGroup;
use App\Domain\Kyc\Models\KycBatchGroupRequirement;
use App\Domain\Kyc\Models\KycBatchVersion;
use App\Domain\Kyc\Models\KycDocumentType;
use App\Domain\Kyc\Models\KycRequirementSlot;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use Illuminate\Database\DatabaseManager;

/**
 * Brings a requirement set's identity documents up to what Banij asks for
 * ({@see IdentityDocuments}; Project Owner, 2026-12-23, D106): the number and
 * dates each one needs beside its pictures. The same for Partners and Vendors.
 *
 * Only adds what is missing, and turns a typed date that was asked as text
 * into a date. Nothing staff made is renamed or taken away: their pictures,
 * wording and extra items stay. A set holding other changes nobody has
 * published yet is left for staff, so publishing it never sends out what
 * someone else had not finished.
 */
final class AlignIdentityDocuments
{
    public function __construct(
        private readonly GenerateKycKey $keys,
        private readonly SaveKycBatchStructure $structure,
        private readonly PublishKycBatchVersion $publisher,
        private readonly RecordAuditLog $audit,
        private readonly DatabaseManager $database,
    ) {}

    /**
     * What would change in this set's identity documents.
     *
     * @return array{group: string|null, documents: list<array{type: KycDocumentType, name: string, add: list<array<string, mixed>>, to_date: list<KycRequirementSlot>, rename: list<KycRequirementSlot>}>, absent: list<string>, waiting: bool}
     */
    public function plan(KycBatch $batch): array
    {
        $group = $this->identityGroup($batch);
        $plan = ['group' => $group?->name, 'documents' => [], 'absent' => [], 'waiting' => false];

        if ($group === null) {
            return $plan;
        }

        $found = [];

        // Every group: the identity documents, and the business documents
        // wherever staff put them.
        $items = $batch->groups()->orderBy('sort_order')->get()
            ->flatMap(fn (KycBatchGroup $each) => $each->items()->with('requirement')->orderBy('sort_order')->get());

        foreach ($items as $item) {
            /** @var KycBatchGroupRequirement $item */
            $type = $item->requirement;
            $document = $type instanceof KycDocumentType ? self::documentOf($type->name) : null;

            if ($type === null || $document === null) {
                continue;
            }

            $found[] = $document;
            $slots = $type->slots()->active()->get();
            $byLabel = $slots->keyBy(fn (KycRequirementSlot $slot) => self::normalise($slot->label));
            $add = [];
            $toDate = [];
            $rename = [];

            // Named otherwise once ("NID number"): renamed, not asked twice.
            foreach (IdentityDocuments::RENAMED[$document] ?? [] as $old => [$new]) {
                $have = $byLabel->get(self::normalise($old));

                if ($have !== null && ! $byLabel->has(self::normalise($new))) {
                    $rename[] = $have;
                    $byLabel->put(self::normalise($new), $have);
                }
            }

            foreach (IdentityDocuments::slots($document) as $wanted) {
                if ($wanted['evidence'] !== KycEvidenceType::Value->value) {
                    continue;
                }

                $have = $byLabel->get(self::normalise((string) $wanted['label']));

                if ($have === null) {
                    $add[] = $wanted;
                } elseif ($wanted['format'] === KycValueFormat::Date->value
                    && $have->evidence_type === KycEvidenceType::Value
                    && $have->value_format !== KycValueFormat::Date->value) {
                    $toDate[] = $have;
                }
            }

            if ($add !== [] || $toDate !== [] || $rename !== []) {
                $plan['documents'][] = ['type' => $type, 'name' => $type->name, 'add' => $add, 'to_date' => $toDate, 'rename' => $rename];
            }
        }

        $plan['absent'] = array_values(array_diff(
            [IdentityDocuments::NATIONAL_ID, IdentityDocuments::PASSPORT, IdentityDocuments::DRIVING_LICENCE],
            $found,
        ));
        $plan['waiting'] = $batch->published_version > 0 && $this->publisher->hasUnpublishedChanges($batch);

        return $plan;
    }

    /**
     * Make the changes and publish them as the set's next version. Returns the
     * version published, or null when nothing needed doing or the set waits on
     * someone else's changes.
     */
    public function apply(KycBatch $batch): ?int
    {
        $plan = $this->plan($batch);

        if ($plan['documents'] === [] || $plan['waiting']) {
            return null;
        }

        return $this->database->transaction(function () use ($batch, $plan) {
            foreach ($plan['documents'] as $document) {
                $type = $document['type'];
                $position = (int) $type->slots()->active()->max('sort_order');

                foreach ($document['add'] as $slot) {
                    KycRequirementSlot::create([
                        'kyc_document_type_id' => $type->id,
                        'key' => $this->keys->forSlot($type, (string) $slot['label']),
                        'label' => $slot['label'],
                        'label_bn' => $slot['label_bn'],
                        'instructions' => null,
                        'instructions_bn' => null,
                        'is_required' => (bool) $slot['required'],
                        'evidence_type' => KycEvidenceType::Value,
                        'accepted_mime_types' => null,
                        'max_size_kb' => null,
                        'value_label' => $slot['value_label'],
                        'value_label_bn' => $slot['value_label_bn'],
                        'value_format' => $slot['format'] === KycValueFormat::Date->value ? KycValueFormat::Date->value : null,
                        'is_sensitive' => (bool) $slot['sensitive'],
                        'sort_order' => ++$position,
                    ]);
                }

                foreach ($document['to_date'] as $slot) {
                    $slot->forceFill(['value_format' => KycValueFormat::Date->value])->save();
                }

                foreach ($document['rename'] as $slot) {
                    foreach (IdentityDocuments::RENAMED[self::documentOf($document['name']) ?? ''] ?? [] as $old => [$new, $newBn]) {
                        if (self::normalise($slot->label) === self::normalise($old)) {
                            $slot->forceFill([
                                'label' => $new,
                                'label_bn' => $newBn,
                                'value_label' => $slot->value_label === null ? null : $new,
                                'value_label_bn' => $slot->value_label_bn === null ? null : $newBn,
                            ])->save();
                        }
                    }
                }

                $this->structure->refreshLegacyColumns($type);
            }

            $this->audit->handle(new AuditEntry(
                action: 'kyc.identity_documents_aligned',
                actorType: 'system',
                actorLabel: 'artisan kyc:identity-documents',
                auditableType: KycBatch::class,
                auditableId: $batch->id,
                after: [
                    'batch' => $batch->key,
                    'added' => array_sum(array_map(fn (array $document) => count($document['add']), $plan['documents'])),
                    'made_dates' => array_sum(array_map(fn (array $document) => count($document['to_date']), $plan['documents'])),
                ],
                module: 'kyc',
            ));

            return $this->publisher->handle($batch->refresh())->version;
        });
    }

    /**
     * Verifications of this set still being filled in (nothing sent yet) on an
     * older version that the newest only adds to: moved onto the newest, so
     * the applicant is asked for the new number and dates too, and keeps
     * everything already given (Project Owner, 2026-12-23).
     *
     * @return array{partners: int, vendors: int}
     */
    public function moveUnsentRounds(KycBatch $batch, bool $apply): array
    {
        $latest = $batch->latestVersion();

        if ($latest === null) {
            return ['partners' => 0, 'vendors' => 0];
        }

        $moved = ['partners' => 0, 'vendors' => 0];

        foreach (['partners' => KycSubmission::class, 'vendors' => SupplierKycSubmission::class] as $side => $model) {
            $rounds = $model::query()
                ->where('kyc_batch_id', $batch->id)
                ->where('status', 'draft')
                ->whereNull('submitted_at')
                ->whereNull('section_waiting_at')
                ->whereNull('sections')
                ->whereNotNull('kyc_batch_version_id')
                ->where('kyc_batch_version_id', '!=', $latest->id)
                ->get();

            foreach ($rounds as $round) {
                $from = KycBatchVersion::query()->find($round->kyc_batch_version_id);

                if ($from === null || ! self::onlyAdds($from->definition, $latest->definition)) {
                    continue;
                }

                $moved[$side]++;

                if ($apply) {
                    $round->forceFill(['kyc_batch_version_id' => $latest->id])->save();
                }
            }
        }

        if ($apply && $moved !== ['partners' => 0, 'vendors' => 0]) {
            $this->audit->handle(new AuditEntry(
                action: 'kyc.unsent_rounds_moved',
                actorType: 'system',
                actorLabel: 'artisan kyc:identity-documents',
                auditableType: KycBatch::class,
                auditableId: $batch->id,
                after: ['batch' => $batch->key, 'version' => $latest->version, ...$moved],
                module: 'kyc',
            ));
        }

        return $moved;
    }

    /**
     * Whether a newer version keeps every group, document and item of the
     * older one where it was, so what was given still fits.
     *
     * @param  array<string, mixed>  $older
     * @param  array<string, mixed>  $newer
     */
    public static function onlyAdds(array $older, array $newer): bool
    {
        $items = function (array $definition): array {
            $keys = [];

            foreach ($definition['groups'] ?? [] as $group) {
                foreach ($group['requirements'] ?? [] as $requirement) {
                    foreach ($requirement['slots'] ?? [] as $slot) {
                        $keys[] = $group['key'].'/'.$requirement['key'].'/'.$slot['key'];
                    }
                }
            }

            return $keys;
        };

        return array_diff($items($older), $items($newer)) === [];
    }

    /** The group an applicant chooses their identity document in: the first "any one" group. */
    private function identityGroup(KycBatch $batch): ?KycBatchGroup
    {
        return $batch->groups()
            ->where('completion_rule', KycCompletionRule::Any->value)
            ->orderBy('sort_order')
            ->first();
    }

    /** Which document a requirement is, by its name, whatever staff spelled. */
    public static function documentOf(string $name): ?string
    {
        $name = self::normalise($name);

        return match (true) {
            str_contains($name, 'trade licence') || str_contains($name, 'business licence') => IdentityDocuments::TRADE_LICENCE,
            preg_match('/\btin\b/', $name) === 1 => IdentityDocuments::TIN,
            preg_match('/\bbin\b/', $name) === 1 => IdentityDocuments::BIN,
            str_contains($name, 'passport') => IdentityDocuments::PASSPORT,
            str_contains($name, 'driving') => IdentityDocuments::DRIVING_LICENCE,
            str_contains($name, 'national') || preg_match('/\bnid\b/', $name) === 1 => IdentityDocuments::NATIONAL_ID,
            default => null,
        };
    }

    /** A label to compare: lower case, "license" read as "licence", spaces tidied. */
    private static function normalise(string $label): string
    {
        return (string) preg_replace('/\s+/', ' ', str_replace('license', 'licence', mb_strtolower(trim($label))));
    }
}
