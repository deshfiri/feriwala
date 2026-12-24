<?php

namespace App\Http\Resources\Mobile\Activation;

use App\Domain\Billing\Data\ActivationQuote;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Package\Models\Package;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The activation checkout: the package, the full breakdown, the coupon's outcome,
 * how long the attempt stays open and the gateways to pay with (§9).
 *
 * @property array{package: Package, quote: ActivationQuote, coupon: CouponOutcome|null, given_coupons: list<array{code: string, name: string}>, deadline: array{hours: int|null, expires_at: string|null, expired: bool, reconciling: bool}, gateways: list<array{name: string, label: string, fx: array<string, mixed>|null}>, payer_address: array{gateways: list<string>, current: array<string, string|null>}|null} $resource
 */
class CheckoutResource extends JsonResource
{
    /**
     * @return array{
     *     package: array{slug: string, name: string, validity_days: int|null},
     *     quote: QuoteResource,
     *     coupon: array{accepted: bool, code: string|null, name: string|null, discount: array{amount: string, currency: string, formatted: string}|null, reason: string|null, automatic: bool}|null,
     *     given_coupons: list<array{code: string, name: string}>,
     *     deadline: array{hours: int|null, expires_at: string|null, expired: bool, reconciling: bool},
     *     gateways: list<array{name: string, label: string, fx: array<string, mixed>|null}>,
     *     payer_address: array{gateways: list<string>, current: array<string, string|null>}|null
     * }
     */
    public function toArray(Request $request): array
    {
        /** @var Package $package */
        $package = $this->resource['package'];

        return [
            'package' => [
                'slug' => $package->slug,
                'name' => $package->name,
                'validity_days' => $package->validity_days,
            ],
            'quote' => new QuoteResource($this->resource['quote']),
            /** The held coupon code's outcome, with the reason when it is refused. Null when no code was sent. */
            'coupon' => $this->resource['coupon']?->toArray(),
            /** Coupon codes Banij gave this partner, to offer with a tap. */
            'given_coupons' => $this->resource['given_coupons'],
            /**
             * Where the last attempt got to. `expires_at` while one is open, `expired` once the
             * last one lapsed, and `reconciling` when money arrived after it closed and staff
             * are sorting it out — in which case paying again is refused.
             */
            'deadline' => $this->resource['deadline'],
            /** Gateways that can take Taka. `name` is what `POST /checkout` expects; `fx` explains any currency conversion. */
            'gateways' => $this->resource['gateways'],
            /**
             * Null unless a gateway needs the payer's postal address and the account has none.
             * Then `gateways` names those gateways and `current` holds what is already saved:
             * paying through one of them requires `address` (`line_1`, `area`, `city`,
             * `district`, `postcode`) in `POST /checkout`.
             */
            'payer_address' => $this->resource['payer_address'],
        ];
    }
}
