<?php

namespace App\Domain\Order\Queries;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderPaymentState;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\StoreOrderStep;
use App\Domain\Order\Models\Order;
use App\Support\Search\Search;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The Store Orders list, for staff (every order) or for one Partner (only theirs).
 *
 * The scope is a query concern: a Partner's list is built from their own account
 * and nothing in the request can widen it, so another Partner's order is not
 * reachable by a filter, a URL or a changed parameter (§31.3). Staff may narrow
 * by Partner and Storefront as well.
 */
class StoreOrderIndex
{
    public const PER_PAGE = 25;

    /**
     * @return Builder<Order>
     */
    public function query(Request $request, ?int $accountId = null): Builder
    {
        $query = Order::query()
            ->where('source', OrderSource::Website->value)
            ->with(['businessAccount:id,public_id,name', 'website:id,public_id,name,subdomain', 'payment:id,status,gateway,gateway_ownership', 'storefrontProfit:id,order_id,status'])
            ->when($accountId !== null, fn (Builder $q) => $q->where('business_account_id', $accountId));

        if ($accountId === null && $request->filled('partner')) {
            $query->whereHas('businessAccount', fn (Builder $q) => $q->where('public_id', $request->string('partner')->toString()));
        }

        if ($request->filled('storefront')) {
            $query->whereHas('website', fn (Builder $q) => $q->where('public_id', $request->string('storefront')->toString()));
        }

        // Filtered by stage (D50); an older client's step name still works.
        if ($request->filled('step') && ($stage = OrderStage::tryFrom($request->string('step')->toString())) !== null) {
            $query->where('stage', $stage->value);
        } elseif ($request->filled('step') && ($step = StoreOrderStep::tryFrom($request->string('step')->toString())) !== null) {
            $query->whereIn('status', collect(OrderStatus::cases())
                ->filter(fn (OrderStatus $status) => StoreOrderStep::for($status) === $step)
                ->map(fn (OrderStatus $status) => $status->value)
                ->all());
        }

        if ($request->filled('payment')) {
            $payment = $request->string('payment')->toString();

            // The filter matches what the row shows, a delivered COD order counting as paid.
            $query->where(fn (Builder $q) => $payment === PaymentStatus::Paid->value
                ? $q->whereHas('payment', fn (Builder $p) => $p->where('status', $payment))
                    ->orWhere(fn (Builder $cod) => $this->deliveredCashOnDelivery($cod))
                : $q->whereHas('payment', fn (Builder $p) => $p->where('status', $payment))
                    ->whereNot(fn (Builder $cod) => $this->deliveredCashOnDelivery($cod)));
        }

        foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
            if ($request->filled($key) && strtotime($request->string($key)->toString()) !== false) {
                $day = CarbonImmutable::parse($request->string($key)->toString());
                $query->where('placed_at', $operator, $key === 'from' ? $day->startOfDay() : $day->endOfDay());
            }
        }

        Search::in($query, $request->string('search')->toString(), [
            Search::code('orders.reference'),
            Search::code('orders.storefront_order_reference'),
            // The customer the row names, and the number they gave.
            Search::text('orders.customer->name'),
            Search::phone("orders.customer->>'mobile'"),
            // A Partner's list is their own orders: only staff look across partners.
            ...($accountId === null ? [Search::partner('orders.business_account_id')] : []),
        ]);

        return $query->orderByDesc('placed_at')->orderByDesc('id');
    }

    /**
     * A cash-on-delivery order (no gateway) whose parcel reached the customer,
     * still unsettled on the payment record: the courier collected the cash.
     *
     * @param  Builder<Order>  $query
     */
    protected function deliveredCashOnDelivery(Builder $query): void
    {
        $query->whereHas('payment', fn (Builder $p) => $p->whereNull('gateway')
            ->whereIn('status', [PaymentStatus::Draft->value, PaymentStatus::Initiated->value, PaymentStatus::Pending->value]))
            ->where(fn (Builder $delivered) => $delivered
                ->where('delivery_status', OrderDeliveryStatus::Delivered->value)
                ->orWhereIn('status', [OrderStatus::Delivered->value, OrderStatus::Completed->value]));
    }

    /**
     * The one status a Partner reads: the order's stage (D50), the same words
     * staff and the customer's tracking page see, so none of them can disagree.
     *
     * @return array{value: string, label: string, tone: string}
     */
    public function progress(Order $order): array
    {
        return ['value' => $order->stage->value, 'label' => $order->stage->label(), 'tone' => $order->stage->tone()];
    }

    /**
     * One row of the list. The partner and storefront are the order's own
     * snapshot-time records, never a live lookup of anything else.
     *
     * @return array<string, mixed>
     */
    public function row(Order $order, bool $forStaff): array
    {
        $step = StoreOrderStep::for($order->status);

        return [
            'id' => $order->public_id,
            'reference' => $order->reference,
            'storefront_reference' => $order->storefront_order_reference,
            'storefront' => ['id' => $order->website?->public_id, 'name' => $order->website?->name],
            'partner' => $forStaff ? ['id' => $order->businessAccount->public_id, 'name' => $order->businessAccount->name] : null,
            'customer' => $order->customer['name'] ?? null,
            'step' => $step?->value,
            'step_label' => $step?->label() ?? __('store_orders.cancelled'),
            'status' => $order->status->value,
            'fulfilment' => $order->fulfillment_status->value,
            'courier' => $order->courier_status->value,
            'delivery' => $order->shownDeliveryStatus()->value,
            'progress' => $this->progress($order),
            // A delivered cash-on-delivery order is paid: the courier collected the
            // cash. Still awaiting payment until the Partner's profit is credited;
            // before delivery it is cash still to collect at the door, never the
            // payment record's own "draft" — the same words staff see. Nothing to
            // pay once the goods did not stay with the customer.
            'payment' => match (true) {
                OrderPaymentState::withProfit($order) === OrderPaymentState::Paid => PaymentStatus::Paid->value,
                OrderPaymentState::withProfit($order) !== OrderPaymentState::forOrder($order) => 'awaiting',
                OrderPaymentState::forOrder($order) === OrderPaymentState::NothingToPay => OrderPaymentState::NothingToPay->value,
                $order->isCashOnDelivery() => 'cod_pending',
                default => $order->payment?->status->value,
            },
            // How it is paid: at the door, online through Banij, or on the Partner's own gateway.
            'payment_method' => match (true) {
                $order->payment === null => null,
                $order->payment->isPartnerOwned() => 'partner_gateway',
                $order->isCashOnDelivery() => 'cod',
                default => 'online',
            },
            'total' => $order->total->jsonSerialize(),
            'placed_at' => $order->placed_at->toIso8601String(),
        ];
    }
}
