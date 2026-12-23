<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Batch\KycEvidenceItem;
use App\Domain\Kyc\Batch\KycRoundDefinition;
use App\Domain\Kyc\Batch\KycVerificationItems;
use App\Domain\Kyc\Batch\KycVerifiedRecord;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Enums\KycValueFormat;
use App\Domain\Kyc\KycExpirySettings;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Supplier\Actions\RequestSupplierKycUpdate;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Once a passport, driving licence or trade licence an account was verified
 * with reaches the expiry date they gave, Banij asks them to verify that
 * section again, Identity or Business (Project Owner, 2026-12-23): partners
 * since D111, Vendors since D114.
 *
 * Run every morning. Only what Settings → KYC covers, and only a document
 * that expired after it was approved: one staff approved knowing it had
 * expired is not asked for again and again. Each section is read from the
 * round that last verified it ({@see KycVerifiedRecord}), so a trade licence
 * sent when the account joined is still watched after Identity was sent
 * again. The account keeps trading while it answers.
 */
final class AskForExpiredDocuments
{
    public function __construct(
        private readonly KycExpirySettings $settings,
        private readonly RequestKycUpdate $request,
        private readonly RequestSupplierKycUpdate $requestSupplier,
        private readonly KycVerifiedRecord $record,
    ) {}

    /**
     * @return int how many accounts were asked, partners and Vendors
     */
    public function handle(?CarbonImmutable $today = null): int
    {
        if (! $this->settings->asksAgain() || $this->settings->documents() === []) {
            return 0;
        }

        $today = ($today ?? CarbonImmutable::now())->startOfDay();

        return $this->partners($today) + $this->suppliers($today);
    }

    private function partners(CarbonImmutable $today): int
    {
        $asked = 0;

        // One row per partner: the newest round, when it is approved. One with
        // a newer round open was already asked, or is being verified.
        $latest = KycSubmission::query()
            ->where('status', KycStatus::Approved->value)
            ->whereNotNull('kyc_batch_version_id')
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

            $expired = $this->expired($this->record->forAccount($account), $today);

            if ($expired === []) {
                continue;
            }

            $locale = $account->owner->locale ?? config('app.locale');

            try {
                $this->request->handle(
                    $account,
                    null,
                    reason: $this->reason($expired),
                    instructions: $this->instructions($expired, $locale),
                    batch: $this->batchOf($submission->kyc_batch_id),
                    items: $this->items($expired),
                );
                $asked++;
            } catch (Throwable $refused) {
                report($refused);
            }
        }

        return $asked;
    }

    private function suppliers(CarbonImmutable $today): int
    {
        $asked = 0;

        $latest = SupplierKycSubmission::query()
            ->where('status', SupplierKycStatus::Approved->value)
            ->whereNotNull('kyc_batch_version_id')
            ->whereNotExists(fn ($newer) => $newer->from('supplier_kyc_submissions as newer')
                ->whereColumn('newer.supplier_id', 'supplier_kyc_submissions.supplier_id')
                ->whereColumn('newer.round', '>', 'supplier_kyc_submissions.round'))
            ->whereHas('supplier', fn ($supplier) => $supplier->where('status', SupplierStatus::Approved->value))
            ->with('supplier')
            ->orderBy('id');

        foreach ($latest->cursor() as $submission) {
            $supplier = $submission->supplier;
            $expired = $this->expired($this->record->forSupplier($supplier), $today);

            if ($expired === []) {
                continue;
            }

            try {
                $this->requestSupplier->handle(
                    $supplier,
                    reason: $this->reason($expired),
                    instructions: $this->instructions($expired, $supplier->locale ?? config('app.locale')),
                    items: $this->items($expired),
                    batch: $this->batchOf($submission->kyc_batch_id),
                );
                $asked++;
            } catch (Throwable $refused) {
                report($refused);
            }
        }

        return $asked;
    }

    /**
     * The covered documents whose expiry date has passed since the section
     * holding them was approved.
     *
     * @param  array<string, array{group: array<string, mixed>, evidence: array<string, KycEvidenceItem>, chosen: list<string>, approved_on: CarbonImmutable, identity: bool}>  $sections
     * @return list<array{name: string, group: array<string, mixed>, requirement: string, date: CarbonImmutable}>
     */
    private function expired(array $sections, CarbonImmutable $today): array
    {
        $expired = [];

        foreach ($sections as $section) {
            foreach ($section['group']['requirements'] as $requirement) {
                $document = AlignIdentityDocuments::documentOf((string) $requirement['name']);

                if ($document === null || ! $this->settings->covers($document)) {
                    continue;
                }

                foreach ($requirement['slots'] as $slot) {
                    if (KycValueFormat::of($slot) !== KycValueFormat::Date || ! str_contains(mb_strtolower((string) $slot['label']), 'expiry')) {
                        continue;
                    }

                    $item = $section['evidence'][KycEvidenceItem::keyFor($requirement['key'], $slot['key'])] ?? null;
                    $date = $item?->storedDate === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $item->storedDate);

                    if ($date instanceof CarbonImmutable && $date->lessThanOrEqualTo($today) && $date->greaterThan($section['approved_on'])) {
                        $expired[] = [
                            'name' => KycRoundDefinition::localized($requirement, 'name'),
                            'group' => $section['group'],
                            'requirement' => (string) $requirement['key'],
                            'date' => $date,
                        ];
                    }
                }
            }
        }

        return $expired;
    }

    /**
     * What to ask for again: the whole section where one document is chosen
     * from it (Identity), else the expired document itself.
     *
     * @param  list<array{name: string, group: array<string, mixed>, requirement: string, date: CarbonImmutable}>  $expired
     * @return list<string>
     */
    private function items(array $expired): array
    {
        $items = [];

        foreach ($expired as $one) {
            $items = [...$items, ...KycVerificationItems::keysFor($one['group'], [$one['requirement']])];
        }

        return array_values(array_unique($items));
    }

    /**
     * @param  list<array{name: string, group: array<string, mixed>, requirement: string, date: CarbonImmutable}>  $expired
     */
    private function reason(array $expired): string
    {
        return 'Expired: '.implode('; ', array_map(fn (array $one) => $one['name'].' on '.$one['date']->toDateString(), $expired));
    }

    /**
     * @param  list<array{name: string, group: array<string, mixed>, requirement: string, date: CarbonImmutable}>  $expired
     */
    private function instructions(array $expired, string $locale): string
    {
        $lines = array_map(
            fn (array $one) => __('kyc.expiry.line', ['document' => $one['name'], 'date' => $one['date']->translatedFormat('j M Y')], $locale),
            $expired,
        );

        return implode("\n", [...$lines, __('kyc.expiry.instructions', [], $locale)]);
    }

    /** The batch the account was verified on, while it can still be used. */
    private function batchOf(?int $batchId): ?KycBatch
    {
        $batch = $batchId === null ? null : KycBatch::query()->find($batchId);

        return $batch !== null && $batch->is_active ? $batch : null;
    }
}
