<?php

namespace App\Domain\Kyc\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycSubmission;

/**
 * Banij is waiting on this business's verification: asked to verify again
 * (§7.2), or sent back to correct it.
 *
 * Said at the top of the dashboard with the way to it, rather than left under a
 * menu (Project Owner, 2026-12-17), and on the screen of a suspended account,
 * where sending it may be what the account is waiting for (D147).
 */
class OutstandingKycRequest
{
    /**
     * @return array{kind: string, deadline_at: string|null}|null
     */
    public function for(BusinessAccount $account): ?array
    {
        $latest = KycSubmission::query()
            ->where('business_account_id', $account->id)
            ->whereNull('cancelled_at')
            ->orderByDesc('round')
            ->first();

        if ($latest === null) {
            return null;
        }

        $kind = match (true) {
            $latest->status === KycStatus::ResubmissionRequired,
            $latest->status->isEditable() && $latest->purpose === KycRoundPurpose::Correction => 'sent_back',
            $latest->status->isEditable() && $latest->isReverification() => 'verify_again',
            default => null,
        };

        return $kind === null ? null : [
            'kind' => $kind,
            'deadline_at' => $latest->deadline_at?->toIso8601String(),
        ];
    }
}
