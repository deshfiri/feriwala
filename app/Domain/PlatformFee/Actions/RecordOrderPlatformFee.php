<?php

namespace App\Domain\PlatformFee\Actions;

use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Keep the Platform fee a partner website's order is placed under (D140): its own
 * rate, the other payment method's, and what it comes to on the products as they
 * were bought. Called once, in the transaction that places the order.
 */
class RecordOrderPlatformFee
{
    public function __construct(
        protected PlatformFeeRates $rates,
        protected StorefrontProfitCalculator $calculator,
    ) {}

    /**
     * @param  string  $paymentMethod  {@see PlatformFeeCategory::COD} or {@see PlatformFeeCategory::ONLINE}
     */
    public function handle(Order $order, string $paymentMethod): PlatformFee
    {
        $category = PlatformFeeCategory::forPartnerSelling($paymentMethod);
        $rates = $this->rates->all();
        $rate = $rates[$category->value];
        $other = $rates[$category->otherWayOfPaying()->value];

        $products = $order->items()->get()->reduce(
            fn (Money $sum, OrderItem $item): Money => $sum->plus($this->calculator->netSelling($item)),
            Money::zero(Currency::from($order->currency_code)),
        );

        $fee = PlatformFee::create([
            'order_id' => $order->id,
            'business_account_id' => $order->business_account_id,
            'category' => $category,
            'payment_method' => $category->paymentMethod(),
            'percent' => $rate->charged(),
            'rate_version' => $rate->version,
            'other_category' => $other->category,
            'other_percent' => $other->charged(),
            'other_rate_version' => $other->version,
            'currency_code' => $order->currency_code,
            'base_amount' => $products,
            'amount' => $products->percentage($rate->charged()),
            'created_at' => CarbonImmutable::now(),
        ]);

        $order->setRelation('platformFee', $fee);

        return $fee;
    }
}
