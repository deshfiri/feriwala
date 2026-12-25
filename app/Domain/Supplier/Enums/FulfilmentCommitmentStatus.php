<?php

namespace App\Domain\Supplier\Enums;

use App\Domain\Supplier\Actions\RecordSupplierFulfilmentCommitment;
use App\Support\StateMachine\TransitionableState;
use App\Support\Status\HasTranslatedLabel;

/**
 * A vendor's purchase request from Banij for one order line, and how far it
 * has come (D131, release 2; first built for on_demand and pre_order offers).
 *
 * Allocated lines wait for the vendor to accept (Confirmed) or reject; an
 * accepted one is prepared, made ready for pickup, handed over to Banij's
 * collection team, checked by Banij (Under verification) and approved or
 * rejected, then completed once the vendor is paid. Only Awaiting
 * acceptance, Accepted and Preparing hold an offer's fulfilment capacity
 * ({@see holdsCapacity()}); {@see RecordSupplierFulfilmentCommitment} counts
 * those.
 */
enum FulfilmentCommitmentStatus: string implements TransitionableState
{
    use HasTranslatedLabel;

    /** Given to the vendor; waiting for it to accept or reject. */
    case AwaitingConfirmation = 'awaiting_confirmation';

    /** The vendor accepted it. */
    case Confirmed = 'confirmed';

    /** Being prepared. */
    case Preparing = 'preparing';

    /** Ready for Banij's collection team to pick up. */
    case Ready = 'ready';

    /** The vendor says it handed the goods to Banij. */
    case HandedOver = 'handed_over';

    /** Banij collected it and is checking quantity and condition. */
    case UnderVerification = 'under_verification';

    /** Banij approved what it received, in full or in part. */
    case Approved = 'approved';

    /** Banij approved none of it. */
    case Rejected = 'rejected';

    /** Approved and paid for; nothing left to do. */
    case Completed = 'completed';

    /** The vendor could not supply it after all. */
    case Failed = 'failed';

    /** Withdrawn: rejected, reallocated or the order cancelled. */
    case Cancelled = 'cancelled';

    /**
     * @return array<int, self>
     */
    public function transitionsTo(): array
    {
        return match ($this) {
            self::AwaitingConfirmation => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Preparing, self::Ready, self::Failed, self::Cancelled],
            self::Preparing => [self::Ready, self::Failed, self::Cancelled],
            // Collected straight from Ready when the vendor did not press "handed over".
            self::Ready => [self::HandedOver, self::UnderVerification, self::Failed, self::Cancelled],
            self::HandedOver => [self::UnderVerification],
            self::UnderVerification => [self::Approved, self::Rejected],
            self::Approved => [self::Completed],
            self::Rejected, self::Completed, self::Failed, self::Cancelled => [],
        };
    }

    public function isTerminal(): bool
    {
        return $this->transitionsTo() === [];
    }

    /** Still taking an offer's fulfilment capacity: not yet ready to leave the vendor. */
    public function holdsCapacity(): bool
    {
        return in_array($this, [self::AwaitingConfirmation, self::Confirmed, self::Preparing], true);
    }

    /** The goods have left the vendor for Banij. */
    public function isHandedOver(): bool
    {
        return in_array($this, [self::HandedOver, self::UnderVerification, self::Approved, self::Rejected, self::Completed], true);
    }

    protected static function statusLabelGroup(): string
    {
        return 'supplier_fulfilment_commitment';
    }

    public function tone(): string
    {
        return match ($this) {
            self::AwaitingConfirmation => 'warning',
            self::Confirmed, self::Preparing, self::HandedOver, self::UnderVerification => 'info',
            self::Ready, self::Approved, self::Completed => 'success',
            self::Failed, self::Rejected => 'danger',
            self::Cancelled => 'neutral',
        };
    }
}
