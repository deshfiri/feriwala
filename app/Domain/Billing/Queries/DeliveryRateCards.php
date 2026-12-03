<?php

namespace App\Domain\Billing\Queries;

use App\Domain\Billing\Actions\ManageDeliveryCharges;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\FeeRuleResolver;
use App\Domain\Billing\OrderDeliveryCharges;
use App\Domain\Tax\Enums\TaxScope;
use App\Domain\Tax\TaxEngine;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * The delivery charges in force, as the admin screen shows them: each zone's
 * and the wholesale one, with an example order the server worked out.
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

        foreach (ManageDeliveryCharges::rates() as $key => $type) {
            $rates[] = $this->rate($key, $type, $at);
        }

        return $rates;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rate(string $key, FeeType $type, CarbonImmutable $now): array
    {
        $rule = $this->resolver->ruleFor($type, null, $now);

        return [
            'key' => $key,
            'group' => $type === FeeType::WholesaleDelivery ? 'wholesale' : 'customer',
            'rule' => $rule === null ? null : [
                'id' => $rule->public_id,
                'amount' => $rule->amount->jsonSerialize(),
                'is_free' => $rule->amount->isZero(),
                'since' => $rule->effective_from->toIso8601String(),
            ],
            'preview' => $rule === null ? null : $this->preview($type, $rule->amount, $now),
        ];
    }

    /**
     * An example order at {@see self::PREVIEW_SUBTOTAL}, with the delivery tax
     * the tax rules assess on it now.
     *
     * @return array<string, mixed>
     */
    protected function preview(FeeType $type, Money $delivery, CarbonImmutable $now): array
    {
        $subtotal = Money::fromDecimal(self::PREVIEW_SUBTOTAL, $delivery->currency);
        $scope = $type === FeeType::WholesaleDelivery ? FeeType::WholesaleDelivery->value : OrderDeliveryCharges::taxScopeValue();
        $deliveryTax = $this->tax->charge(amount: $delivery, at: $now, scope: TaxScope::Fee, scopeValue: $scope);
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
