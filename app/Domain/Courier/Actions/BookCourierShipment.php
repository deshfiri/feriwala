<?php

namespace App\Domain\Courier\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Courier\CourierAccounts;
use App\Domain\Courier\Enums\CourierBookingStatus;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Exceptions\CourierBookingRefused;
use App\Domain\Courier\Exceptions\CourierProviderUnavailable;
use App\Domain\Courier\Models\CourierBookingAttempt;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Queries\ParcelOrderBuilder;
use App\Domain\Courier\Queries\ResolveShipmentWarehouse;
use App\Domain\Courier\Queries\SteadfastOrderRequestBuilder;
use App\Domain\Notification\Actions\AnnounceCourierEvent;
use App\Domain\Order\Models\Order;
use App\Integrations\Courier\Booking\ParcelBookers;
use App\Integrations\Courier\Booking\ParcelBookingFailed;
use App\Integrations\Courier\Booking\ParcelOrder;
use App\Integrations\Courier\CourierManager;
use App\Integrations\Courier\Steadfast\SteadfastClient;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use Throwable;

/**
 * Books a Store Order's parcel with Pathao, RedX or Carrybee: the same steps
 * and the same checks as a Steadfast booking ({@see BookSteadfastShipment}).
 *
 * 1. The order is checked and an attempt is written first, so every call is on
 *    record before it is made.
 * 2. The courier is asked. Its consignment id and tracking code are kept on
 *    the attempt at once.
 * 3. The shipment is made from them, and its label carries them.
 *
 * A booking whose answer was lost is "uncertain", never "failed": the parcel
 * may exist at the courier, and a person checks there before trying again.
 */
class BookCourierShipment extends BookSteadfastShipment
{
    public function __construct(
        DatabaseManager $database,
        CourierManager $courier,
        SteadfastOrderRequestBuilder $requests,
        SteadfastClient $client,
        RecordSteadfastBooking $record,
        RecordAuditLog $audit,
        AnnounceCourierEvent $announce,
        ResolveShipmentWarehouse $warehouses,
        protected ParcelOrderBuilder $parcels,
        protected ParcelBookers $bookers,
        protected CourierAccounts $accounts,
    ) {
        parent::__construct($database, $courier, $requests, $client, $record, $audit, $announce, $warehouses);
    }

    /**
     * @throws CourierBookingRefused before any attempt exists or any call is made
     * @throws CourierProviderUnavailable when the courier is not switched on
     */
    public function bookWith(CourierProviderCode $code, Order $order, User $actor): CourierBookingAttempt
    {
        if (! $this->bookers->has($code)) {
            throw CourierProviderUnavailable::forProvider($code, false);
        }

        if (! $this->accounts->isReady($code)) {
            throw CourierProviderUnavailable::forProvider($code, $this->courier->isImplemented($code));
        }

        [$attempt, $parcel] = $this->beginWith($code, $order, $actor);

        try {
            $booked = $this->bookers->for($code)->book($parcel);
        } catch (ParcelBookingFailed $failed) {
            return $failed->outcomeIsUnknown()
                ? $this->markUncertain($attempt, $actor, $failed->kind)
                : $this->settle($attempt, $actor, CourierBookingStatus::Failed, $failed->kind, $failed->label(), 'courier.booking_failed');
        }

        // Remembered at once: if the local records cannot be written next, the
        // parcel still exists at the courier and a person needs its id.
        $attempt->forceFill(['request_snapshot' => $attempt->request_snapshot + [
            'consignment_id' => $booked->consignmentId,
            'tracking_code' => $booked->trackingCode,
            'raw_status' => $booked->status,
        ]])->save();

        try {
            $this->record->handle($attempt, $actor, $booked->consignmentId, $booked->trackingCode, $booked->status, $code, $booked->charge);
        } catch (Throwable $exception) {
            report($exception);

            return $this->markUncertain($attempt, $actor, 'local_failure');
        }

        return $attempt->refresh();
    }

    /**
     * @return array{0: CourierBookingAttempt, 1: ParcelOrder}
     */
    protected function beginWith(CourierProviderCode $code, Order $order, User $actor): array
    {
        return $this->database->transaction(function () use ($code, $order, $actor): array {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            $this->refuseUnlessBookable($locked);

            $parcel = $this->parcels->handle($locked);

            $warehouseRefusal = $this->warehouses->handle($locked)->refusal();

            if ($warehouseRefusal !== null) {
                throw CourierBookingRefused::because($warehouseRefusal);
            }

            /** @var CourierProvider $provider */
            $provider = CourierProvider::query()->where('code', $code->value)->firstOrFail();

            $attempt = CourierBookingAttempt::query()->create([
                'order_id' => $locked->id,
                'courier_provider_id' => $provider->id,
                'attempted_by' => $actor->id,
                'status' => CourierBookingStatus::Pending,
                'idempotency_key' => $code->value.':'.$locked->public_id.':'.Str::ulid(),
                // What was asked, without the customer: the order and the amount.
                'request_snapshot' => ['invoice' => $parcel->invoice, 'cod_amount' => $parcel->codAmount->toDecimal()],
                'started_at' => now(),
            ]);

            $this->audit($attempt, $actor, 'courier.booking_requested', ['order' => $locked->reference, 'provider' => $code->value]);

            return [$attempt, $parcel];
        });
    }
}
