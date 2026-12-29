<?php

namespace App\Domain\Website\Tracking\Actions;

use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Website\Models\OrderTrackingContext;
use App\Domain\Website\Models\TrackedEvent;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Tracking\CodPurchaseTrigger;
use App\Domain\Website\Tracking\CommerceEvent;
use App\Domain\Website\Tracking\CustomerData;
use App\Domain\Website\Tracking\EventData;
use App\Domain\Website\Tracking\TrackingOptions;
use App\Domain\Website\Tracking\TrackingPlatform;
use App\Domain\Website\Tracking\WireNumber;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * A website order's life, reported to the shop's tracking platforms from the
 * order itself (server-side), never from a browser.
 *
 * **One purchase per order.** An online order is a purchase when it is paid. A
 * cash-on-delivery order is a purchase at the moment the shop chose (placed,
 * confirmed by the customer, or delivered — {@see CodPurchaseTrigger}). Its
 * event id is `purchase.{order}`, the same one the storefront's browser tag
 * uses, so the platforms deduplicate and Banij never writes it twice.
 *
 * The other moments are reported under their own names — order confirmed,
 * dispatched, delivered (the delivered revenue), cancelled, returned — and a
 * cancellation or refund after a purchase is reported as GA4's `refund`, so
 * revenue counted at purchase is taken back. Fulfilment steps in between go to
 * Google Analytics only, and only when the shop asked for them.
 *
 * Runs after the order's change commits, and never lets a tracking problem
 * reach the order: anything that goes wrong here is reported and swallowed.
 */
class TrackOrderLifecycle
{
    private const MILESTONES = [
        OrderStatus::Processing, OrderStatus::StockReserved, OrderStatus::ReadyForFulfillment, OrderStatus::Picking,
        OrderStatus::Packing, OrderStatus::ReadyForPickup, OrderStatus::CourierAssigned, OrderStatus::InTransit,
        OrderStatus::OnHold, OrderStatus::DeliveryFailed,
    ];

    public function __construct(
        protected RecordTrackingEvent $record,
        protected DatabaseManager $database,
    ) {}

    /** The order was just placed through the storefront. */
    public function placed(Order $order): void
    {
        $this->afterCommit($order, function (Website $website, Order $order): void {
            // Placing is the browser's own event (GA4 `place_order`); here only
            // a purchase, when the shop counts a COD order as one at placement.
            if ($order->isCashOnDelivery() && $this->trigger($website) === CodPurchaseTrigger::Placed) {
                $this->report($website, $order, CommerceEvent::Purchase);
            }
        });
    }

    /** The order moved to a new status. */
    public function moved(Order $order, OrderStatus $to): void
    {
        $this->afterCommit($order, function (Website $website, Order $order) use ($to): void {
            $cod = $order->isCashOnDelivery();
            $trigger = $this->trigger($website);

            match (true) {
                $to === OrderStatus::Confirmed => $this->confirmed($website, $order, $cod, $trigger),
                $to === OrderStatus::Paid && ! $cod => $this->report($website, $order, CommerceEvent::Purchase),
                $to === OrderStatus::Shipped => $this->report($website, $order, CommerceEvent::OrderDispatched),
                $to === OrderStatus::Delivered => $this->delivered($website, $order, $cod, $trigger),
                $to === OrderStatus::Cancelled => $this->undone($website, $order, CommerceEvent::OrderCancelled),
                $to === OrderStatus::Returned => $this->report($website, $order, CommerceEvent::OrderReturned),
                $to === OrderStatus::Refunded => $this->undone($website, $order, null),
                in_array($to, self::MILESTONES, true) && TrackingOptions::for($website)['report_milestones'] => $this->report(
                    $website, $order, CommerceEvent::OrderProgress, [TrackingPlatform::Google], ['status' => $to->value], $to->value,
                ),
                default => null,
            };
        });
    }

    protected function confirmed(Website $website, Order $order, bool $cod, CodPurchaseTrigger $trigger): void
    {
        $this->report($website, $order, CommerceEvent::OrderConfirmed);

        if ($cod && $trigger === CodPurchaseTrigger::Confirmed) {
            $this->report($website, $order, CommerceEvent::Purchase);
        }
    }

    protected function delivered(Website $website, Order $order, bool $cod, CodPurchaseTrigger $trigger): void
    {
        // Delivered revenue: what was actually handed over and paid for.
        $this->report($website, $order, CommerceEvent::OrderDelivered);

        if ($cod && $trigger === CodPurchaseTrigger::Delivered) {
            $this->report($website, $order, CommerceEvent::Purchase);
        }
    }

    /**
     * A cancellation or a refund. When a purchase was reported for the order,
     * GA4 is told to take the revenue back (`refund`) — once.
     */
    protected function undone(Website $website, Order $order, ?CommerceEvent $event): void
    {
        if ($event !== null) {
            $this->report($website, $order, $event);
        }

        $purchased = TrackedEvent::query()
            ->where('website_id', $website->id)
            ->where('event_id', $this->eventId(CommerceEvent::Purchase, $order))
            ->whereIn('status', [TrackedEvent::SENT, TrackedEvent::PENDING])
            ->exists();

        if ($purchased) {
            $this->report($website, $order, CommerceEvent::Refund, [TrackingPlatform::Google, TrackingPlatform::Meta]);
        }
    }

    /**
     * @param  list<TrackingPlatform>|null  $only
     * @param  array<string, string>  $params
     */
    protected function report(Website $website, Order $order, CommerceEvent $event, ?array $only = null, array $params = [], ?string $suffix = null): void
    {
        $this->record->handle($website, $this->data($website, $order, $event, $params, $suffix), $order->id, $only);
    }

    /**
     * @param  array<string, string>  $params
     */
    protected function data(Website $website, Order $order, CommerceEvent $event, array $params, ?string $suffix): EventData
    {
        $context = $this->context($website, $order);
        $order->loadMissing(['items', 'websiteCustomer']);
        $shipping = $order->shipping_address ?? [];
        $customer = $order->customer;
        // An order placed without an account has no website customer.
        $websiteCustomer = $order->website_customer_id !== null ? $order->websiteCustomer : null;
        $externalId = $websiteCustomer->storefront_customer_reference
            ?? ($order->website_customer_id !== null ? 'banij-customer-'.$order->website_customer_id : null);

        return new EventData(
            event: $event,
            eventId: $this->eventId($event, $order, $suffix),
            eventTime: time(),
            source: 'order',
            pageUrl: is_string($context['page_url'] ?? null) ? $context['page_url'] : ($website->origin() === null ? null : $website->origin().'/'),
            currency: $order->currency_code,
            // Revenue as GA4 defines it: the items, less discount, without shipping and tax.
            value: $order->subtotal->minus($order->discount)->toDecimal(),
            transactionId: $this->transactionId($order),
            items: array_values($order->items->map(fn (OrderItem $item) => [
                'id' => $item->sku,
                'name' => $item->product_name,
                'variant' => $item->variant_label,
                'price' => $item->unit_price->toDecimal(),
                'quantity' => $item->quantity,
            ])->all()),
            user: CustomerData::hashed(
                $customer['email'] ?? null,
                $customer['mobile'] ?? ($customer['phone'] ?? null),
                $customer['name'] ?? null,
                $shipping['city'] ?? null,
                $externalId,
            ),
            client: array_filter(array_intersect_key(
                is_array($context['client'] ?? null) ? $context['client'] : [],
                array_flip(['ip', 'user_agent', 'fbp', 'fbc', 'ttp', 'ttclid', 'ga_client_id', 'ga_session_id', 'gclid', 'gbraid', 'wbraid']),
            ), 'is_string'),
            consent: EventData::consent(is_array($context['consent'] ?? null) ? $context['consent'] : null),
            params: [
                ...$params,
                ...($event === CommerceEvent::Purchase || $event === CommerceEvent::Refund ? [
                    'shipping' => WireNumber::of($order->delivery->toDecimal()),
                    'tax' => WireNumber::of($order->tax->toDecimal()),
                    'payment_type' => $order->isCashOnDelivery() ? 'cash_on_delivery' : 'online',
                ] : []),
            ],
        );
    }

    /**
     * The event's deduplication id: shared with the storefront's browser tag for
     * purchase and place-order, and one per order for every milestone.
     */
    public function eventId(CommerceEvent $event, Order $order, ?string $suffix = null): string
    {
        return $event->value.'.'.$this->transactionId($order).($suffix !== null ? '.'.$suffix : '');
    }

    protected function transactionId(Order $order): string
    {
        return $order->storefront_order_reference ?? $order->reference;
    }

    /**
     * @return array<string, mixed>
     */
    protected function context(Website $website, Order $order): array
    {
        /** @var OrderTrackingContext|null $context */
        $context = OrderTrackingContext::query()->where('order_id', $order->id)->first()
            ?? ($order->storefront_order_reference !== null
                ? OrderTrackingContext::query()
                    ->where('website_id', $website->id)
                    ->where('storefront_order_reference', $order->storefront_order_reference)
                    ->first()
                : null);

        return $context->context ?? [];
    }

    protected function trigger(Website $website): CodPurchaseTrigger
    {
        return CodPurchaseTrigger::from(TrackingOptions::for($website)['cod_purchase_trigger']);
    }

    /**
     * @param  callable(Website, Order): void  $step
     */
    protected function afterCommit(Order $order, callable $step): void
    {
        if ($order->website_id === null) {
            return;
        }

        $this->database->afterCommit(function () use ($order, $step): void {
            try {
                /** @var Website|null $website */
                $website = Website::query()->withManualChannel()->find($order->website_id);

                if ($website === null || ! $website->trackingIntegrations()->where('is_enabled', true)->exists()) {
                    return;
                }

                $step($website, $order->fresh() ?? $order);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
