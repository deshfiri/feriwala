<?php

namespace App\Domain\Courier\Actions;

use App\Domain\Courier\CourierAccounts;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Exceptions\CourierBookingRefused;
use App\Domain\Courier\Exceptions\CourierProviderUnavailable;
use App\Domain\Courier\Models\CourierBookingAttempt;
use App\Domain\Order\Models\Order;
use App\Models\User;

/**
 * Books an order's parcel with the default courier (Settings → Couriers):
 * Steadfast through its own flow, Pathao, RedX and Carrybee through theirs.
 * The label is made as soon as the booking is recorded.
 */
class BookWithDefaultCourier
{
    public function __construct(
        protected CourierAccounts $accounts,
        protected BookSteadfastShipment $steadfast,
        protected BookCourierShipment $others,
    ) {}

    /**
     * @throws CourierBookingRefused before anything is sent
     * @throws CourierProviderUnavailable when the default courier is not ready
     */
    public function handle(Order $order, User $actor): CourierBookingAttempt
    {
        $courier = $this->accounts->defaultCourier();

        return $courier === CourierProviderCode::Steadfast
            ? $this->steadfast->handle($order, $actor)
            : $this->others->bookWith($courier, $order, $actor);
    }
}
