<?php

namespace App\Http\Resources\Mobile\Websites;

use App\Domain\Website\Queries\WebsiteCouponList;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A coupon a partner made for their own website (D44).
 *
 * Built from a row of {@see WebsiteCouponList::for()}, the one the web panel shows.
 *
 * @property array<string, mixed> $resource
 */
class WebsiteCouponResource extends JsonResource
{
    public static $wrap = 'data';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            /**
             * Public identifier (ULID).
             *
             * @var string
             */
            'id' => $row['id'],
            /** @var string */
            'code' => $row['code'],
            /** @var string|null */
            'description' => $row['description'],
            /** @var 'fixed'|'percent' */
            'type' => $row['type'],
            'type_label' => __('website.coupons.type.'.$row['type']),
            /**
             * Set when `type` is `fixed`.
             *
             * @var array{amount: string, currency: string, formatted: string}|null
             */
            'amount_off' => $row['amount_off'],
            /**
             * Set when `type` is `percent`, e.g. `"12.5"`.
             *
             * @var string|null
             */
            'percent_off' => $row['percent_off'],
            /** @var array{amount: string, currency: string, formatted: string}|null */
            'min_order_amount' => $row['min_order_amount'],
            /** @var array{amount: string, currency: string, formatted: string}|null */
            'max_discount_amount' => $row['max_discount_amount'],
            /** @var 'all'|'categories'|'products'|'brands' */
            'applies_to' => $row['applies_to'],
            'applies_to_label' => __('website.coupons.scope.'.$row['applies_to']),
            /** @var bool */
            'include_subcategories' => $row['include_subcategories'],
            /** @var int|null */
            'eligible_quantity' => $row['eligible_quantity'],
            /** @var int|null */
            'usage_limit' => $row['usage_limit'],
            /** @var int|null */
            'usage_limit_per_customer' => $row['usage_limit_per_customer'],
            /**
             * The switch. Whether customers can use it now is `state`.
             *
             * @var bool
             */
            'is_active' => $row['is_active'],
            'starts_at' => $this->time($row['starts_at']),
            'expires_at' => $this->time($row['expires_at']),
            /** @var 'on'|'off'|'scheduled'|'expired'|'used_up' */
            'state' => $row['state'],
            'state_label' => __('website.coupons.state.'.$row['state']),
            /**
             * Orders it was used on, cancelled ones left out.
             *
             * @var int
             */
            'uses' => $row['uses'],
            /**
             * What it has taken off those orders.
             *
             * @var array{amount: string, currency: string, formatted: string}
             */
            'discount_given' => $row['discount_given'],
            /** @var list<array{id: string, name: string, sku: string, image: string|null}> */
            'products' => $row['products'],
            /** @var list<array{id: string, name: string}> */
            'categories' => $row['categories'],
            /** @var list<array{id: string, name: string}> */
            'brands' => $row['brands'],
        ];
    }

    /** The row's hour as typed in the web form, as ISO 8601 with its offset. */
    protected function time(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->toIso8601String();
    }
}
