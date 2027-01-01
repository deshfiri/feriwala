<?php

namespace App\Domain\Order\Queries;

use App\Domain\Billing\Data\DeliveryChargeResolution;
use App\Domain\Billing\Data\DeliveryPlace;
use App\Domain\Billing\Data\DeliveryWeightCharge;
use App\Domain\Billing\DeliveryWeightSettings;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Exceptions\DeliveryChargeRefused;
use App\Domain\Billing\OrderDeliveryCharges;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Location\Queries\AddressDirectory;
use App\Domain\Location\Queries\DeliveryAreas;
use App\Domain\Order\Actions\ReviseOrderDetails;
use App\Domain\Order\Data\RecalculatedDelivery;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRevision;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * What delivering an order costs once its quantities or its address changed
 * (D161). Reads only.
 *
 *   - **In the same zone** the order keeps the rates it was priced at, and only
 *     its weight counts again: changing an order never charges it for a rate
 *     that rose since.
 *   - **In another zone** it pays that zone's charge today, as a new order would
 *     ({@see OrderDeliveryCharges}): a wholesale order at wholesale's own, where
 *     it has one (D166). A zone with no charge, or an address in no
 *     area Banij knows, is refused.
 *   - **A charge staff typed stays** until they type another, and so does that
 *     of an order never priced by zone.
 */
class DeliveryAfterChange
{
    public function __construct(
        protected OrderDeliveryCharges $charges,
        protected DeliveryWeightSettings $weights,
        protected DeliveryAreas $areas,
        protected AddressDirectory $directory,
    ) {}

    /**
     * @param  array<string, mixed>|null  $address  the delivery address as it would be; null when it is not changed
     * @param  int|null  $grams  what the order would weigh; null when its products are not changed
     * @return RecalculatedDelivery|null null when its delivery stays as it is
     *
     * @throws OrderRevisionRefused
     */
    public function for(Order $order, ?array $address, ?int $grams = null): ?RecalculatedDelivery
    {
        $last = $this->lastBreakdown($order);

        if ($last === null || $order->delivery_fee_rule_id === null || $order->delivery_district_id === null) {
            return null;
        }

        $currency = Currency::from($order->currency_code);
        $money = fn (string $key): Money => Money::fromDecimal((string) ($last[$key] ?? '0.00'), $currency);

        if (! $this->afterCoupon($order, $money('base')->plus($money('weight_charge')))->equals($order->delivery)) {
            return null;
        }

        $place = $address === null ? null : $this->movedTo($order, $address);
        $lastGrams = (int) ($last['weight_grams'] ?? 0);
        $grams ??= $lastGrams;

        if ($place === null && $grams === $lastGrams) {
            return null;
        }

        $resolved = $place === null ? null : $this->resolved($place);
        $zone = DeliveryArea::from((string) $last['zone']);

        if ($resolved === null || $resolved->zone === $zone) {
            $weight = DeliveryWeightCharge::of($grams, (int) ($last['included_grams'] ?? 0), $money('per_kg'));

            return new RecalculatedDelivery(
                amount: $this->afterCoupon($order, $money('base')->plus($weight->amount)),
                area: $zone,
                districtId: $resolved->district->id ?? $order->delivery_district_id,
                feeRuleId: $order->delivery_fee_rule_id,
                breakdown: [
                    ...$last,
                    ...($resolved === null ? [] : $resolved->toBreakdown()),
                    ...$weight->toBreakdown(),
                ],
            );
        }

        $charge = $this->priced($place, $currency, $grams, $order->source === OrderSource::ErpWholesale);

        return new RecalculatedDelivery(
            amount: $this->afterCoupon($order, $charge->amount),
            area: $charge->area,
            districtId: $charge->district->id,
            feeRuleId: $charge->rule->id,
            breakdown: $charge->breakdown(),
        );
    }

    /**
     * {@see for()} for a storefront order, whose customer pays for the delivery:
     * null as well where what they paid can no longer follow it. That is an order
     * paid through the Partner's own gateway (D36), one whose customer paid a fee
     * on its total (D54), and one paid already that would now cost more: its
     * customer is not asked again.
     *
     * @param  array<string, mixed>  $address
     *
     * @throws OrderRevisionRefused
     */
    public function forStorefrontAddress(Order $order, array $address): ?RecalculatedDelivery
    {
        if ($order->source !== OrderSource::Website) {
            return null;
        }

        $again = $this->for($order, $address);

        if ($again === null || $again->amount->equals($order->delivery)) {
            return $again;
        }

        $stays = $order->payment === null
            || $order->payment->isPartnerOwned()
            || $order->payment_fee->isPositive()
            || ($order->payment->status->isSettled() && $again->amount->greaterThan($order->delivery));

        return $stays ? null : $again;
    }

    /**
     * What these products weigh together, as the checkout weighs them.
     *
     * @param  iterable<array{0: Product|ProductVariant|null, 1: int}>  $goods  each product, or the variation bought, and how many
     */
    public function weigh(iterable $goods): int
    {
        $grams = 0;

        foreach ($goods as [$sold, $quantity]) {
            $grams += $sold === null
                ? $quantity * $this->weights->defaultItemGrams()
                : $this->weights->gramsOf($sold->logistics(), $quantity);
        }

        return $grams;
    }

    /**
     * How the charge was last made up: by the last change that worked it out
     * again, or else when the order was placed.
     *
     * @return array<string, mixed>|null
     */
    protected function lastBreakdown(Order $order): ?array
    {
        $changed = OrderRevision::query()
            ->where('order_id', $order->id)
            ->whereNotNull('final_snapshot->delivery_charge')
            ->orderByDesc('revision_number')
            ->first();

        return $changed->final_snapshot['delivery_charge'] ?? $order->delivery_breakdown;
    }

    /** A delivery coupon keeps taking off what it took off (D124), and never more than the charge. */
    protected function afterCoupon(Order $order, Money $charge): Money
    {
        $off = $order->delivery_discount ?? Money::zero($charge->currency);

        return $off->greaterThan($charge) ? Money::zero($charge->currency) : $charge->minus($off);
    }

    /**
     * Where the order goes instead; null while it goes to the same place,
     * however the rest of the address was corrected.
     *
     * @param  array<string, mixed>  $address
     *
     * @throws OrderRevisionRefused
     */
    protected function movedTo(Order $order, array $address): BdLocation|AddressArea|null
    {
        $before = $this->placeOf($order->shipping_address ?? []);
        $after = $this->placeOf($address);

        if ($after === null) {
            return $before === null ? null : throw $this->unknownPlace();
        }

        return $before !== null && $before::class === $after::class && $before->is($after) ? null : $after;
    }

    /** @param  array<string, mixed>  $address */
    protected function placeOf(array $address): BdLocation|AddressArea|null
    {
        $key = $address[ReviseOrderDetails::AREA] ?? null;

        if (is_string($key) && $key !== '') {
            return $this->areas->find($key);
        }

        $words = fn (array $fields): array => array_values(array_filter(
            array_map(fn (string $field) => $address[$field] ?? null, $fields),
            fn (mixed $value): bool => is_string($value) && trim($value) !== '',
        ));
        $named = $this->directory->named($words(['district', 'city']), $words(['area', 'city', 'upazila', 'union']));

        return $named === null ? null : ($named[1] ?? $named[0]->district);
    }

    /** @throws OrderRevisionRefused */
    protected function resolved(BdLocation|AddressArea $place): DeliveryPlace
    {
        return $this->charges->placeOf($place) ?? throw $this->unknownPlace();
    }

    /** @throws OrderRevisionRefused */
    protected function priced(BdLocation|AddressArea $place, Currency $currency, int $grams, bool $wholesale): DeliveryChargeResolution
    {
        try {
            return $this->charges->forLocation($place, $currency, weightGrams: $grams, wholesale: $wholesale);
        } catch (DeliveryChargeRefused $refused) {
            throw $refused->reason === DeliveryChargeRefused::NOT_CONFIGURED
                ? OrderRevisionRefused::because('delivery_not_configured')
                : $this->unknownPlace();
        }
    }

    protected function unknownPlace(): OrderRevisionRefused
    {
        return OrderRevisionRefused::because('delivery_place_unknown');
    }
}
