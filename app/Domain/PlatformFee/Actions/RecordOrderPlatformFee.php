<?php

namespace App\Domain\PlatformFee\Actions;

use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\PlatformFee\PlatformFeeTerms;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use RuntimeException;

/**
 * Keep the Platform fee an order is under, for good (D140): its own rate, the other
 * payment method's, and what it came to. No rate set later reaches it.
 *
 * Called when the order is paid: one paid online once its customer's payment is
 * verified, one paid on delivery in the transaction that settles its profit, and one
 * paid to the Partner's own gateway with the receivable its fee is a line of. An order
 * that has its record keeps it.
 */
class RecordOrderPlatformFee
{
    public function __construct(
        protected PlatformFeeTerms $terms,
        protected StorefrontProfitCalculator $calculator,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  Money|null  $products  what the fee is on, where that is already known; otherwise every product of the order
     * @param  string|null  $paidWith  how it is paid, for an order whose payment does not say yet
     * @return PlatformFee|null null when the order has none
     */
    public function handle(Order $order, ?Money $products = null, ?string $paidWith = null): ?PlatformFee
    {
        $fee = $this->terms->of($order, $paidWith);

        if ($fee === null || $fee->exists) {
            return $fee;
        }

        $products ??= $order->items()->get()->reduce(
            fn (Money $sum, OrderItem $item): Money => $sum->plus($this->calculator->netSelling($item)),
            Money::zero(Currency::from($order->currency_code)),
        );

        $fee->forceFill([
            'base_amount' => $products,
            'amount' => $products->percentage($fee->percent),
            'created_at' => CarbonImmutable::now(),
        ]);

        try {
            $this->database->transaction(fn () => $fee->save());
        } catch (UniqueConstraintViolationException) {
            // The sale and an exchange of it, settled in the same moment: the first
            // one's stands. Only a rate changed between the two makes them differ,
            // and then this one is worked out again.
            $kept = PlatformFee::query()->where('order_id', $order->id)->firstOrFail();

            if ($kept->rate_version !== $fee->rate_version) {
                throw new RuntimeException("The Platform fee of order {$order->reference} was settled at another rate meanwhile.");
            }

            $order->setRelation('platformFee', $kept);

            return $kept;
        }

        return $fee;
    }
}
