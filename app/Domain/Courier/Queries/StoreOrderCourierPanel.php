<?php

namespace App\Domain\Courier\Queries;

use App\Domain\Courier\CourierAccounts;
use App\Domain\Courier\Enums\CourierBookingStatus;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Models\CourierBookingAttempt;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Integrations\Courier\CourierManager;
use App\Integrations\Courier\Steadfast\SteadfastFailureKind;
use App\Integrations\Courier\Steadfast\SteadfastStatus;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Support\Facades\Gate;

/**
 * What an order's page shows about its courier booking: a storefront order, or
 * a wholesale order on its way to the business.
 *
 * **Two payloads, deliberately different.** Staff get the booking state, the
 * consignment and tracking references, Steadfast's raw status beside Banij's own,
 * the charge Steadfast reported, when it was last asked, and what they may do
 * about it. A Partner gets the courier's name, the tracking reference, Banij's
 * customer-safe status, when it changed and a timeline of Banij's own statuses --
 * never a raw courier value, an error, a review flag or a credential.
 *
 * No tracking link is built: Steadfast's tracking-page address is not part of
 * the contract Banij has verified.
 */
class StoreOrderCourierPanel
{
    public function __construct(
        protected CourierManager $couriers,
        protected ResolveShipmentWarehouse $warehouses,
        protected CourierAccounts $accounts,
    ) {}

    /**
     * @return array<string, mixed>|null null when the order is not one a courier can be booked for
     */
    public function forStaff(Order $order, User $actor): ?array
    {
        if (! CourierBookability::ships($order)) {
            return null;
        }

        $shipment = $this->shipment($order);

        // A wholesale parcel staff recorded by hand went another way: there is
        // nothing to book, and its steps wait for nothing here.
        if ($shipment === null && $order->source !== OrderSource::Website && $this->sentByHand($order)) {
            return null;
        }

        $attempt = CourierBookingAttempt::query()->where('order_id', $order->id)->orderByDesc('id')->first();

        $manage = Gate::forUser($actor)->allows('manageShipments', Shipment::class);
        // The parcel goes to the default courier (Settings → Couriers).
        $default = $this->accounts->defaultCourier();
        $ready = $default === CourierProviderCode::Steadfast
            ? $this->couriers->isAvailable(CourierProviderCode::Steadfast)
            : $this->accounts->isReady($default);
        $attemptCourier = $attempt === null ? null : CourierProvider::query()->whereKey($attempt->courier_provider_id)->value('code');
        $live = $attempt !== null && $attempt->status->isLive();
        // Held for staff until its stock resolves to exactly one Banij warehouse.
        $warehouseRefusal = $shipment === null ? $this->warehouses->handle($order)->refusal() : null;

        return [
            'warehouse_problem' => $warehouseRefusal === null ? null : __("courier.booking.refused.{$warehouseRefusal}"),
            'courier' => ['code' => $default->value, 'name' => $default->label(), 'logo' => $default->logoPath()],
            'enabled' => $ready,
            // Switched on in Settings, whether or not its keys are all saved.
            'switched_on' => $this->couriers->isEnabled($default),
            'booking' => $attempt === null ? null : [
                'id' => $attempt->public_id,
                'status' => $attempt->status->value,
                'status_label' => $attempt->status->label(),
                'message' => $attempt->status === CourierBookingStatus::Booked ? null : $attempt->failure_message,
                'at' => ($attempt->completed_at ?? $attempt->started_at)->toIso8601String(),
            ],
            'shipment' => $shipment === null ? null : $this->staffShipment($shipment, $manage),
            'can' => [
                'book' => $manage
                    && $ready
                    && ! $live
                    && $shipment === null
                    && $warehouseRefusal === null
                    // Booked while Processing, so the label is on before it is packed (D50);
                    // a wholesale order only once it is paid.
                    && app(CourierBookability::class)->refusal($order) === null,
                // Only Steadfast can be asked whether an unsure booking happened.
                'reconcile' => $manage && $attempt?->status === CourierBookingStatus::Uncertain
                    && ($attemptCourier instanceof CourierProviderCode ? $attemptCourier : CourierProviderCode::tryFrom((string) $attemptCourier)) === CourierProviderCode::Steadfast,
                'mark_not_booked' => $manage && $attempt?->status === CourierBookingStatus::Uncertain,
            ],
            'urls' => [
                'book' => route('admin.orders.courier-booking.store', $order->public_id),
                'reconcile' => $attempt === null ? null : route('admin.courier.booking-attempts.reconcile', $attempt->public_id),
                'not_booked' => $attempt === null ? null : route('admin.courier.booking-attempts.not-booked', $attempt->public_id),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null null until a courier has been booked
     */
    public function forPartner(Order $order): ?array
    {
        $shipment = $this->shipment($order);

        if ($shipment === null) {
            return null;
        }

        $shipment->loadMissing('courierProvider', 'statusHistory');

        $history = $shipment->statusHistory;
        $updatedAt = $history->isNotEmpty() ? $history->last()->changed_at : $shipment->updated_at;

        return [
            'name' => $shipment->courierProvider->name,
            'logo' => $shipment->courierProvider->code->logoPath(),
            'tracking_number' => $shipment->tracking_number,
            'status' => $shipment->status->value,
            'status_label' => $shipment->status->label(),
            'status_tone' => $shipment->status->tone(),
            'updated_at' => $updatedAt->toIso8601String(),
            'events' => $shipment->statusHistory->map(fn ($change) => [
                'label' => $change->new_status->label(),
                'at' => $change->changed_at->toIso8601String(),
            ])->values()->all(),
        ];
    }

    protected function sentByHand(Order $order): bool
    {
        return Shipment::query()
            ->where('order_id', $order->id)
            ->where('status', '!=', OrderCourierStatus::Cancelled->value)
            ->exists();
    }

    protected function shipment(Order $order): ?Shipment
    {
        /** @var Shipment|null $shipment */
        $shipment = Shipment::query()
            ->where('order_id', $order->id)
            ->whereHas('courierProvider', fn ($query) => $query->whereIn('code', array_map(fn (CourierProviderCode $code) => $code->value, CourierAccounts::bookable())))
            ->orderByDesc('id')
            ->first();

        return $shipment;
    }

    /**
     * @return array<string, mixed>
     */
    protected function staffShipment(Shipment $shipment, bool $manage): array
    {
        $shipment->loadMissing('courierProvider');
        $isSteadfast = $shipment->courierProvider->code === CourierProviderCode::Steadfast;
        $raw = $shipment->provider_status;
        $known = $isSteadfast ? SteadfastStatus::fromRaw($raw) : null;

        return [
            'id' => $shipment->public_id,
            'courier_code' => $shipment->courierProvider->code->value,
            'courier_name' => $shipment->courierProvider->name,
            'courier_logo' => $shipment->courierProvider->code->logoPath(),
            'consignment_id' => $shipment->external_id,
            'tracking_number' => $shipment->tracking_number,
            'raw_status' => $raw,
            // Steadfast's own word, translated; null when Banij does not recognise it.
            'raw_status_label' => $known === null ? null : __("steadfast.raw.{$known->value}"),
            'status' => $shipment->status->value,
            'status_label' => $shipment->status->label(),
            'status_tone' => $shipment->status->tone(),
            'charge' => $shipment->provider_charge === null ? null : Money::fromDecimal($shipment->provider_charge, Currency::BDT)->jsonSerialize(),
            'last_checked_at' => $shipment->provider_synced_at?->toIso8601String(),
            'sync_error' => $shipment->provider_sync_error === null ? null : $this->syncError($shipment->provider_sync_error),
            'needs_review' => (bool) $shipment->needs_review,
            // Only Steadfast can be asked for a parcel's status today.
            'can_sync' => $manage
                && $isSteadfast
                && ! $shipment->status->isTerminal()
                && ($known === null || ! $known->isProviderFinal()),
            'sync_url' => route('admin.shipments.steadfast-sync', $shipment->public_id),
        ];
    }

    protected function syncError(string $code): string
    {
        $kind = SteadfastFailureKind::tryFrom($code);

        return $kind?->message() ?? __("steadfast.sync_error.{$code}");
    }
}
