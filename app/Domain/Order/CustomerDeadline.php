<?php

namespace App\Domain\Order;

use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\ReservationWindows;
use App\Domain\Order\Enums\OrderStatus;
use Carbon\CarbonImmutable;

/**
 * Until when a customer may pay for or confirm an order that was stopped and goes
 * on: its cancellation taken back, or a hold let go (Project Owner, 2026-12-27). The
 * time it was given first ran on meanwhile, and on that it would be cancelled within
 * the minute.
 */
class CustomerDeadline
{
    public function __construct(
        protected ReservationWindows $windows,
    ) {}

    /**
     * To confirm it, as long as for a new order; to pay, at least what a Partner gives
     * a customer who is not at a checkout (D68), as this one is not. Never less than
     * what was left to them: a Partner may have given them a day. Null for an order
     * past that.
     *
     * @param  OrderStatus  $step  the step it goes on from
     * @param  CarbonImmutable|null  $atLeast  the end of what was left to them
     */
    public function from(OrderStatus $step, ?CarbonImmutable $atLeast): ?CarbonImmutable
    {
        $new = match ($step) {
            OrderStatus::CustomerVerificationPending => $this->windows->expiryFor(ReservationKind::CashOnDelivery),
            OrderStatus::PaymentPending => CarbonImmutable::now()->addMinutes(max(PartnerPaymentWindows::DEFAULT, $this->windows->onlineMinutes())),
            default => null,
        };

        return $new !== null && $atLeast?->greaterThan($new) === true ? $atLeast : $new;
    }
}
