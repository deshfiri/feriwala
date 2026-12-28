<?php

namespace App\Domain\Order\Enums;

use App\Domain\Billing\Enums\PaymentStatus;

/**
 * Why an order nobody paid for was cancelled (§14, §17, §19.1, P4-10, P5-23).
 *
 * ERP wholesale and website orders alike. Each reason closes the order's payment
 * the same way, gives back the stock held for it, and says so on the order's
 * timeline in words written for the buyer.
 */
enum UnpaidOrderCancellation: string
{
    /** The gateway said the payment did not go through. */
    case PaymentFailed = 'payment_failed';

    /** The person backed out at the gateway. */
    case PaymentCancelled = 'payment_cancelled';

    /** The time to pay ran out. */
    case PaymentExpired = 'payment_expired';

    /** Somebody at the account cancelled it before paying. */
    case ByAccount = 'by_account';

    /** Platform staff cancelled it before it was paid. */
    case ByStaff = 'by_staff';

    /** The website's customer cancelled it before paying, through the storefront. */
    case ByStorefront = 'by_storefront';

    /** Nobody confirmed a cash-on-delivery order before its window closed. */
    case ConfirmationExpired = 'confirmation_expired';

    /** Somebody went to pay a wholesale order whose Platform fee has since changed (D140). */
    case PlatformFeeChanged = 'platform_fee_changed';

    /**
     * The status an open payment is closed with.
     */
    public function paymentStatus(): PaymentStatus
    {
        return $this === self::PaymentFailed ? PaymentStatus::Failed : PaymentStatus::Cancelled;
    }

    /**
     * Whether this is somebody's decision, or closed as somebody goes to pay it, rather
     * than the gateway's or the clock's.
     *
     * A person may not cancel an order whose payment the gateway is still
     * confirming: money on its way would arrive at an order that no longer wants it.
     */
    public function isByPerson(): bool
    {
        return in_array($this, [self::ByAccount, self::ByStaff, self::ByStorefront, self::PlatformFeeChanged], true);
    }

    public function source(): OrderStatusChangeSource
    {
        return match ($this) {
            self::PaymentFailed, self::PaymentCancelled => OrderStatusChangeSource::PaymentGateway,
            self::PaymentExpired, self::ConfirmationExpired => OrderStatusChangeSource::Scheduler,
            self::ByAccount => OrderStatusChangeSource::Account,
            self::ByStaff => OrderStatusChangeSource::Staff,
            self::ByStorefront => OrderStatusChangeSource::Storefront,
            self::PlatformFeeChanged => OrderStatusChangeSource::System,
        };
    }

    /** The reason kept on the order, for staff. */
    public function reason(): string
    {
        return match ($this) {
            self::PaymentFailed => 'The payment did not go through.',
            self::PaymentCancelled => 'The payment was cancelled at the gateway.',
            self::PaymentExpired => 'The time to pay ran out.',
            self::ConfirmationExpired => 'The time to confirm the order ran out.',
            self::ByAccount => 'Cancelled by the account before payment.',
            self::ByStaff => 'Cancelled by staff before payment.',
            self::ByStorefront => 'Cancelled by the customer on the website before payment.',
            self::PlatformFeeChanged => 'The Platform fee changed before it was paid.',
        };
    }

    /** The translation key of the note the buyer reads on the timeline. */
    public function publicNote(): string
    {
        return 'orders.notes.cancelled_'.$this->value;
    }
}
