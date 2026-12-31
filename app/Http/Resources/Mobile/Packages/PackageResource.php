<?php

namespace App\Http\Resources\Mobile\Packages;

use App\Domain\Billing\Data\ActivationQuote;
use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Package\PackageCard;
use App\Http\Resources\Mobile\MoneyResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A package as the comparison shows it (§8.2): its own fee, the total activation
 * cost, and whether the account is on it now.
 *
 * @property array{package: Package, quote: ActivationQuote, features: list<PackageFeature>, active_term: UserPackage|null} $resource
 */
class PackageResource extends JsonResource
{
    /**
     * @return array{
     *     slug: string,
     *     name: string,
     *     short_description: string|null,
     *     fee: MoneyResource,
     *     offer: array{price: MoneyResource, percent_off: int, ends_at: string|null, ends_label: string|null}|null,
     *     activation_total: MoneyResource,
     *     validity_days: int|null,
     *     required_deposit: MoneyResource,
     *     features: list<array{key: string, label: string, value: mixed, type: string}>,
     *     card: array{badge: string|null, short_description: string|null, builds_on: string|null, lines: array<int, string>, is_lifetime: bool, validity_days: int|null},
     *     is_active: bool,
     *     active_term: array{status: string, label: string, tone: string, expires_at: string|null}|null
     * }
     */
    public function toArray(Request $request): array
    {
        /** @var Package $package */
        $package = $this->resource['package'];
        $term = $this->resource['active_term'];
        $price = $package->price(CouponPurchase::Activation);
        $offer = $price->offer();

        return [
            /** Identifies the package in `POST /packages/{package}/select`. */
            'slug' => $package->slug,
            'name' => $package->name,
            'short_description' => $package->short_description,
            /** The regular price. While `offer` is set, show this one struck through. */
            'fee' => new MoneyResource($package->fee),
            /**
             * The offer price in force now for a new partner, or null when `fee` applies. `percent_off` is a whole
             * number rounded down ("50% OFF"). `ends_at` is null when the offer has no end date;
             * `ends_label` is its last day in Banij's timezone, ready to show. Every total is
             * worked out with it already.
             */
            'offer' => $offer === null ? null : [
                'price' => new MoneyResource($price->payable),
                'percent_off' => $offer['percent_off'],
                'ends_at' => $offer['ends_at'],
                'ends_label' => $offer['ends_label'],
            ],
            /** What would actually be paid today: the registration fee plus this package, after tax. */
            'activation_total' => new MoneyResource($this->resource['quote']->total()),
            'validity_days' => $package->validity_days,
            'required_deposit' => new MoneyResource($package->required_deposit),
            /** A fixed set of rows, the same for every package. `type` is `boolean`, `limit` or `text`; a `null` limit is unlimited. */
            'features' => array_map(fn (PackageFeature $feature) => [
                'key' => $feature->value,
                'label' => $feature->label(),
                'value' => $package->feature($feature),
                'type' => $feature->type()->value,
            ], $this->resource['features']),
            /**
             * What the package's card says, in the account's language (D136):
             * a badge such as "Best value" (or null), the short line, the
             * package it says it includes ("Everything in :builds_on, plus"),
             * its lines in order, and `is_lifetime` when it never ends, shown
             * as "One-time payment, yours for life".
             */
            'card' => app(PackageCard::class)->present($package),
            /** Whether this account is on this package now: a paid term that still grants its features. */
            'is_active' => $term !== null,
            /**
             * That term, on the package the account is on; null on every other.
             * `status` is `active`, `renewal_due` or `grace_period`. `expires_at`
             * is null for a term that does not expire.
             */
            'active_term' => $term === null ? null : [
                'status' => $term->status->value,
                'label' => $term->status->label(),
                'tone' => $term->status->tone(),
                'expires_at' => $term->expires_at?->toIso8601String(),
            ],
        ];
    }
}
