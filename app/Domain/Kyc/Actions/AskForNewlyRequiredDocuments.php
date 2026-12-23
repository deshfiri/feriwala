<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Batch\KycCompletion;
use App\Domain\Kyc\Batch\KycEvidenceItem;
use App\Domain\Kyc\Batch\KycNewlyRequired;
use App\Domain\Kyc\Batch\KycRoundDefinition;
use App\Domain\Kyc\Batch\KycVerificationItems;
use App\Domain\Kyc\Batch\KycVerifiedRecord;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\KycExpirySettings;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycBatchVersion;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Supplier\Actions\RequestSupplierKycUpdate;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use Throwable;

/**
 * When a published version of a verification set makes a document or a
 * section required that the version before it did not, every account already
 * verified on that set without it is asked for it (Project Owner,
 * 2026-12-23; D114). Partners and Vendors alike.
 *
 * The account keeps trading while it answers (Project Owner, 2026-12-23):
 * this is the request staff send by hand, opened by Banij. An account that
 * already gave the document, even as an optional one, is not asked; nor is
 * one with a verification already open, which is answering something else.
 * Settings → KYC switches it off.
 */
final class AskForNewlyRequiredDocuments
{
    public const ASKED_BY = 'Newly required document';

    public function __construct(
        private readonly KycExpirySettings $settings,
        private readonly KycCompletion $completion,
        private readonly KycVerifiedRecord $record,
        private readonly RequestKycUpdate $request,
        private readonly RequestSupplierKycUpdate $requestSupplier,
    ) {}

    /**
     * @return int how many accounts were asked
     */
    public function handle(KycBatchVersion $version): int
    {
        if (! $this->settings->asksForNewlyRequired()) {
            return 0;
        }

        $batch = $version->batch;
        $previous = KycBatchVersion::query()
            ->where('kyc_batch_id', $version->kyc_batch_id)
            ->where('version', '<', $version->version)
            ->orderByDesc('version')
            ->first();

        if (! $batch instanceof KycBatch || $previous === null) {
            return 0;
        }

        $definition = KycRoundDefinition::fromVersion($version);
        $added = KycNewlyRequired::between(KycRoundDefinition::fromVersion($previous), $definition);

        if ($added->isEmpty()) {
            return 0;
        }

        return $batch->audience === KycAudience::Supplier
            ? $this->suppliers($batch, $definition, $added)
            : $this->partners($batch, $definition, $added);
    }

    private function partners(KycBatch $batch, KycRoundDefinition $definition, KycNewlyRequired $added): int
    {
        $asked = 0;

        // Each partner whose newest round is an approved one on this set.
        $latest = KycSubmission::query()
            ->where('kyc_batch_id', $batch->id)
            ->where('status', KycStatus::Approved->value)
            ->whereNotExists(fn ($newer) => $newer->from('kyc_submissions as newer')
                ->whereColumn('newer.business_account_id', 'kyc_submissions.business_account_id')
                ->whereColumn('newer.round', '>', 'kyc_submissions.round'))
            ->with('businessAccount.owner')
            ->orderBy('id');

        foreach ($latest->cursor() as $submission) {
            $account = $submission->businessAccount;

            if (! $account instanceof BusinessAccount) {
                continue;
            }

            [$items, $names] = $this->missing($definition, $added, $this->record->forAccount($account));

            if ($items === []) {
                continue;
            }

            $locale = $account->owner->locale ?? config('app.locale');

            try {
                $this->request->handle(
                    $account,
                    null,
                    reason: 'Now required: '.implode('; ', $names),
                    instructions: $this->instructions($names, $locale),
                    batch: $batch,
                    items: $items,
                    askedBy: self::ASKED_BY,
                );
                $asked++;
            } catch (Throwable $refused) {
                report($refused);
            }
        }

        return $asked;
    }

    private function suppliers(KycBatch $batch, KycRoundDefinition $definition, KycNewlyRequired $added): int
    {
        $asked = 0;

        $latest = SupplierKycSubmission::query()
            ->where('kyc_batch_id', $batch->id)
            ->where('status', SupplierKycStatus::Approved->value)
            ->whereNotExists(fn ($newer) => $newer->from('supplier_kyc_submissions as newer')
                ->whereColumn('newer.supplier_id', 'supplier_kyc_submissions.supplier_id')
                ->whereColumn('newer.round', '>', 'supplier_kyc_submissions.round'))
            ->whereHas('supplier', fn ($supplier) => $supplier->where('status', SupplierStatus::Approved->value))
            ->with('supplier')
            ->orderBy('id');

        foreach ($latest->cursor() as $submission) {
            $supplier = $submission->supplier;

            [$items, $names] = $this->missing($definition, $added, $this->record->forSupplier($supplier));

            if ($items === []) {
                continue;
            }

            try {
                $this->requestSupplier->handle(
                    $supplier,
                    reason: 'Now required: '.implode('; ', $names),
                    instructions: $this->instructions($names, $supplier->locale ?? config('app.locale')),
                    items: $items,
                    batch: $batch,
                    askedBy: self::ASKED_BY,
                );
                $asked++;
            } catch (Throwable $refused) {
                report($refused);
            }
        }

        return $asked;
    }

    /**
     * What the account was verified without, of what is now required: the
     * items to ask for, and the names to tell them.
     *
     * @param  array<string, array{group: array<string, mixed>, evidence: array<string, KycEvidenceItem>, chosen: list<string>, identity: bool}>  $sections
     * @return array{0: list<string>, 1: list<string>}
     */
    private function missing(KycRoundDefinition $definition, KycNewlyRequired $added, array $sections): array
    {
        $items = [];
        $names = [];

        foreach ($added->groups as $key => $documents) {
            $group = $definition->group($key);

            if ($group === null) {
                continue;
            }

            $evidence = $sections[$key]['evidence'] ?? [];

            if ($documents === null) {
                // The whole section: does what they gave for it, if anything, do?
                if (! $this->completion->satisfies($group, $evidence, $sections[$key]['chosen'] ?? [])) {
                    $owed = array_values(array_map(
                        fn (array $requirement) => (string) $requirement['key'],
                        array_filter($group['requirements'], fn (array $requirement) => $group['rule'] !== 'all' || $requirement['required']),
                    ));
                    $items = [...$items, ...KycVerificationItems::keysFor($group, $owed)];
                    $names[] = KycRoundDefinition::localized($group, 'name');
                }

                continue;
            }

            foreach ($group['requirements'] as $requirement) {
                if (in_array($requirement['key'], $documents, true) && ! $this->completion->requirement($requirement, $evidence)['complete']) {
                    $items = [...$items, ...KycVerificationItems::keysFor($group, [(string) $requirement['key']])];
                    $names[] = KycRoundDefinition::localized($requirement, 'name');
                }
            }
        }

        if ($added->selfie && ! $this->hasSelfie($sections)) {
            $identity = $definition->identityGroupKey();
            $group = $identity === null ? null : $definition->group($identity);

            $items = [...$items, ...($group === null ? [KycVerificationItems::selfieKey()] : KycVerificationItems::keysFor($group))];
            $names[] = __('kyc.batch.selfie_label');
        }

        return [array_values(array_unique($items)), array_values(array_unique($names))];
    }

    /**
     * @param  array<string, array{evidence: array<string, KycEvidenceItem>, identity: bool}>  $sections
     */
    private function hasSelfie(array $sections): bool
    {
        $key = KycEvidenceItem::keyFor(KycRoundDefinition::SELFIE_REQUIREMENT, KycRoundDefinition::SELFIE_SLOT);

        foreach ($sections as $section) {
            $selfie = $section['evidence'][$key] ?? null;

            if ($section['identity'] && $selfie !== null && ! $selfie->isRejected()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $names
     */
    private function instructions(array $names, string $locale): string
    {
        $lines = array_map(fn (string $name) => __('kyc.reverify.line', ['document' => $name], $locale), $names);

        return implode("\n", [...$lines, __('kyc.reverify.instructions', [], $locale)]);
    }
}
