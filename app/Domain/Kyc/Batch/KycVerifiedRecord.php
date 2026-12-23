<?php

namespace App\Domain\Kyc\Batch;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\KycDocumentStore;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycSubmission;
use App\Domain\Supplier\SupplierKycDocumentStore;
use Carbon\CarbonImmutable;

/**
 * What an account has been verified with, section by section (D114).
 *
 * An account asked to verify one section again has a newer approved round
 * holding only that section. So no single round says what the account was
 * verified with. Each section is read from the newest approved round that
 * asked for it: the Identity a partner sent again last month, and the
 * Business they sent when they joined.
 *
 * @phpstan-type Section array{group: array<string, mixed>, evidence: array<string, KycEvidenceItem>, chosen: list<string>, approved_on: CarbonImmutable, identity: bool}
 */
final class KycVerifiedRecord
{
    public function __construct(
        private readonly KycDocumentStore $partnerStore,
        private readonly SupplierKycDocumentStore $supplierStore,
    ) {}

    /**
     * @return array<string, Section> by group key
     */
    public function forAccount(BusinessAccount $account): array
    {
        $rounds = KycSubmission::query()
            ->where('business_account_id', $account->id)
            ->where('status', KycStatus::Approved->value)
            ->whereNotNull('kyc_batch_version_id')
            ->orderByDesc('round')
            ->get();

        return $this->sections($rounds->map(fn (KycSubmission $round) => [
            new PartnerKycRound($round, $this->partnerStore),
            $round->reviewed_at ?? $round->updated_at,
        ])->values()->all());
    }

    /**
     * @return array<string, Section> by group key
     */
    public function forSupplier(Supplier $supplier): array
    {
        $rounds = SupplierKycSubmission::query()
            ->where('supplier_id', $supplier->id)
            ->where('status', SupplierKycStatus::Approved->value)
            ->whereNotNull('kyc_batch_version_id')
            ->orderByDesc('round')
            ->get();

        return $this->sections($rounds->map(fn (SupplierKycSubmission $round) => [
            new SupplierKycRound($round, $this->supplierStore),
            $round->reviewed_at ?? $round->updated_at,
        ])->values()->all());
    }

    /**
     * @param  array<int, array{0: KycRound, 1: mixed}>  $rounds  newest first, with when each was approved
     * @return array<string, Section>
     */
    private function sections(array $rounds): array
    {
        $sections = [];

        foreach ($rounds as [$round, $approvedAt]) {
            $definition = $round->definition();

            if ($definition === null) {
                continue;
            }

            $evidence = null;
            $identity = $definition->identityGroupKey();

            foreach ($definition->groups() as $group) {
                $key = (string) $group['key'];

                // A newer round already asked for this section.
                if (isset($sections[$key])) {
                    continue;
                }

                $evidence ??= $round->evidence();

                $sections[$key] = [
                    'group' => $group,
                    'evidence' => $evidence,
                    'chosen' => array_values(array_filter($round->selections()[$key] ?? [], 'is_string')),
                    'approved_on' => CarbonImmutable::parse($approvedAt ?? 'now')->startOfDay(),
                    'identity' => $identity === $key,
                ];
            }
        }

        return $sections;
    }
}
