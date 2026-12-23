<?php

namespace App\Domain\Kyc\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Actions\CaptureRoundRequirements;
use App\Domain\Kyc\Batch\AssignKycBatch;
use App\Domain\Kyc\Batch\KycRoundDefinition;
use App\Domain\Kyc\Batch\KycVerificationItems;
use App\Domain\Kyc\Enums\KycAudience;
use App\Domain\Kyc\Enums\KycConsequence;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Supplier\Actions\RequestSupplierKycUpdate;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * What "ask this partner to verify again" offers staff (§7.2), on the
 * account's page and on Manage KYC alike, so the two never differ.
 *
 * The batches the request may be made on — the default, or any that reaches the
 * account for those allowed to choose (D30) — each with the verifications it
 * can ask for again: identity as one, each business document on its own
 * (Project Owner, 2026-12-17). And what the request may cost the business
 * while it is open (§7.4).
 */
final class KycUpdateRequestOptions
{
    public function __construct(
        private readonly CaptureRoundRequirements $requirements,
        private readonly AssignKycBatch $batches,
        private readonly KycVerificationItems $items,
    ) {}

    /**
     * @return array{
     *     batches: list<array{id: string, name: string, is_default: bool, items: list<array{key: string, name: string, detail: string|null}>}>,
     *     can_choose_batch: bool,
     *     consequences: list<array{value: string, label: string, applies_before_deadline: bool}>,
     * }
     */
    public function forAccount(BusinessAccount $account, User $viewer): array
    {
        $package = $this->requirements->packageIdForAccount($account);
        $country = $account->owner?->country;
        $canChoose = Gate::forUser($viewer)->allows('assign', KycBatch::class);

        // Choosing the batch is its own permission: without it, the default.
        $batches = $canChoose
            ? KycBatch::query()
                ->forAccounts()
                ->available()
                ->with('scopes')
                ->orderBy('sort_order')
                ->get()
                ->filter(fn (KycBatch $batch) => $batch->appliesTo($package, $country, $batch->scopes))
                ->all()
            : array_filter([$this->batches->defaultFor(KycAudience::Account, $package, $country)]);

        $rows = [];

        foreach ($batches as $batch) {
            // Read off what the partner would be given: its latest published version.
            $version = $batch->latestVersion();

            if ($version === null) {
                continue;
            }

            $rows[] = [
                'id' => $batch->public_id,
                'name' => $batch->name,
                'is_default' => (bool) $batch->is_default,
                'items' => $this->items->forDefinition(KycRoundDefinition::fromVersion($version)),
            ];
        }

        // The default first: it is what "no choice" means.
        usort($rows, fn (array $a, array $b) => (int) $b['is_default'] <=> (int) $a['is_default']);

        return [
            'batches' => $rows,
            'can_choose_batch' => $canChoose,

            /*
             * Sent from the enum rather than hard-coded in React, so a
             * consequence added or withdrawn here cannot leave the dialog
             * offering one the server refuses. "Warning only" stores as
             * nothing, which is exactly what it means.
             */
            'consequences' => array_map(
                fn (KycConsequence $consequence) => [
                    'value' => $consequence->value,
                    'label' => $consequence->label(),
                    'applies_before_deadline' => $consequence->appliesBeforeDeadline(),
                ],
                KycConsequence::cases(),
            ),
        ];
    }

    /**
     * The same for a Vendor (D114): the sets meant for Vendors, and what an
     * open request can cost a Vendor (no new listings, no new withdrawals,
     * suspended after the deadline).
     *
     * @return array{batches: list<array<string, mixed>>, can_choose_batch: bool, consequences: list<array{value: string, label: string, applies_before_deadline: bool}>}
     */
    public function forSupplier(Supplier $supplier, User $viewer): array
    {
        $canChoose = Gate::forUser($viewer)->allows('assign', KycBatch::class);
        $own = $this->batches->scopedForSupplier($supplier->business_type, $supplier->country_code)
            ?? $this->batches->defaultFor(KycAudience::Supplier);

        $batches = $canChoose
            ? KycBatch::query()->forSuppliers()->available()->orderBy('sort_order')->get()->all()
            : array_filter([$own]);

        $rows = [];

        foreach ($batches as $batch) {
            $version = $batch->latestVersion();

            if ($version === null) {
                continue;
            }

            $rows[] = [
                'id' => $batch->public_id,
                'name' => $batch->name,
                'is_default' => $own !== null && $batch->is($own),
                'items' => $this->items->forDefinition(KycRoundDefinition::fromVersion($version)),
            ];
        }

        usort($rows, fn (array $a, array $b) => (int) $b['is_default'] <=> (int) $a['is_default']);

        return [
            'batches' => $rows,
            'can_choose_batch' => $canChoose,
            'consequences' => array_map(
                fn (KycConsequence $consequence) => [
                    'value' => $consequence->value,
                    // A Vendor publishes product listings, not a website.
                    'label' => $consequence === KycConsequence::BlockPublishing
                        ? __('supplier.reverification.block_listings')
                        : $consequence->label(),
                    'applies_before_deadline' => $consequence->appliesBeforeDeadline(),
                ],
                RequestSupplierKycUpdate::CONSEQUENCES,
            ),
        ];
    }
}
