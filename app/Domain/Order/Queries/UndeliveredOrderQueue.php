<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\DeliveryAttemptLimit;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\UndeliveredRefundStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRedelivery;
use App\Domain\Order\Models\OrderUndeliveredRefund;
use App\Support\Search\Search;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Every order that did not reach its customer, in one place (D56).
 *
 * An order is here while it was never delivered and something about it still
 * needs a person, or has just been settled:
 *
 *   - **awaiting** — delivery failed or the parcel is coming or came back, and
 *     nobody has decided yet whether to send it again or refund it;
 *   - **resent** — sent again and on its way;
 *   - **refund_requested** — the customer asked for their money back and an
 *     administrator has not finished it;
 *   - **refunded** — the money went back.
 *
 * "Open" is every state but refunded, longest waiting first. An order that is
 * delivered in the end leaves the list.
 */
class UndeliveredOrderQueue
{
    /** A refund not finished yet: one the gateway turned down can still be given back (D75). */
    protected const REFUND_OPEN = [UndeliveredRefundStatus::Requested->value, UndeliveredRefundStatus::Failed->value];

    public const STATES = ['open', 'awaiting', 'resent', 'refund_requested', 'refunded'];

    public const PER_PAGE = 25;

    private const STOPPED = [
        OrderDeliveryStatus::FailedDelivery,
        OrderDeliveryStatus::ReturnRequested,
        OrderDeliveryStatus::Returned,
    ];

    private const ON_THE_ROAD = [
        OrderDeliveryStatus::CourierAssigned,
        OrderDeliveryStatus::Shipped,
        OrderDeliveryStatus::InTransit,
        OrderDeliveryStatus::OutForDelivery,
    ];

    public function __construct(protected DeliveryAttemptLimit $limit) {}

    /**
     * @return array{rows: LengthAwarePaginator<int, array<string, mixed>>, counts: array<string, int>}
     */
    public function handle(string $state, string $search = ''): array
    {
        $state = in_array($state, self::STATES, true) ? $state : 'open';
        $limit = $this->limit->attempts();

        $rows = $this->scoped($state)
            ->when($search !== '', fn (Builder $query) => Search::in($query, $search, [
                Search::code('orders.reference'),
                Search::partner('orders.business_account_id'),
            ]))
            ->with(['businessAccount:id,name', 'payment:id,gateway'])
            ->select('orders.*')
            ->selectSub(
                DB::table('order_delivery_status_history')->whereColumn('order_id', 'orders.id')->selectRaw('max(changed_at)'),
                'last_moved_at',
            )
            ->orderBy('last_moved_at')
            ->orderBy('orders.id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (Order $order) => $this->row($order, $limit));

        $counts = [];

        foreach (self::STATES as $each) {
            $counts[$each] = $this->scoped($each)->count();
        }

        return ['rows' => $rows, 'counts' => $counts];
    }

    /**
     * @return Builder<Order>
     */
    protected function scoped(string $state): Builder
    {
        return Order::query()
            // Never delivered: an order that reached its customer is a return, not this.
            ->whereNotExists(fn ($exists) => $exists
                ->from('order_delivery_status_history')
                ->whereColumn('order_delivery_status_history.order_id', 'orders.id')
                ->where('order_delivery_status_history.new_status', OrderDeliveryStatus::Delivered->value))
            ->where(function (Builder $query) use ($state): void {
                match ($state) {
                    'awaiting' => $this->awaiting($query),
                    'resent' => $this->resent($query),
                    'refund_requested' => $this->refundRequested($query),
                    'refunded' => $query->where('orders.delivery_status', OrderDeliveryStatus::Refunded->value),
                    default => $query
                        ->where(function (Builder $any): void {
                            $this->awaiting($any);
                        })
                        ->orWhere(function (Builder $any): void {
                            $this->resent($any);
                        })
                        ->orWhere(function (Builder $any): void {
                            $this->refundRequested($any);
                        }),
                };
            });
    }

    /**
     * Stopped, and nobody has asked for the money back yet.
     *
     * @param  Builder<Order>  $query
     */
    protected function awaiting(Builder $query): void
    {
        $query
            ->whereIn('orders.delivery_status', $this->values(self::STOPPED))
            ->whereNotExists(fn ($exists) => $exists
                ->from('order_undelivered_refunds')
                ->whereColumn('order_undelivered_refunds.order_id', 'orders.id')
                ->whereIn('order_undelivered_refunds.status', self::REFUND_OPEN));
    }

    /**
     * Sent again, and on its way.
     *
     * @param  Builder<Order>  $query
     */
    protected function resent(Builder $query): void
    {
        $query
            ->whereIn('orders.delivery_status', $this->values(self::ON_THE_ROAD))
            ->whereExists(fn ($exists) => $exists
                ->from('order_redeliveries')
                ->whereColumn('order_redeliveries.order_id', 'orders.id'));
    }

    /**
     * A refund the customer asked for, not finished yet.
     *
     * @param  Builder<Order>  $query
     */
    protected function refundRequested(Builder $query): void
    {
        $query->whereExists(fn ($exists) => $exists
            ->from('order_undelivered_refunds')
            ->whereColumn('order_undelivered_refunds.order_id', 'orders.id')
            ->whereIn('order_undelivered_refunds.status', self::REFUND_OPEN));
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(Order $order, int $limit): array
    {
        $attempt = OrderRedelivery::currentAttempt($order);
        $refund = OrderUndeliveredRefund::query()->where('order_id', $order->id)->latest('id')->first();
        $lastMoved = $order->getAttribute('last_moved_at');
        $since = $lastMoved === null ? null : CarbonImmutable::parse((string) $lastMoved);

        return [
            'id' => $order->public_id,
            'reference' => $order->reference,
            'account' => $order->businessAccount->name,
            'online' => $order->payment?->gateway !== null,
            'total' => $order->total->jsonSerialize(),
            'delivery_status' => [
                'value' => $order->delivery_status->value,
                'label' => $order->delivery_status->label(),
            ],
            'state' => $this->state($order, $refund),
            'attempt' => $attempt,
            'limit' => $limit,
            'limit_reached' => $attempt >= $limit && in_array($order->delivery_status, self::STOPPED, true),
            'waiting_since' => $since?->toIso8601String(),
            'waiting_days' => $since === null ? null : (int) $since->diffInDays(CarbonImmutable::now()),
            'waiting_label' => $since === null ? null : trans_choice('undelivered.queue.days', $days = (int) $since->diffInDays(CarbonImmutable::now()), ['count' => $days]),
            'refund' => $refund === null ? null : [
                'status_label' => $refund->status->label(),
                'tone' => $refund->status->tone(),
            ],
        ];
    }

    protected function state(Order $order, ?OrderUndeliveredRefund $refund): string
    {
        return match (true) {
            $order->delivery_status === OrderDeliveryStatus::Refunded => 'refunded',
            $refund !== null && in_array($refund->status->value, self::REFUND_OPEN, true) => 'refund_requested',
            in_array($order->delivery_status, self::ON_THE_ROAD, true) => 'resent',
            default => 'awaiting',
        };
    }

    /**
     * @param  list<OrderDeliveryStatus>  $statuses
     * @return list<string>
     */
    protected function values(array $statuses): array
    {
        return array_map(fn (OrderDeliveryStatus $status) => $status->value, $statuses);
    }
}
