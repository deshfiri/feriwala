<?php

namespace App\Domain\Kyc\Actions;

use App\Domain\Kyc\Batch\KycEvidenceItem;
use App\Domain\Kyc\Batch\KycRoundDefinition;
use App\Domain\Kyc\Batch\PartnerKycRound;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Enums\KycValueFormat;
use App\Domain\Kyc\KycDocumentStore;
use App\Domain\Kyc\KycExpirySettings;
use App\Domain\Kyc\Models\KycSubmission;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Once a passport, driving licence or trade licence a partner was verified
 * with reaches the expiry date they gave, Banij asks them to verify that
 * section again, Identity or Business (Project Owner, 2026-12-23; D111).
 *
 * Run every morning. Only what Settings → KYC covers, and only a document
 * that expired after it was approved: one staff approved knowing it had
 * expired is not asked for again and again. The request is the one staff
 * send by hand ({@see RequestKycUpdate}): the partner is told, keeps
 * trading, and has the usual time to answer.
 */
final class AskForExpiredDocuments
{
    public function __construct(
        private readonly KycExpirySettings $settings,
        private readonly RequestKycUpdate $request,
        private readonly KycDocumentStore $store,
    ) {}

    /**
     * @return int how many partners were asked
     */
    public function handle(?CarbonImmutable $today = null): int
    {
        if (! $this->settings->asksAgain() || $this->settings->documents() === []) {
            return 0;
        }

        $today = ($today ?? CarbonImmutable::now())->startOfDay();
        $asked = 0;

        $approved = KycSubmission::query()
            ->where('status', KycStatus::Approved->value)
            ->whereNotNull('kyc_batch_version_id')
            ->with('businessAccount.owner')
            ->orderBy('id');

        foreach ($approved->cursor() as $submission) {
            $account = $submission->businessAccount;

            // Only the partner's newest round: one already asked again has a newer one.
            if ($account === null || $account->kycSubmissions()->max('id') !== $submission->id) {
                continue;
            }

            $expired = $this->expired($submission, $today);

            if ($expired === []) {
                continue;
            }

            $locale = $account->owner?->locale ?? config('app.locale');
            $lines = array_map(
                fn (array $one) => __('kyc.expiry.line', ['document' => $one['name'], 'date' => $one['date']->translatedFormat('j M Y')], $locale),
                $expired,
            );

            try {
                $this->request->handle(
                    $account,
                    null,
                    reason: 'Expired: '.implode('; ', array_map(fn (array $one) => $one['name'].' on '.$one['date']->toDateString(), $expired)),
                    instructions: implode("\n", [...$lines, __('kyc.expiry.instructions', [], $locale)]),
                    items: array_values(array_unique(array_map(fn (array $one) => 'group:'.$one['group'], $expired))),
                );
                $asked++;
            } catch (Throwable $refused) {
                report($refused);
            }
        }

        return $asked;
    }

    /**
     * The covered documents in this round whose expiry date has passed since
     * it was approved.
     *
     * @return list<array{name: string, group: string, date: CarbonImmutable}>
     */
    private function expired(KycSubmission $submission, CarbonImmutable $today): array
    {
        $round = new PartnerKycRound($submission, $this->store);
        $definition = $round->definition();

        if ($definition === null) {
            return [];
        }

        $approvedOn = CarbonImmutable::parse($submission->reviewed_at ?? $submission->updated_at)->startOfDay();
        $evidence = $round->evidence();
        $expired = [];

        foreach ($definition->groups() as $group) {
            foreach ($group['requirements'] as $requirement) {
                $document = AlignIdentityDocuments::documentOf((string) $requirement['name']);

                if ($document === null || ! $this->settings->covers($document)) {
                    continue;
                }

                foreach ($requirement['slots'] as $slot) {
                    if (KycValueFormat::of($slot) !== KycValueFormat::Date || ! str_contains(mb_strtolower((string) $slot['label']), 'expiry')) {
                        continue;
                    }

                    $item = $evidence[KycEvidenceItem::keyFor($requirement['key'], $slot['key'])] ?? null;
                    $date = $item?->storedDate === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', $item->storedDate);

                    if ($date !== null && $date->lessThanOrEqualTo($today) && $date->greaterThan($approvedOn)) {
                        $expired[] = [
                            'name' => KycRoundDefinition::localized($requirement, 'name'),
                            'group' => (string) $group['key'],
                            'date' => $date,
                        ];
                    }
                }
            }
        }

        return $expired;
    }
}
