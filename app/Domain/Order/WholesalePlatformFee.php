<?php

namespace App\Domain\Order;

use App\Domain\Billing\Actions\ProcessRefund;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Actions\AssertPlatformFeeStands;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\PlatformFee\Actions\SettlePlatformFee;
use App\Domain\PlatformFee\Data\PlatformFeeCharge;
use App\Domain\PlatformFee\Data\PlatformFeePart;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Models\WalletTransaction;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * The Platform fee on a wholesale order (D140): part of what the order comes to, worked
 * out on its products after their discount and paid together with them, the same however
 * the order is paid.
 *
 *   - **Kept with the order from the moment it is placed** ({@see open()}): the rate in
 *     force then, also when that is nothing. An order still awaiting payment when the
 *     rate changes is not paid at the old one ({@see AssertPlatformFeeStands}).
 *   - **Taken when the order is paid** ({@see collected()}). From then on the rate is the
 *     order's own: when its products, quantities, prices or discount change, the fee is
 *     worked out again at it, whatever is set by then ({@see on()}, {@see changed()}).
 *   - **Given back with the money it was part of.** A refund says how much of it is the
 *     fee ({@see whole()}, {@see leaving()}), and that part is recorded as given back
 *     when the refund is paid ({@see ProcessRefund}, {@see returnedWith()}).
 *
 * Delivery, tax, an additional charge and a gateway's own fee are never part of what it is
 * worked out on. An order placed before there was a wholesale fee, and one that only sends
 * a Partner their own stock, have none and never get one.
 *
 * Moves no money itself: call it in the transaction that does, with the order locked.
 */
class WholesalePlatformFee
{
    public function __construct(
        protected SettlePlatformFee $settle,
        protected PlatformFeeRates $rates,
        protected StorefrontProfitCalculator $calculator,
    ) {}

    /** The rate a wholesale order is being placed at, kept with it for good. */
    public function open(Order $order, PlatformFeeCharge $charge): PlatformFee
    {
        /** @var PlatformFee $fee */
        $fee = PlatformFee::create([
            'order_id' => $order->id,
            'business_account_id' => $order->business_account_id,
            'category' => $charge->rate->category,
            'percent' => $charge->rate->charged(),
            'rate_version' => $charge->rate->version,
            'currency_code' => $order->currency_code,
            'base_amount' => $charge->products,
            'amount' => $charge->amount,
            'created_at' => CarbonImmutable::now(),
        ]);

        $order->setRelation('platformFee', $fee);

        return $fee;
    }

    /** What an order still awaiting payment would be charged if it were placed now. */
    public function inForce(Order $order): Money
    {
        return $this->rates->on($this->of($order)->base_amount ?? $this->products($order), PlatformFeeCategory::Wholesale);
    }

    /** What these products are charged on this order, at the rate it was placed at. */
    public function on(Order $order, Money $products): Money
    {
        $fee = $this->of($order);

        return $fee !== null && $products->isPositive()
            ? $products->percentage($fee->percent)
            : Money::zero($products->currency);
    }

    /** The order has been paid, and its fee with it. */
    public function collected(Order $order, Payment $payment): void
    {
        $fee = $this->of($order);

        if ($fee !== null) {
            $this->settle->handle($fee, $fee->payment_method, $fee->base_amount, $fee->amount, PlatformFeeEntry::SETTLED, $payment, $this->debitOf($payment));
        }
    }

    /**
     * The order's products or their prices changed after it was paid. A refund of the
     * difference has already given its own part back; this is what is left to write down.
     *
     * @param  Model  $by  what moved the money: the change's payment, or the change itself
     */
    public function changed(Order $order, Money $products, Model $by): void
    {
        $fee = $this->of($order);

        if ($fee !== null) {
            $this->settle->handle($fee, $fee->payment_method, $products, $this->on($order, $products), PlatformFeeEntry::CHANGED, $by, $by instanceof Payment ? $this->debitOf($by) : null);
        }
    }

    /** The order was cancelled and its money given back: nothing of the fee is left, whatever no refund carried. */
    public function cancelled(Order $order): void
    {
        $fee = $this->of($order);

        if ($fee !== null) {
            $zero = Money::zero(Currency::from($fee->currency_code));
            $this->settle->handle($fee, $fee->payment_method, $zero, $zero, PlatformFeeEntry::CANCELLED, $order);
        }
    }

    /** All of it that still stands, for an order whose whole money goes back. */
    public function whole(Order $order): ?PlatformFeePart
    {
        $fee = $this->of($order);

        return $fee === null ? null : $this->leaving($order, Money::zero(Currency::from($fee->currency_code)));
    }

    /** The part that goes back when only these products are left of the order; null when none does. */
    public function leaving(Order $order, Money $products): ?PlatformFeePart
    {
        $fee = $this->of($order);

        if ($fee === null) {
            return null;
        }

        [$taken, $onProducts] = $this->settle->standing($fee);
        $amount = $taken->minus($this->on($order, $products));

        if (! $amount->isPositive()) {
            return null;
        }

        $gone = $onProducts->minus($products);

        return new PlatformFeePart($fee, $amount, $gone->isPositive() ? $gone : Money::zero($gone->currency));
    }

    /** The same, when these products come back off what is left of the order. */
    public function without(Order $order, Money $back): ?PlatformFeePart
    {
        $fee = $this->of($order);

        return $fee === null ? null : $this->leaving($order, $this->settle->standing($fee)[1]->minus($back));
    }

    /** A refund that carried part of it has been paid. */
    public function returnedWith(RefundRequest $refund, string $cause): void
    {
        $fee = $refund->platformFee;

        if ($fee === null || $refund->platform_fee_amount === null || $refund->platform_fee_base_amount === null) {
            return;
        }

        $part = new PlatformFeePart($fee, $refund->platform_fee_amount, $refund->platform_fee_base_amount);

        // What the business's own wallet got back, when that is where it went: a credit for
        // each kind of money it had paid with, and each carries its share of the fee.
        $credits = WalletTransaction::query()
            ->whereIn('idempotency_key', array_map(fn (BalanceType $kind): string => 'order-refund:'.$refund->public_id.':'.$kind->value, BalanceType::cases()))
            ->orderBy('id')
            ->get();

        if ($credits->isEmpty()) {
            $this->settle->giveBack($part, $cause, $refund);

            return;
        }

        $shares = $part->among(array_values($credits->map(fn (WalletTransaction $credit): Money => $credit->amount)->all()));

        foreach ($shares as $position => $share) {
            if ($share !== null) {
                $this->settle->giveBack($share, $cause, $refund, $credits[$position]?->id);
            }
        }
    }

    protected function of(Order $order): ?PlatformFee
    {
        return $order->source === OrderSource::ErpWholesale ? $order->platformFee : null;
    }

    /** The order's products after their discounts, without any tax inside their price. */
    protected function products(Order $order): Money
    {
        return $order->items()->get()->reduce(
            fn (Money $sum, OrderItem $item): Money => $sum->plus($this->calculator->netSelling($item)),
            Money::zero(Currency::from($order->currency_code)),
        );
    }

    /** The wallet's own entry for a payment made from it, all of it or a part. */
    protected function debitOf(Payment $payment): ?int
    {
        $references = array_filter([$payment->reference, $payment->walletPart()->value('reference')]);

        return WalletTransaction::query()
            ->whereIn('idempotency_key', array_map(fn (string $reference): string => 'order-wallet-payment:'.$reference, $references))
            ->orderBy('id')
            ->value('id');
    }
}
