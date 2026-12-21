<?php

namespace App\Domain\Order\Queries;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Order\Actions\RemindShopper;
use App\Domain\Order\Enums\UnfinishedOrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\UnfinishedOrder;
use App\Domain\Website\Models\Website;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as Rows;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The orders shoppers left unfinished, for the shop's own people (D99): only of
 * the websites this person may run, and only once the shopper has left.
 */
class UnfinishedOrderIndex
{
    public const PER_PAGE = 25;

    /** What the list can be narrowed to; the first is how it opens. */
    public const SHOWS = ['open', 'ordered', 'dismissed', 'all'];

    public function __construct(protected StorefrontProductOptions $products) {}

    /**
     * The websites of this account whose unfinished orders this person may see:
     * those they may run, as for their messages.
     *
     * @return Rows<int, Website>
     */
    public function websites(User $user, int $accountId): Rows
    {
        return Website::query()->where('business_account_id', $accountId)->orderBy('name')->get()
            ->filter(fn (Website $website) => Gate::forUser($user)->allows('manage', $website))->values();
    }

    /**
     * @param  Rows<int, Website>  $websites
     * @return Builder<UnfinishedOrder>
     */
    public function of(Rows $websites): Builder
    {
        return UnfinishedOrder::query()
            ->whereIn('website_id', $websites->modelKeys())
            // One still at the checkout is not unfinished, whatever else is known of them.
            ->where(fn (Builder $query) => $query->left()->orWhere('status', '!=', UnfinishedOrderStatus::Waiting->value));
    }

    /**
     * @param  Builder<UnfinishedOrder>  $query
     * @param  array{show: string, website: string|null, search: string}  $filters
     * @return Builder<UnfinishedOrder>
     */
    public function filtered(Builder $query, array $filters): Builder
    {
        $digits = (string) preg_replace('/\D+/', '', $filters['search']);
        $like = '%'.addcslashes($filters['search'], '%_\\').'%';

        return $query
            ->when($filters['show'] === 'open', fn (Builder $open) => $open->whereIn('status', array_column(UnfinishedOrderStatus::open(), 'value')))
            ->when(in_array($filters['show'], ['ordered', 'dismissed'], true), fn (Builder $one) => $one->where('status', $filters['show']))
            ->when($filters['website'] !== null, fn (Builder $one) => $one->whereHas('website', fn (Builder $website) => $website->where('public_id', $filters['website'])))
            ->when($filters['search'] !== '', fn (Builder $found) => $found->where(fn (Builder $any) => $any
                ->where('name', 'ilike', $like)
                ->orWhereRaw('items::text ILIKE ?', [$like])
                // Typed as 017…, +88017… or 88017…: matched on its last digits.
                ->when(strlen($digits) >= 4, fn (Builder $number) => $number->orWhere('mobile', 'like', '%'.substr($digits, -10).'%'))));
    }

    /**
     * The four figures above the list, over the days a row is kept.
     *
     * @param  Rows<int, Website>  $websites
     * @return array{waiting: int, contacted: int, ordered: int, ordered_total: array<string, mixed>}
     */
    public function figures(Rows $websites): array
    {
        $count = $this->of($websites)->toBase()->selectRaw('status, COUNT(*) AS found')->groupBy('status')->pluck('found', 'status');
        $total = Order::query()
            ->whereIn('id', $this->of($websites)->where('status', UnfinishedOrderStatus::Ordered->value)->select('order_id'))
            ->where('currency_code', Currency::base()->value)
            ->sum('total');

        return [
            'waiting' => (int) ($count['waiting'] ?? 0),
            'contacted' => (int) ($count['contacted'] ?? 0),
            'ordered' => (int) ($count['ordered'] ?? 0),
            'ordered_total' => Money::fromDecimal((string) ($total ?: '0'), Currency::base())->jsonSerialize(),
        ];
    }

    /**
     * @param  Collection<int, UnfinishedOrder>  $rows
     * @return list<array<string, mixed>>
     */
    public function present(Collection $rows): array
    {
        $photos = $this->photos($rows);

        return array_values($rows->map(fn (UnfinishedOrder $one): array => [
            'id' => $one->public_id,
            'name' => $one->name,
            'mobile' => $one->mobile,
            'email' => $one->email,
            'address' => $one->shipping_address['line1'] ?? null,
            'website' => ['id' => $one->website->public_id, 'name' => $one->website->name],
            'items' => array_map(fn (array $item): array => [...$item, 'image' => $photos[$item['sku']] ?? null], $one->items),
            'goods_total' => $one->goods_total->jsonSerialize(),
            'status' => $one->status->value,
            'status_label' => $one->status->label(),
            'status_tone' => $one->status->tone(),
            'last_seen_at' => $one->last_seen_at->toIso8601String(),
            'sms' => [
                'count' => $one->sms_count,
                'sent_at' => $one->sms_sent_at?->toIso8601String(),
                'by_itself' => $one->sms_by_itself,
                'possible' => $one->status->isOpen() && $one->resume_url !== null && $one->sms_count < RemindShopper::MOST && $one->website->status->isLive(),
            ],
            // Opens WhatsApp with the words ready; the shop presses send itself.
            'whatsapp_url' => 'https://wa.me/'.ltrim($one->mobile, '+').'?text='.rawurlencode((string) __('messaging.website.unfinished_order.whatsapp', [
                'name' => $one->name ?? '', 'shop' => (string) $one->website->name, 'url' => $one->resume_url ?? '',
            ], $one->language ?? app()->getLocale())),
            'order' => $one->order === null ? null : ['id' => $one->order->public_id, 'reference' => $one->order->storefront_order_reference ?? $one->order->reference],
            'can_create_order' => $one->status->isOpen() && $one->website->status->isLive(),
        ])->all());
    }

    /**
     * @param  Collection<int, UnfinishedOrder>  $rows
     * @return array<string, string|null>
     */
    protected function photos(Collection $rows): array
    {
        $skus = $rows->flatMap(fn (UnfinishedOrder $one) => array_column($one->items, 'sku'))->unique()->values()->all();
        $images = ['media' => fn ($media) => $media->where('type', ProductMedia::TYPE_IMAGE)->orderBy('position')];
        $photos = [];

        foreach (Product::query()->whereIn('sku', $skus)->with($images)->get() as $product) {
            $photos[(string) $product->sku] = $this->products->photo($product, null);
        }

        foreach (ProductVariant::query()->whereIn('sku', $skus)->with(['product' => fn ($product) => $product->with($images)])->get() as $variant) {
            $photos[(string) $variant->sku] = $this->products->photo($variant->product, $variant->id);
        }

        return $photos;
    }
}
