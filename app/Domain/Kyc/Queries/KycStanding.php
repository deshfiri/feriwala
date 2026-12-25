<?php

namespace App\Domain\Kyc\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Models\KycBatch;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Supplier\Enums\SupplierKycStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Where a partner's or a vendor's KYC stands, said the same way for both on
 * their admin pages: the current round's status, the batch it follows, when it
 * was sent or is due, and the two ways onward — filling it in for them (Manage
 * KYC) and deciding it (the review). Read-only: looking never opens a round.
 */
class KycStanding
{
    /**
     * @return array{status: string|null, status_label: string, status_tone: string, batch: string|null, documents: int, submitted_at: string|null, reviewed_at: string|null, deadline_at: string|null, manage_url: string|null, review_url: string|null}
     */
    public function forPartner(BusinessAccount $account, User $viewer): array
    {
        $round = KycSubmission::query()
            ->where('business_account_id', $account->id)
            ->orderByDesc('round')
            ->withCount('documents')
            ->first();

        $gate = Gate::forUser($viewer);

        return [
            'status' => $round?->status->value,
            'status_label' => $round?->status->label() ?? __('kyc.standing.not_started'),
            'status_tone' => $round?->status->tone() ?? 'neutral',
            'batch' => $this->batchName($round?->kyc_batch_id),
            'documents' => (int) ($round->documents_count ?? 0),
            'submitted_at' => $round?->submitted_at?->toIso8601String(),
            'reviewed_at' => $round?->reviewed_at?->toIso8601String(),
            'deadline_at' => $round?->status->isEditable() ? $round->deadline_at?->toIso8601String() : null,
            'manage_url' => $gate->allows('uploadKycDocument', $account) ? route('admin.accounts.kyc.manage', $account->public_id) : null,
            'review_url' => $round !== null && ! $round->status->isEditable() && $gate->allows('view', $round)
                ? route('admin.kyc.show', $round->public_id)
                : null,
        ];
    }

    /**
     * @return array{status: string|null, status_label: string, status_tone: string, batch: string|null, documents: int, submitted_at: string|null, reviewed_at: string|null, deadline_at: string|null, manage_url: string|null, review_url: string|null}
     */
    public function forSupplier(Supplier $supplier, User $viewer): array
    {
        $round = $supplier->kycSubmissions()->withCount('documents')->first();

        return [
            'status' => $round?->status->value,
            'status_label' => $round?->status->label() ?? __('kyc.standing.not_started'),
            'status_tone' => $round === null ? 'neutral' : match ($round->status) {
                SupplierKycStatus::Draft => 'neutral',
                SupplierKycStatus::Submitted, SupplierKycStatus::UnderReview => 'info',
                SupplierKycStatus::CorrectionRequired => 'warning',
                SupplierKycStatus::Approved => 'success',
                SupplierKycStatus::Rejected => 'danger',
            },
            'batch' => $this->batchName($round?->kyc_batch_id),
            'documents' => (int) ($round->documents_count ?? 0),
            'submitted_at' => $round?->submitted_at?->toIso8601String(),
            'reviewed_at' => $round?->reviewed_at?->toIso8601String(),
            'deadline_at' => null,
            'manage_url' => Gate::forUser($viewer)->allows('uploadKycDocument', $supplier) ? route('admin.suppliers.kyc.manage', $supplier->public_id) : null,
            // Once the vendor has sent anything, the review page shows it, to
            // whoever may see a vendor's identity documents.
            'review_url' => $round !== null && $round->status !== SupplierKycStatus::Draft && Gate::forUser($viewer)->allows('view', $round)
                ? route('admin.suppliers.kyc.review', $supplier->public_id)
                : null,
        ];
    }

    protected function batchName(?int $batchId): ?string
    {
        return $batchId === null ? null : KycBatch::query()->whereKey($batchId)->value('name');
    }
}
