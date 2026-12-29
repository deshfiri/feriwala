<?php

namespace App\Domain\Supplier\Enums;

use App\Support\StateMachine\TransitionableState;
use App\Support\Status\HasTranslatedLabel;

/**
 * A Supplier's lifecycle (D25, P13-1).
 *
 * A wholly separate lifecycle from `AccountStatus` — this governs a Supplier
 * identity, never a Client/Partner `BusinessAccount`. Only an **approved**,
 * un-suspended Supplier may submit listing requests or reach the operational
 * Supplier screens; every server-side check asks this, never the navigation.
 */
enum SupplierStatus: string implements TransitionableState
{
    use HasTranslatedLabel;

    case Draft = 'draft';
    case VerificationPending = 'verification_pending';
    case KycPending = 'kyc_pending';
    case UnderReview = 'under_review';
    case CorrectionRequired = 'correction_required';

    /** Every KYC document is verified; the account waits for someone to activate it. */
    case AwaitingApproval = 'awaiting_approval';

    /** Shown as "Active": approved and operating. */
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Suspended = 'suspended';
    case Closed = 'closed';

    /**
     * @return array<int, self>
     */
    public function transitionsTo(): array
    {
        return match ($this) {
            self::Draft => [self::VerificationPending, self::Closed],
            self::VerificationPending => [self::KycPending, self::Closed],
            self::KycPending => [self::UnderReview, self::Closed],

            self::UnderReview => [
                self::AwaitingApproval, self::Approved, self::Rejected, self::CorrectionRequired, self::Closed,
            ],

            // KYC is verified; activation is a separate decision, by someone
            // who may approve Suppliers. It can still be sent back or refused.
            self::AwaitingApproval => [
                self::Approved, self::Rejected, self::CorrectionRequired, self::UnderReview, self::Closed,
            ],

            // Correction is not the end — the applicant resubmits into review.
            self::CorrectionRequired => [self::UnderReview, self::Rejected, self::Closed],

            // A decided rejection may still be reopened for a fresh round,
            // mirroring AccountStatus::KycRejected.
            self::Rejected => [self::CorrectionRequired, self::Closed],

            self::Approved => [self::Suspended, self::Closed],

            // Suspension is reversible, exactly as D22 makes it for accounts.
            self::Suspended => [self::Approved, self::Closed],

            // Only staff open one again, through ReopenSupplier (D148).
            self::Closed => [],
        };
    }

    public function isTerminal(): bool
    {
        return $this === self::Closed;
    }

    protected static function statusLabelGroup(): string
    {
        return 'supplier';
    }

    public function tone(): string
    {
        return match ($this) {
            self::Approved => 'success',
            self::Rejected, self::Suspended, self::Closed => 'danger',
            self::CorrectionRequired => 'warning',
            self::UnderReview, self::VerificationPending, self::KycPending, self::AwaitingApproval => 'info',
            default => 'neutral',
        };
    }

    /**
     * Whether this Supplier may submit listing requests or reach operational
     * Supplier screens (§18.4-equivalent gate). The one question every
     * server-side guard in this domain asks.
     */
    /** Under KYC review, or verified and waiting to be activated: either can still be decided. */
    public function awaitsDecision(): bool
    {
        return $this === self::UnderReview || $this === self::AwaitingApproval;
    }

    public function isOperational(): bool
    {
        return $this === self::Approved;
    }
}
