<?php

namespace App\Domain\Supplier\Queries;

use App\Domain\Kyc\Enums\KycConsequence;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\KycRestrictions;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierKycSubmission;

/**
 * What an open "verify again" round costs a Vendor while it is open, as
 * {@see KycRestrictions} answers for a Partner (§7.4, D114).
 * Only new activity is blocked: nothing in flight is touched.
 */
class SupplierKycRestrictions
{
    /** No new product listing requests. */
    public function blocksListings(Supplier $supplier): bool
    {
        return $this->openCase($supplier)?->imposes(KycConsequence::BlockPublishing) ?? false;
    }

    /** No new withdrawal requests. */
    public function blocksWithdrawals(Supplier $supplier): bool
    {
        return $this->openCase($supplier)?->imposes(KycConsequence::BlockWithdrawals) ?? false;
    }

    /** The Vendor's newest round, when it is an open "verify again". */
    public function openCase(Supplier $supplier): ?SupplierKycSubmission
    {
        $latest = SupplierKycSubmission::query()
            ->where('supplier_id', $supplier->id)
            ->orderByDesc('round')
            ->first();

        return $latest !== null && $latest->purpose === KycRoundPurpose::Reverification && $latest->isOpen()
            ? $latest
            : null;
    }
}
