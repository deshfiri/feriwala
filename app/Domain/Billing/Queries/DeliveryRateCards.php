<?php

namespace App\Domain\Billing\Queries;

use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\FeeRuleResolver;
use App\Domain\Billing\OrderDeliveryCharges;
use App\Domain\Tax\Enums\TaxScope;
use App\Domain\Tax\TaxEngine;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * The delivery charges in force, as the admin screen shows them: each zone's,
 * with an example order the server worked out, and wholesale's own where it has
 * one (D166).
 */
class DeliveryRateCards
{
    /** The order subtotal the example is worked out on. */
    public const PREVIEW_SUBTOTAL = '1000.00';

    public function __construct(
        protected FeeRuleResolver $resolver,
        protected TaxEngine $tax,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function all(?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $rates = [];

        foreach (DeliveryArea::cases() as $zone) {
            $rates[] = $this->rate($zone, $at);
        }

        return $rates;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rate(DeliveryArea $zone, CarbonImmutable $now): array
    {
        $rule = $this->resolver->ruleFor($zone->feeType(), null, $now);
        $wholesale = $this->resolver->ruleFor($zone->wholesaleFeeType(), null, $now);

        return [
            'key' => $zone->value,
            'rule' => $rule === null ? null : [
                'id' => $rule->public_id,
                'amount' => $rule->amount->jsonSerialize(),
                'is_free' => $rule->amount->isZero(),
                'since' => $rule->effective_from->toIso8601String(),
            ],
            // Null while wholesale pays the same as everybody.
            'wholesale' => $wholesale === null ? null : [
                'amount' => $wholesale->amount->jsonSerialize(),
                'is_free' => $wholesale->amount->isZero(),
            ],
            'preview' => $rule === null ? null : $this->preview($rule->amount, $now),
        ];
    }

    /**
     * An example order at {@see self::PREVIEW_SUBTOTAL}, with the delivery tax
     * the tax rules assess on it now.
     *
     * @return array<string, mixed>
     */
    protected function preview(Money $delivery, CarbonImmutable $now): array
    {
        $subtotal = Money::fromDecimal(self::PREVIEW_SUBTOTAL, $delivery->currency);
        $deliveryTax = $this->tax->charge(amount: $delivery, at: $now, scope: TaxScope::Fee, scopeValue: OrderDeliveryCharges::taxScopeValue());
        $added = $deliveryTax->mode->isInclusive() ? Money::zero($delivery->currency) : $deliveryTax->tax;

        return [
            'subtotal' => $subtotal->jsonSerialize(),
            'delivery' => $delivery->jsonSerialize(),
            'is_free' => $delivery->isZero(),
            'delivery_tax' => $deliveryTax->tax->isZero() ? null : [
                'amount' => $deliveryTax->tax->jsonSerialize(),
                'label' => $deliveryTax->label,
                'is_inclusive' => $deliveryTax->mode->isInclusive(),
            ],
            'total' => $subtotal->plus($delivery)->plus($added)->jsonSerialize(),
        ];
    }
}
