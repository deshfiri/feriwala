<?php

namespace App\Domain\Inventory\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Catalog\Enums\SalesChannel;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductAttributeValue;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Inventory\Enums\PartnerStockMovementType;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\PartnerStockMovement;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\PartnerStockCostLots;
use App\Domain\Order\Models\OrderItem;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * My Products: the Partner's own stock, kept at Banij Warehouse (D34, amended
 * 2026-12-14, My Products release C).
 *
 * Every product the account still has units of here — free, held for an
 * order, on the way, or back awaiting inspection — with what it paid and where
 * each unit stands. Once none is left (all sold, sent to the Partner, or taken
 * back), the product no longer shows (owner, 2026-12-18). Read from the Partner's own stock rows, their movements and
 * their cost lots — never from the catalogue's eligibility, so a product
 * switched off since still shows what the Partner owns of it.
 *
 * Per unit (the product, or each exact variation):
 *
 *   - bought: every unit received from a purchase, less any purchase taken back;
 *   - available, reserved (held for an order), on the way (sent out, not yet
 *     delivered), sold (delivered), back (returned or damaged);
 *   - price paid: the average of what the units still owned cost, from their
 *     lots; once none is left, the average of everything bought.
 *
 * Read-only and scoped to the one account: another Partner's stock, and any
 * warehouse, never appear in an answer.
 */
class MyProductsOverview
{
    public const PER_PAGE = 12;

    /**
     * The Stock filter: products with any unit in that state, summed over
     * their variations.
     *
     * @var array<string, string>
     */
    public const STOCK = [
        'available' => 'sum(partner_stock_items.available)',
        'reserved' => 'sum(partner_stock_items.reserved)',
        'on_the_way' => 'sum(partner_stock_items.processing)',
        'back' => 'sum(partner_stock_items.returned + partner_stock_items.damaged)',
    ];

    /** The orders the list can be put in; the first is the default. */
    public const SORTS = ['recent', 'name', 'available'];

    public function __construct(
        protected PartnerStockSummary $summary,
        protected ProductEligibility $eligibility,
        protected ProductMediaStore $media,
        protected PartnerStockCostLots $lots,
    ) {}

    /**
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function page(BusinessAccount $account, string $search = '', int $perPage = self::PER_PAGE, ?string $stock = null, string $sort = 'recent'): LengthAwarePaginator
    {
        $stockSum = self::STOCK[$stock ?? ''] ?? null;

        $pattern = '%'.addcslashes($search, '%_\\').'%';

        /** @var LengthAwarePaginator<int, PartnerStockItem> $page */
        $page = PartnerStockItem::query()
            ->where('partner_stock_items.business_account_id', $account->id)
            ->join('products', 'products.id', '=', 'partner_stock_items.product_id')
            ->when($search !== '', fn ($query) => $query->where(
                fn ($inner) => $inner->where('products.name', 'ilike', $pattern)->orWhere('products.sku', 'ilike', $pattern),
            ))
            ->groupBy('partner_stock_items.product_id')
            // Only what the Partner still has here (owner, 2026-12-18): once every
            // unit is sold, sent to them or gone, the product leaves the list.
            ->havingRaw('sum(partner_stock_items.available + partner_stock_items.reserved + partner_stock_items.processing + partner_stock_items.returned) > 0')
            ->when($stockSum !== null, fn ($query) => $query->havingRaw($stockSum.' > 0'))
            ->selectRaw('partner_stock_items.product_id, max(partner_stock_items.updated_at) as last_moved')
            ->when($sort === 'name', fn ($query) => $query->orderByRaw('min(products.name) asc'))
            ->when($sort === 'available', fn ($query) => $query->orderByRaw('sum(partner_stock_items.available) desc'))
            ->orderByDesc('last_moved')
            ->orderByDesc('partner_stock_items.product_id')
            ->paginate($perPage)
            ->withQueryString();

        $productIds = array_values($page->getCollection()->pluck('product_id')->map(fn (mixed $id) => (int) $id)->all());
        $cards = $this->cards($account, $productIds);

        return $page->through(fn (PartnerStockItem $row) => $cards[(int) $row->product_id]);
    }

    /**
     * One card per product, in the order given.
     *
     * @param  list<int>  $productIds
     * @return array<int, array<string, mixed>>
     */
    public function cards(BusinessAccount $account, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $products = Product::withTrashed()
            ->whereIn('id', $productIds)
            ->with(['media' => fn ($query) => $query->where('type', ProductMedia::TYPE_IMAGE)->orderBy('position')])
            ->get()
            ->keyBy('id');

        /** @var Collection<int, PartnerStockItem> $items */
        $items = PartnerStockItem::query()
            ->where('business_account_id', $account->id)
            ->whereIn('product_id', $productIds)
            ->with(['variant.values.attribute'])
            ->orderBy('id')
            ->get();

        $itemIds = array_values($items->pluck('id')->map(fn (mixed $id) => (int) $id)->all());
        $bought = $this->bought($itemIds);
        $sent = $this->sentToOwner($itemIds);
        $costs = $this->costs($itemIds);
        $storefronts = $this->summary->forProducts($account, $productIds);
        $sells = $this->eligibility->allowsChannel($account, SalesChannel::Dropshipping);
        $buys = $this->eligibility->allowsChannel($account, SalesChannel::Wholesale);
        $currency = Currency::base();

        $cards = [];

        foreach ($productIds as $productId) {
            /** @var Product|null $product */
            $product = $products->get($productId);

            if ($product === null) {
                continue;
            }

            $mine = $items->where('product_id', $productId)->values();
            $owned = ['cost' => Money::zero($currency), 'units' => 0];
            $all = ['cost' => Money::zero($currency), 'units' => 0];

            $units = $mine->map(function (PartnerStockItem $item) use ($bought, $sent, $costs, $product, &$owned, &$all): array {
                $cost = $costs[$item->id] ?? null;

                if ($cost !== null) {
                    $owned['cost'] = $owned['cost']->plus($cost['owned_cost']);
                    $owned['units'] += $cost['owned_units'];
                    $all['cost'] = $all['cost']->plus($cost['all_cost']);
                    $all['units'] += $cost['all_units'];
                }

                return [
                    'bpc' => $item->variant->sku ?? $product->sku,
                    'variant' => $item->variant === null ? null : $item->variant->values
                        ->sortBy(fn (ProductAttributeValue $value) => $value->attribute->sort_order)
                        ->pluck('value')
                        ->implode(' / '),
                    'variant_sku' => $item->variant?->sku,
                    'bought' => $bought[$item->id] ?? 0,
                    'available' => $item->available,
                    'reserved' => $item->reserved,
                    'on_the_way' => $item->processing,
                    'sold' => $item->sold,
                    'back' => $item->returned + $item->damaged,
                    // Delivered to the Partner themself by "Send my stock to me".
                    'sent_to_you' => $sent[$item->id] ?? 0,
                    'price_paid' => $cost === null ? null : $this->average($cost['owned_cost'], $cost['owned_units'], $cost['all_cost'], $cost['all_units'])?->jsonSerialize(),
                ];
            })->all();

            $image = $product->media->first();
            $eligible = ! $product->trashed() && $this->eligibility->isEligible($product, $account);

            $cards[$productId] = [
                'id' => $product->public_id,
                'slug' => $product->slug,
                'name' => $product->name,
                'bpc' => $product->sku,
                'image' => $image === null ? null : ['url' => $this->media->url($image->path, $image->disk), 'alt' => $image->alt_text],
                'min_order_quantity' => max(1, (int) $product->min_order_quantity),
                'price_paid' => $this->average($owned['cost'], $owned['units'], $all['cost'], $all['units'])?->jsonSerialize(),
                'units' => $units,
                'totals' => [
                    'bought' => (int) array_sum(array_column($units, 'bought')),
                    'available' => (int) array_sum(array_column($units, 'available')),
                    'reserved' => (int) array_sum(array_column($units, 'reserved')),
                    'on_the_way' => (int) array_sum(array_column($units, 'on_the_way')),
                    'sold' => (int) array_sum(array_column($units, 'sold')),
                    'back' => (int) array_sum(array_column($units, 'back')),
                    'sent_to_you' => (int) array_sum(array_column($units, 'sent_to_you')),
                ],
                // Selling it on a storefront and buying more follow the catalogue's
                // rules as they are today; what is owned shows either way.
                'can_sell' => $sells && $eligible,
                'can_buy_more' => $buys && $eligible,
                'storefronts' => $storefronts[$productId]['storefronts'] ?? [],
            ];
        }

        return $cards;
    }

    /**
     * The account's movements of one product, newest first, in the Partner's
     * words: what happened, how many, and the order or purchase it was for.
     * Never a warehouse, a staff member or a free-text reason.
     *
     * @return LengthAwarePaginator<int, array{at: string, event: string, quantity: int, variant: string|null, reference: string|null, unit_price: array{amount: string, currency: string, formatted: string}|null}>
     */
    public function history(BusinessAccount $account, Product $product, int $perPage = 20): LengthAwarePaginator
    {
        /** @var LengthAwarePaginator<int, PartnerStockMovement> $page */
        $page = PartnerStockMovement::query()
            ->where('business_account_id', $account->id)
            ->where('product_id', $product->id)
            ->with('item.variant')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $movements = $page->getCollection();
        $reservations = StockReservation::query()
            ->whereIn('id', $movements->where('source_type', 'stock_reservation')->pluck('source_id')->filter())
            ->pluck('reference', 'id');
        $lines = OrderItem::query()
            ->whereIn('id', $movements->where('source_type', 'order_item')->pluck('source_id')->filter())
            ->with('order:id,reference')
            ->get()
            ->keyBy('id');
        $lots = PartnerStockCostLot::query()
            ->whereIn('source_order_item_id', $movements->where('type', PartnerStockMovementType::PurchaseReceived)->where('source_type', 'order_item')->pluck('source_id')->filter())
            ->get()
            ->keyBy('source_order_item_id');

        return $page->through(function (PartnerStockMovement $movement) use ($reservations, $lines, $lots): array {
            $reference = match ($movement->source_type) {
                'stock_reservation' => $this->orderReference((string) ($reservations[$movement->source_id] ?? '')),
                'order_item' => $lines->get($movement->source_id)?->order?->reference,
                default => null,
            };
            $lot = $movement->type === PartnerStockMovementType::PurchaseReceived ? $lots->get($movement->source_id) : null;

            return [
                'at' => $movement->occurred_at->toIso8601String(),
                'event' => $this->event($movement),
                'quantity' => $movement->quantity,
                'variant' => $movement->item->variant?->sku,
                'reference' => $reference,
                'unit_price' => $lot?->cost_is_known === true ? $lot->unit_cost?->jsonSerialize() : null,
            ];
        });
    }

    /**
     * What one movement means to the Partner, from where the units went.
     */
    protected function event(PartnerStockMovement $movement): string
    {
        $from = $movement->from_bucket;
        $to = $movement->to_bucket;

        return match (true) {
            $movement->type === PartnerStockMovementType::PurchaseReceived => 'bought',
            $movement->type === PartnerStockMovementType::PurchaseReversed => 'purchase_cancelled',
            $from === StockBucket::Available && $to === StockBucket::Reserved => 'held',
            $from === StockBucket::Reserved && $to === StockBucket::Available => 'released',
            $from === StockBucket::Reserved && $to === StockBucket::Processing => 'sent_out',
            $from === StockBucket::Processing && $to === StockBucket::Sold => 'delivered',
            // Delivered to the Partner themself: out of their stock at Banij.
            $from === StockBucket::Processing && $to === null => 'sent_to_you',
            $to === StockBucket::Damaged => 'damaged',
            in_array($from, [StockBucket::Processing, StockBucket::Sold, StockBucket::Returned, StockBucket::Damaged], true) && $to === StockBucket::Available => 'back_in_stock',
            $to === StockBucket::Returned => 'returned',
            $to === null => 'removed',
            $from === null => 'added',
            default => 'moved',
        };
    }

    /**
     * An order's reference from a line's reservation reference (`REF-L1`, or
     * `REF-L1-R2` once set aside again).
     */
    protected function orderReference(string $reservation): ?string
    {
        if ($reservation === '') {
            return null;
        }

        return (string) preg_replace('/-L\d+(-R\d+)?$/', '', $reservation);
    }

    /**
     * Units bought per stock row: received, less any purchase taken back.
     *
     * @param  list<int>  $itemIds
     * @return array<int, int>
     */
    protected function bought(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return PartnerStockMovement::query()
            ->whereIn('partner_stock_item_id', $itemIds)
            ->whereIn('type', [PartnerStockMovementType::PurchaseReceived->value, PartnerStockMovementType::PurchaseReversed->value])
            ->groupBy('partner_stock_item_id')
            ->selectRaw('partner_stock_item_id, sum(case when type = ? then quantity else -quantity end) as units', [PartnerStockMovementType::PurchaseReceived->value])
            ->pluck('units', 'partner_stock_item_id')
            ->map(fn (mixed $units) => max(0, (int) $units))
            ->all();
    }

    /**
     * Units delivered to the Partner themself per stock row ("Send my stock to
     * me"): the moves out of their stock from on-the-way.
     *
     * @param  list<int>  $itemIds
     * @return array<int, int>
     */
    protected function sentToOwner(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return PartnerStockMovement::query()
            ->whereIn('partner_stock_item_id', $itemIds)
            ->where('from_bucket', StockBucket::Processing->value)
            ->whereNull('to_bucket')
            ->groupBy('partner_stock_item_id')
            ->selectRaw('partner_stock_item_id, sum(quantity) as units')
            ->pluck('units', 'partner_stock_item_id')
            ->map(fn (mixed $units) => (int) $units)
            ->all();
    }

    /**
     * What the units of each stock row cost, from its lots whose cost is known:
     * the units still owned, and everything bought.
     *
     * @param  list<int>  $itemIds
     * @return array<int, array{owned_cost: Money, owned_units: int, all_cost: Money, all_units: int}>
     */
    protected function costs(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        $costs = [];

        foreach (PartnerStockCostLot::query()->whereIn('partner_stock_item_id', $itemIds)->where('cost_is_known', true)->whereNotNull('net_cost')->get() as $lot) {
            $id = $lot->partner_stock_item_id;
            $net = $lot->net_cost;

            if ($net === null) {
                continue;
            }

            $zero = Money::zero(Currency::from($lot->currency_code));
            $costs[$id] ??= ['owned_cost' => $zero, 'owned_units' => 0, 'all_cost' => $zero, 'all_units' => 0];

            if ($lot->purchased_quantity <= 0) {
                continue;
            }

            // A lot moved to another warehouse is a slice of a purchase already
            // counted here, not a purchase of its own.
            if ($lot->provenance !== PartnerStockCostLot::PROVENANCE_TRANSFER) {
                $costs[$id]['all_cost'] = $costs[$id]['all_cost']->plus($net);
                $costs[$id]['all_units'] += $lot->purchased_quantity;
            }

            if ($lot->remaining_quantity > 0) {
                // The remaining units' share of the lot, exactly as a sale takes
                // them: the next units in line from where the lot has issued to,
                // which a hold given back leaves where it was.
                $remaining = $this->lots->share($net, $lot->purchased_quantity, $lot->issued_quantity, $lot->issued_quantity + $lot->remaining_quantity);
                $costs[$id]['owned_cost'] = $costs[$id]['owned_cost']->plus($remaining);
                $costs[$id]['owned_units'] += $lot->remaining_quantity;
            }
        }

        return $costs;
    }

    /**
     * The average price per unit still owned; once none is, per unit bought.
     */
    protected function average(Money $ownedCost, int $ownedUnits, Money $allCost, int $allUnits): ?Money
    {
        return match (true) {
            $ownedUnits > 0 => $ownedCost->dividedBy($ownedUnits),
            $allUnits > 0 => $allCost->dividedBy($allUnits),
            default => null,
        };
    }
}
