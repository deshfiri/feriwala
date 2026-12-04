<?php

namespace App\Domain\Courier\Actions;

use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Enums\ShipmentStatusChangeSource;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\CourierWebhookReceipt;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\Models\Order;
use App\Integrations\Courier\Webhooks\CourierCallback;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * A checked status callback from Pathao, RedX or Carrybee, applied once: the
 * same steps as Steadfast's ({@see ReceiveSteadfastWebhook}).
 *
 * The receipt and the change are one transaction: if the change fails, the
 * receipt goes too, so the courier's retry is applied, not taken for a repeat.
 * The same event twice at once meets the receipt's unique index. The body is
 * never kept, only its hash.
 */
class ReceiveCourierWebhook
{
    public const ACCEPTED = 'accepted';

    public const DUPLICATE = 'duplicate';

    public const UNMATCHED = 'unmatched';

    public function __construct(
        protected DatabaseManager $database,
        protected ApplyCourierStatus $apply,
    ) {}

    /**
     * @return self::ACCEPTED|self::DUPLICATE|self::UNMATCHED
     */
    public function handle(CourierProviderCode $courier, CourierCallback $callback, string $rawBody): string
    {
        // No courier sends an event id: these four tell one event from another.
        $eventKey = $courier->value.':'.hash('sha256', implode('|', [$callback->parcelId, $callback->invoice ?? '', $callback->status, $callback->time]));

        /** @var CourierProvider $provider */
        $provider = CourierProvider::query()->where('code', $courier->value)->firstOrFail();

        try {
            return $this->database->transaction(function () use ($courier, $callback, $rawBody, $eventKey, $provider): string {
                $receipt = CourierWebhookReceipt::query()->create([
                    'courier_provider_id' => $provider->id,
                    'event_key' => $eventKey,
                    'payload_hash' => hash('sha256', $rawBody),
                    'received_at' => now(),
                ]);

                $shipment = $this->shipmentFor($provider->id, $callback);

                if ($shipment === null) {
                    $receipt->forceFill(['outcome' => self::UNMATCHED, 'processed_at' => now()])->save();

                    return self::UNMATCHED;
                }

                if ($shipment->external_id === null) {
                    $shipment->forceFill(['external_id' => $callback->parcelId])->save();
                }

                $this->apply->handle($shipment, $courier, $callback->status, ShipmentStatusChangeSource::Webhook);

                $receipt->forceFill(['shipment_id' => $shipment->id, 'outcome' => self::ACCEPTED, 'processed_at' => now()])->save();

                return self::ACCEPTED;
            });
        } catch (UniqueConstraintViolationException) {
            return self::DUPLICATE;
        }
    }

    /**
     * Found by the courier's parcel id first, else by Banij's invoice. A known
     * invoice with someone else's parcel id is not trusted to move anything.
     */
    protected function shipmentFor(int $providerId, CourierCallback $callback): ?Shipment
    {
        /** @var Shipment|null $byParcel */
        $byParcel = Shipment::query()
            ->where('courier_provider_id', $providerId)
            ->where(fn ($query) => $query->where('external_id', $callback->parcelId)->orWhere('tracking_number', $callback->parcelId))
            ->orderByDesc('id')
            ->first();

        if ($byParcel !== null) {
            return $byParcel;
        }

        if ($callback->invoice === null) {
            return null;
        }

        $orderId = Order::query()->where('reference', $callback->invoice)->value('id');

        if ($orderId === null) {
            return null;
        }

        /** @var Shipment|null $shipment */
        $shipment = Shipment::query()
            ->where('order_id', $orderId)
            ->where('courier_provider_id', $providerId)
            ->orderByDesc('id')
            ->first();

        return $shipment === null || $shipment->external_id !== null ? null : $shipment;
    }
}
