<?php

namespace App\Domain\Risk\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\ExternalStore\ExternalOrderStatusDisplay;
use App\Domain\ExternalStore\Models\ExternalOrder;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\StoreOrderIndex;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * A customer's orders, found by their mobile number (D47): from every shop on
 * Banij, or from one Partner's own shops and connected stores only.
 *
 * What became of an order is read the way every order screen reads it
 * ({@see StoreOrderIndex::progress()}), so this can never disagree with them.
 */
class CustomerOrders
{
    /** The most orders one customer is counted over. */
    public const LIMIT = 500;

    public const DELIVERED = 'delivered';

    public const RETURNED = 'returned';

    public const CANCELLED = 'cancelled';

    public const INCOMPLETE = 'incomplete';

    /** By the order's stage (D50): goods the customer took count as delivered. */
    private const OUTCOMES = [
        'delivered' => self::DELIVERED, 'partially_delivered' => self::DELIVERED,
        'exchange_requested' => self::DELIVERED, 'exchanged' => self::DELIVERED,
        'returned' => self::RETURNED, 'delivery_failed' => self::RETURNED,
        'cancelled' => self::CANCELLED,
    ];

    private const EXTERNAL_OUTCOMES = [
        'delivered' => self::DELIVERED, 'completed' => self::DELIVERED,
        'returned' => self::RETURNED, 'refunded' => self::RETURNED, 'failed' => self::RETURNED,
        'cancelled' => self::CANCELLED,
    ];

    public function __construct(
        protected StoreOrderIndex $orders,
    ) {}

    /**
     * Every order, newest first, in one shape whatever store took it.
     *
     * @return Collection<int, covariant array{kind: string, id: int, public_id: string, number: string, outcome: string, status_label: string, status_tone: string, total: array{amount: string, currency: string, formatted: string}, placed_at: CarbonImmutable, shop: string|null, partner: string|null, website_public_id: string|null, district: string|null}>
     */
    public function all(string $mobile, ?BusinessAccount $account = null, ?int $exceptOrderId = null): Collection
    {
        $website = $this->websiteOrders($mobile, $account)
            ->when($exceptOrderId !== null, fn (Builder $query) => $query->whereKeyNot($exceptOrderId))
            ->with(['website:id,public_id,name', 'businessAccount:id,name'])
            ->orderByDesc('placed_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(function (Order $order): array {
                $progress = $this->orders->progress($order);

                return [
                    'kind' => 'website',
                    'id' => $order->id,
                    'public_id' => $order->public_id,
                    'number' => $order->reference,
                    'outcome' => self::outcomeOf($progress['value']),
                    'status_label' => $progress['label'],
                    'status_tone' => $progress['tone'],
                    'total' => $order->total->jsonSerialize(),
                    'placed_at' => $order->placed_at,
                    'shop' => $order->website?->name,
                    'partner' => $order->businessAccount->name,
                    'website_public_id' => $order->website?->public_id,
                    'district' => self::districtOf($order),
                ];
            });

        $external = $this->externalOrders($mobile, $account)
            ->with(['store:id,name,business_account_id', 'store.businessAccount:id,name'])
            ->orderByDesc('placed_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (ExternalOrder $order): array => [
                'kind' => 'external',
                'id' => $order->id,
                'public_id' => $order->public_id,
                'number' => $order->order_number,
                'outcome' => self::EXTERNAL_OUTCOMES[$order->source_status] ?? self::INCOMPLETE,
                'status_label' => (string) ExternalOrderStatusDisplay::label($order->source_status),
                'status_tone' => ExternalOrderStatusDisplay::tone($order->source_status),
                'total' => $order->total->jsonSerialize(),
                'placed_at' => $order->placed_at,
                'shop' => $order->store->name,
                'partner' => $order->store->businessAccount->name,
                'website_public_id' => null,
                'district' => null,
            ]);

        return $website->concat($external)->sortByDesc('placed_at')->values();
    }

    /**
     * @param  Collection<int, covariant array{outcome: string}>  $orders
     * @return array{total: int, delivered: int, returned: int, cancelled: int, incomplete: int, success_rate: int|null}
     */
    public static function stats(Collection $orders): array
    {
        $count = fn (string $outcome) => $orders->where('outcome', $outcome)->count();
        $delivered = $count(self::DELIVERED);
        $returned = $count(self::RETURNED);
        $finished = $delivered + $returned;

        return [
            'total' => $orders->count(),
            'delivered' => $delivered,
            'returned' => $returned,
            'cancelled' => $count(self::CANCELLED),
            'incomplete' => $count(self::INCOMPLETE),
            // Of the parcels that reached an end, how many were taken.
            'success_rate' => $finished === 0 ? null : intdiv($delivered * 100 + intdiv($finished, 2), $finished),
        ];
    }

    public static function outcomeOf(string $progress): string
    {
        return self::OUTCOMES[$progress] ?? self::INCOMPLETE;
    }

    /**
     * @return Builder<Order>
     */
    public function websiteOrders(string $mobile, ?BusinessAccount $account = null): Builder
    {
        return Order::query()
            // Written out, so the database uses the index kept for it.
            ->whereRaw("source = 'website'")
            ->whereRaw("customer->>'mobile' = ?", [$mobile])
            ->when($account !== null, fn (Builder $query) => $query->where('business_account_id', $account?->id));
    }

    /**
     * @return Builder<ExternalOrder>
     */
    protected function externalOrders(string $mobile, ?BusinessAccount $account): Builder
    {
        $tail = substr((string) preg_replace('/\D/', '', $mobile), -10);

        return ExternalOrder::query()
            ->whereHas('externalCustomer', fn (Builder $query) => $query
                ->whereNotNull('phone')
                ->whereRaw("right(regexp_replace(phone, '\\D', '', 'g'), 10) = ?", [$tail]))
            ->when($account !== null, fn (Builder $query) => $query->where('business_account_id', $account?->id));
    }

    protected static function districtOf(Order $order): ?string
    {
        $district = is_array($order->shipping_address) ? ($order->shipping_address['district'] ?? null) : null;

        return is_string($district) && trim($district) !== '' ? mb_strtolower(trim($district)) : null;
    }
}
