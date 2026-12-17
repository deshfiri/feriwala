<?php

namespace App\Domain\Courier\Actions;

use App\Domain\Courier\Enums\CourierBookingStatus;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Enums\ShipmentStatusChangeSource;
use App\Domain\Courier\Exceptions\CourierHoldsParcel;
use App\Domain\Courier\Models\CourierBookingAttempt;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\OrderRevisionEligibility;
use App\Integrations\Courier\Steadfast\SteadfastException;
use App\Integrations\Courier\Steadfast\SteadfastStatus;
use App\Integrations\Courier\Webhooks\CourierStatusMap;
use App\Models\User;
use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * First the parcel, then the order (Project Owner, 2026-12-17): nothing is
 * cancelled while a courier holds the order's parcel, which could still be
 * delivered, and its cash collected, after the money and the stock went back.
 *
 * No courier Banij books with takes a cancellation through its API, so staff
 * cancel the parcel in the courier's own panel. Banij then:
 *
 *   - **asks the courier** what has become of it, where the courier can be asked
 *     (Steadfast). Cancelled there, the order can be cancelled with nothing to
 *     confirm;
 *   - otherwise **takes the word of the person cancelling**, who says they have
 *     cancelled it there. It is written on the parcel as theirs, with the reason.
 *
 * The parcel and the order end together or not at all: refused for any other
 * reason, the parcel is left as it was.
 */
class EndCourierBooking
{
    /** A booking the courier has not answered by now is not on its way any more. */
    private const ANSWER_MINUTES = 10;

    /** Where a parcel still only waits to be collected. */
    private const NOT_COLLECTED = [OrderCourierStatus::Unassigned, OrderCourierStatus::Assigned, OrderCourierStatus::PickupRequested];

    public function __construct(
        protected SynchroniseSteadfastShipment $steadfast,
        protected RecordManualCourierStatusUpdate $record,
        protected MarkSteadfastBookingNotBooked $notBooked,
        protected DatabaseManager $database,
    ) {}

    /**
     * Run `$cancel` with no courier holding the order's parcel, or not at all.
     *
     * @template T
     *
     * @param  Closure(): T  $cancel
     * @param  bool  $confirmed  the person says they cancelled the parcel with the courier
     * @return T
     *
     * @throws CourierHoldsParcel
     */
    public function before(Order $order, User $actor, string $reason, bool $confirmed, Closure $cancel): mixed
    {
        if (OrderRevisionEligibility::hasLiveCourierBooking($order)) {
            $this->askCourier($order);
        }

        return $this->database->transaction(function () use ($order, $actor, $reason, $confirmed, $cancel) {
            $this->end($order, $actor, $reason, $confirmed);

            return $cancel();
        });
    }

    /** The courier's own answer, brought up to date first. It may not answer: then staff say. */
    protected function askCourier(Order $order): void
    {
        foreach ($this->parcels($order)->get() as $shipment) {
            if ($shipment->courierProvider->code !== CourierProviderCode::Steadfast) {
                continue;
            }

            try {
                $this->steadfast->handle($shipment);
            } catch (SteadfastException) {
                // Kept on the parcel by the check itself.
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * The parcels are locked before the order, as the courier's own messages do,
     * so neither waits for the other.
     *
     * @throws CourierHoldsParcel
     */
    protected function end(Order $order, User $actor, string $reason, bool $confirmed): void
    {
        $left = OrderRevisionEligibility::everHandedOver($order);

        foreach ($this->parcels($order)->lockForUpdate()->get() as $shipment) {
            $byHand = $shipment->courierProvider->code === CourierProviderCode::Manual;
            $courier = $byHand ? __('courier.parcel.the_courier') : $shipment->courierProvider->code->label();

            if ($left || ! in_array($shipment->status, self::NOT_COLLECTED, true) || $this->courierSaysItLeft($shipment)) {
                throw new CourierHoldsParcel(__('courier.parcel.already_left', ['courier' => $courier]));
            }

            if (! $confirmed) {
                throw new CourierHoldsParcel(__($byHand ? 'courier.parcel.cancel_first_by_hand' : 'courier.parcel.cancel_first', ['courier' => $courier]));
            }

            $this->record->handle($shipment, OrderCourierStatus::Cancelled, $actor, __('courier.parcel.cancelled_by_staff', ['reason' => $reason]), ShipmentStatusChangeSource::Staff);
        }

        foreach (OrderRevisionEligibility::unsettledBookings($order)->lockForUpdate()->orderBy('id')->get() as $attempt) {
            /** @var CourierBookingAttempt $attempt */
            if ($attempt->status === CourierBookingStatus::Pending) {
                if ($attempt->started_at->isAfter(now()->subMinutes(self::ANSWER_MINUTES))) {
                    throw new CourierHoldsParcel(__('courier.parcel.being_booked'));
                }

                $attempt->forceFill(['status' => CourierBookingStatus::Uncertain])->save();
            }

            if (! $confirmed) {
                throw new CourierHoldsParcel(__('courier.parcel.check_first'));
            }

            $this->notBooked->handle($attempt, $actor, $reason);
        }
    }

    /**
     * The courier's last word is that it has collected the parcel, or delivered it,
     * though Banij's own steps were not taken that far yet. Nobody's word undoes that.
     */
    protected function courierSaysItLeft(Shipment $shipment): bool
    {
        $raw = (string) $shipment->provider_status;
        $courier = $shipment->courierProvider->code;

        if ($courier === CourierProviderCode::Steadfast) {
            return in_array(SteadfastStatus::fromRaw($raw), [
                SteadfastStatus::Delivered, SteadfastStatus::DeliveredApprovalPending,
                SteadfastStatus::PartialDelivered, SteadfastStatus::PartialDeliveredApprovalPending,
            ], true);
        }

        $means = $raw === '' ? null : CourierStatusMap::meaning($courier, $raw)?->target;

        return $means !== null && $means !== OrderCourierStatus::Cancelled && ! in_array($means, self::NOT_COLLECTED, true);
    }

    /** @return Builder<Shipment> */
    protected function parcels(Order $order): Builder
    {
        return Shipment::query()
            ->with('courierProvider')
            ->where('order_id', $order->id)
            ->where('status', '<>', OrderCourierStatus::Cancelled->value)
            ->orderBy('id');
    }
}
