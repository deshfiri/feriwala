<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Actions\SettleExchangeShare;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\DeliveryChargeKind;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\ProductAcceptance;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\CourierReturnItem;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderDeliveryStatusChange;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderRedelivery;
use App\Domain\Order\ReturnChargeRate;
use App\Domain\Order\WholesalePlatformFee;
use App\Domain\PlatformFee\Data\PlatformFeePart;
use App\Domain\PlatformFee\PlatformFeeTerms;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * What a delivery outcome means in money (D55), worked out from the order's
 * own frozen figures and checked before anything is written.
 *
 * The same figures feed the modal's settlement preview and the recording
 * action, so what staff confirm is exactly what is posted.
 *
 *   - **Delivered, COD**: the original total is history; what was collected and
 *     the adjustment are recorded. The adjustment comes out of the Partner's
 *     profit alone (see {@see StorefrontProfitCalculator}); no charge is raised
 *     here. A profit below zero is charged when the 24-hour hold ends.
 *   - **Partially delivered, paid online** (D67): the same kept quantities; the
 *     customer is refunded what they paid for the goods not kept, through the
 *     refund process (D17). The delivery charge stays paid. A wholesale order's
 *     Platform fee on those goods goes back with them (D140).
 *   - **Partially delivered, COD** (D65): staff say how many units of each line
 *     the customer kept and what was collected. Banij's share is the kept
 *     units' wholesale cost, the delivery charge and its fees; the rest is the
 *     Partner's profit, a shortfall the Partner's to pay (as for a reduced COD
 *     collection). The units not kept carry the return charge.
 *   - **Counted after the courier's word** (D74): the courier reported a partial
 *     delivery, and staff record afterwards what the customer kept. The order
 *     stays partly delivered, so the count may also be nothing (the delivery
 *     charge alone, as below; online, the goods are refunded) or everything, for
 *     less money (nothing comes back, so there is no return charge).
 *   - **Not kept** (delivery charge only, failed, returning, returned): no sales
 *     revenue. The original delivery charge less what the customer paid is a
 *     delivery shortfall. The return charge (the configured share of the
 *     original delivery charge) is payable once the return is confirmed. Both
 *     are put on whoever staff say bears them. There is no default.
 *   - **Paid online**: nothing is collected at the door. The customer already
 *     paid the delivery charge, so there is no shortfall.
 *   - **An exchange's replacement** (D35, amended 2027-01-16): the cash on
 *     delivery is what its customer owes on the exchange — what they kept, on a
 *     partial delivery — and nothing when they paid online or the shop has it.
 *     What was collected settles the Partner's share ({@see SettleExchangeShare}).
 */
class DeliveryOutcomeSettlement
{
    /**
     * Shipped, or out for delivery as one of its updates: the only time staff update
     * a delivery (2026-12-14). It is the stage the order page shows, so an order moved
     * to Shipped counts even before the courier reports picking the parcel up. Once
     * delivered there is nothing to update; a failed delivery comes back through
     * Back from courier.
     */
    public const OPEN = [
        OrderStage::Shipped,
        OrderStage::OutForDelivery,
    ];

    /** Stages before the parcel leaves: "not shipped yet" is the reason given. */
    public const BEFORE_SHIPPING = [
        OrderStage::Pending,
        OrderStage::Confirmed,
        OrderStage::Processing,
        OrderStage::Packed,
    ];

    public function __construct(
        protected StorefrontProfitCalculator $profits,
        protected ReturnChargeRate $rate,
        protected PlatformFeeTerms $platformFeeTerms,
        protected WholesalePlatformFee $wholesaleFee,
    ) {}

    /**
     * @return array{
     *     outcome: DeliveryOutcome, delivery_status: OrderDeliveryStatus, payment_method: string,
     *     original_cod: Money, collected_cod: Money|null, cod_adjustment: Money, adjustment_reason: string|null,
     *     original_delivery: Money, delivery_collected: Money|null, delivery_shortfall: Money,
     *     product_acceptance: ProductAcceptance|null, kept_quantities: array<int, int>|null, customer_refund: Money|null,
     *     customer_refund_fee: PlatformFeePart|null, return_status: ReturnProgress,
     *     return_percent: string|null, return_charge: Money, return_charge_payable: bool,
     *     responsibility: ChargeResponsibility|null, split: array<string, Money>,
     *     charges: list<array{kind: DeliveryChargeKind, party: ChargeParty, amount: Money}>,
     *     preview: array<string, Money|string|null>
     * }
     */
    public function plan(Order $order, DeliveryOutcomeSubmission $submission): array
    {
        $currency = Currency::from($order->currency_code);
        $zero = Money::zero($currency);
        $outcome = $submission->outcome;
        $online = $order->payment?->gateway !== null;
        // A replacement's cash on delivery is what its customer owes on the exchange, not its
        // order total: nothing when they paid online or the shop collected it (D35, amended 2027-01-16).
        $exchangeCod = $order->source === OrderSource::Exchange ? app(SettleExchangeShare::class)->codDue($order) : null;
        $codTotal = $exchangeCod ?? $order->total;
        $originalCod = $online ? $zero : $codTotal;

        // Booked is not shipped: the courier has not taken the parcel yet, unless
        // staff have moved the order to Shipped, which hands it over.
        if (in_array($order->delivery_status, [OrderDeliveryStatus::NotShipped, OrderDeliveryStatus::CourierAssigned], true) && ! self::isOpen($order)) {
            throw new InvalidArgumentException(__('delivery_outcome.refused.not_shipped'));
        }

        // An order paid online is collected by its payment: nothing at the door.
        if ($online && $submission->collectedCod?->isPositive() === true) {
            throw new InvalidArgumentException(__('delivery_outcome.refused.online_no_cod'));
        }

        $collectedCod = null;
        $adjustment = $zero;
        $reason = trim((string) $submission->adjustmentReason) ?: null;

        if ($outcome === DeliveryOutcome::Delivered && ! $online) {
            $collectedCod = $submission->collectedCod ?? $codTotal;

            if ($collectedCod->isNegative() || $collectedCod->greaterThan($codTotal)) {
                throw new InvalidArgumentException(__('delivery_outcome.refused.collected_out_of_range', ['total' => $codTotal->toDecimal()]));
            }

            $adjustment = $codTotal->minus($collectedCod);

            if ($adjustment->isPositive() && $reason === null) {
                throw new InvalidArgumentException(__('delivery_outcome.refused.adjustment_reason_required'));
            }
        }

        $originalDelivery = $order->delivery;
        $notKept = $outcome->isUndelivered() && ! $this->wasDelivered($order);

        /*
         * A partial delivery (D65): the customer kept some units and paid for
         * them at the door. Banij takes the kept units' wholesale cost, the
         * delivery charge and its fees out of what was collected; the rest is
         * the Partner's profit, and a shortfall is the Partner's to pay. The
         * units not kept come back and carry the return charge.
         */
        // Without kept quantities a partial delivery's charges keep their earlier
        // meaning: nothing kept, delivery charge only. Its profit waits (D74).
        $partial = $outcome === DeliveryOutcome::PartiallyDelivered && $notKept && $submission->keptQuantities !== [];
        $kept = null;
        $returned = null;
        $customerRefund = null;
        // The part of that refund which is a wholesale order's Platform fee (D140).
        $refundedFee = null;

        if ($partial) {
            [$kept, $returned] = $this->keptQuantities($order, $submission->keptQuantities);
        }

        // Only an order already partly delivered is counted as nothing, or as everything (D74).
        $nothingKept = $kept !== null && array_sum($kept) === 0;
        $everythingKept = $kept !== null && $returned === [];

        // Nothing was sold, so what was paid is for the delivery, and is said outright:
        // whatever is missing of it is charged, and a count is recorded only once.
        if ($nothingKept && ! $online && ($submission->deliveryChargeCollected === null || $submission->collectedCod !== null)) {
            throw new InvalidArgumentException(__('delivery_outcome.refused.count_delivery_paid_required'));
        }

        if ($nothingKept && $online) {
            // The goods and their tax; the delivery charge they paid stays paid (D67).
            $customerRefund = $order->items->reduce(
                fn (Money $sum, OrderItem $item) => $sum->plus($this->profits->netSelling($item))->plus($item->tax)->plus($item->tax_included),
                $zero,
            );
            $refundedFee = $this->wholesaleFee->whole($order);
        } elseif ($partial && $online) {
            // Paid online (D67): nothing is collected at the door. The customer is
            // refunded what they paid for the goods they did not keep; the delivery
            // charge they paid covers delivery, and nothing paid is asked for again.
            $keptGoods = $this->profits->totals($order, $this->profits->lines($order, $returned), null, $zero);
            $customerRefund = $this->profits->totals($order, $this->profits->lines($order, []), null, $zero)['selling']->minus($keptGoods['selling']);
            $refundedFee = $this->wholesaleFee->leaving($order, $keptGoods['goods']);
        } elseif ($partial && ! $nothingKept) {
            $keptTotal = $exchangeCod !== null
                ? (app(SettleExchangeShare::class)->codDue($order, $returned) ?? $zero)
                : $this->profits->totals($order, $this->profits->lines($order, $returned), null, $zero)['selling'];
            $collectedCod = $submission->collectedCod ?? $keptTotal;

            if ($collectedCod->isNegative() || $collectedCod->greaterThan($keptTotal)) {
                throw new InvalidArgumentException(__('delivery_outcome.refused.partial_collected_out_of_range', ['total' => $keptTotal->toDecimal()]));
            }

            $adjustment = $keptTotal->minus($collectedCod);

            if ($adjustment->isPositive() && $reason === null) {
                throw new InvalidArgumentException(__('delivery_outcome.refused.adjustment_reason_required'));
            }
        }

        if ($customerRefund !== null && $refundedFee !== null) {
            $customerRefund = $customerRefund->plus($refundedFee->amount);
        }

        // A replacement's delivery is in what its customer owes on the exchange, never on
        // the order itself (D35).
        if ($nothingKept && ! $online) {
            $originalDelivery = $this->deliveryToCollect($order);
        }

        $deliveryCollected = null;
        $shortfall = $zero;
        $returnStatus = ReturnProgress::NotApplicable;
        $percent = null;
        $returnCharge = $zero;
        $payable = false;

        // With everything kept nothing comes back: no return, and no charge for one.
        if ($notKept && ! $everythingKept) {
            // A partial delivery's delivery charge is inside what was collected.
            if (! $partial || $nothingKept) {
                $deliveryCollected = $online ? $originalDelivery : ($submission->deliveryChargeCollected ?? $zero);

                if ($deliveryCollected->isNegative() || $deliveryCollected->greaterThan($originalDelivery)) {
                    throw new InvalidArgumentException(__('delivery_outcome.refused.delivery_collected_out_of_range', ['charge' => $originalDelivery->toDecimal()]));
                }

                if ($outcome === DeliveryOutcome::DeliveryChargeCollected && ! $deliveryCollected->isPositive()) {
                    throw new InvalidArgumentException(__('delivery_outcome.refused.delivery_charge_not_collected'));
                }

                $shortfall = $originalDelivery->minus($deliveryCollected);
            }

            $returnStatus = match ($outcome) {
                DeliveryOutcome::Returned => ReturnProgress::Confirmed,
                DeliveryOutcome::ReturnInProgress => ReturnProgress::Pending,
                default => $submission->returnStatus === ReturnProgress::Confirmed || ($partial && $this->parcelIsBack($order)) ? ReturnProgress::Confirmed : ReturnProgress::Pending,
            };

            // A share of the delivery charge, or the fixed amount (D55, amended 2026-12-14).
            $percent = $this->rate->isPercent() ? $this->rate->percent() : null;
            $returnCharge = $this->rate->chargeFor($order->delivery);
            $payable = $returnStatus === ReturnProgress::Confirmed;
        }

        $due = [];

        if ($shortfall->isPositive()) {
            $due[] = [DeliveryChargeKind::DeliveryShortfall, $shortfall];
        }

        if ($payable && $returnCharge->isPositive()) {
            $due[] = [DeliveryChargeKind::ReturnCharge, $returnCharge];
        }

        $total = array_reduce($due, fn (Money $sum, array $item) => $sum->plus($item[1]), $zero);
        $responsibility = $submission->responsibility;
        $split = [];
        $charges = [];

        if ($total->isPositive()) {
            if ($responsibility === null) {
                throw new InvalidArgumentException(__('delivery_outcome.refused.responsibility_required', ['amount' => $total->toDecimal()]));
            }

            $split = $this->split($responsibility, $submission->split, $total);
            $charges = $this->allocate($due, $split);
        }

        return [
            'outcome' => $outcome,
            'delivery_status' => $outcome->deliveryStatus(),
            'payment_method' => $online ? 'online' : 'cod',
            'original_cod' => $originalCod,
            'collected_cod' => $collectedCod,
            'cod_adjustment' => $adjustment,
            'adjustment_reason' => $adjustment->isPositive() ? $reason : null,
            'original_delivery' => $originalDelivery,
            'delivery_collected' => $deliveryCollected,
            'delivery_shortfall' => $shortfall,
            'product_acceptance' => match (true) {
                $everythingKept => ProductAcceptance::Accepted,
                $partial && ! $nothingKept => ProductAcceptance::Partial,
                $notKept => ProductAcceptance::Refused,
                $outcome->isDelivered() => ProductAcceptance::Accepted,
                default => null,
            },
            'kept_quantities' => $kept,
            'customer_refund' => $customerRefund,
            'customer_refund_fee' => $refundedFee,
            'return_status' => $returnStatus,
            'return_percent' => $percent,
            'return_charge' => $returnCharge,
            'return_charge_payable' => $payable,
            // Kept whenever the parcel comes back, even with nothing owed yet: the
            // return charge is billed to this party when the parcel is received.
            'responsibility' => ($total->isPositive() || ($notKept && ! $everythingKept)) ? $responsibility : null,
            'split' => $split,
            'charges' => $charges,
            'preview' => [
                ...$this->preview($order, $outcome, $online, $collectedCod, $adjustment, $deliveryCollected, $returnCharge, $payable, $charges, $zero, $returned),
                'customer_refund' => $customerRefund,
            ],
        ];
    }

    /**
     * What a partial delivery kept, line by line, checked against the order:
     * every line answered, none above what was sent, something kept and
     * something not — unless the order is partly delivered already (D74), when
     * the count may be nothing or everything, and never more than is left of
     * what has come back by then.
     *
     * @param  array<string, int>  $given  by order line public id
     * @return array{0: array<int, int>, 1: array<int, int>} kept by line id, returned by line id
     */
    protected function keptQuantities(Order $order, array $given): array
    {
        $kept = [];
        $returned = [];
        $sent = 0;
        $keptTotal = 0;
        $counting = $order->delivery_status === OrderDeliveryStatus::PartiallyDelivered;
        $back = $counting ? $this->unitsBackFromCourier($order) : [];

        foreach ($order->items as $item) {
            $value = $given[$item->public_id] ?? null;

            if ($value === null) {
                throw new InvalidArgumentException(__('delivery_outcome.refused.partial_kept_required'));
            }

            if ($value < 0 || $value > $item->quantity) {
                throw new InvalidArgumentException(__('delivery_outcome.refused.partial_kept_out_of_range', ['product' => $item->product_name, 'quantity' => $item->quantity]));
            }

            if (($cameBack = $back[$item->id] ?? 0) > 0 && $value > $item->quantity - $cameBack) {
                throw new InvalidArgumentException(__('delivery_outcome.refused.partial_kept_after_return', ['product' => $item->product_name, 'back' => $cameBack, 'quantity' => max(0, $item->quantity - $cameBack)]));
            }

            $kept[$item->id] = $value;
            $sent += $item->quantity;
            $keptTotal += $value;

            if ($item->quantity - $value > 0) {
                $returned[$item->id] = $item->quantity - $value;
            }
        }

        if ($keptTotal === 0 && ! $counting) {
            throw new InvalidArgumentException(__('delivery_outcome.refused.partial_nothing_kept'));
        }

        if ($keptTotal >= $sent && ! $counting) {
            throw new InvalidArgumentException(__('delivery_outcome.refused.partial_everything_kept'));
        }

        return [$kept, $returned];
    }

    /**
     * What the customer was to pay at the door for the delivery alone, when they keep
     * nothing: the order's own delivery charge, or on an exchange's replacement the
     * part of it the customer bears (D35).
     */
    public function deliveryToCollect(Order $order): Money
    {
        if ($order->source !== OrderSource::Exchange) {
            return $order->delivery;
        }

        return app(SettleExchangeShare::class)->codDue($order, $order->items->pluck('quantity', 'id')->all()) ?? $order->delivery;
    }

    /** Whether a partly delivered parcel was received back before its count was recorded. */
    protected function parcelIsBack(Order $order): bool
    {
        return $order->delivery_status === OrderDeliveryStatus::PartiallyDelivered && $this->receivedBack($order)->exists();
    }

    /**
     * What was received back from the courier since the parcel last went out: an
     * earlier attempt's parcel says nothing about this one (D56).
     *
     * @return Builder<CourierReturn>
     */
    protected function receivedBack(Order $order): Builder
    {
        $lastSent = OrderRedelivery::query()->where('order_id', $order->id)->max('created_at');

        return CourierReturn::query()
            ->where('order_id', $order->id)
            ->where('status', CourierReturnStatus::Received->value)
            ->when($lastSent !== null, fn (Builder $query) => $query->where('opened_at', '>=', $lastSent));
    }

    /**
     * Units received back from the courier, good or damaged, by order line id.
     *
     * @return array<int, int>
     */
    protected function unitsBackFromCourier(Order $order): array
    {
        return CourierReturnItem::query()
            ->whereIn('courier_return_id', $this->receivedBack($order)->select('id'))
            ->get(['order_item_id', 'restocked_quantity', 'damaged_quantity'])
            ->groupBy('order_item_id')
            ->map(fn ($lines) => (int) $lines->sum(fn (CourierReturnItem $line) => $line->restocked_quantity + $line->damaged_quantity))
            ->all();
    }

    /** Whether the order is shipped and on its way, so staff may update its delivery. */
    public static function isOpen(Order $order): bool
    {
        return in_array(OrderStage::of($order), self::OPEN, true);
    }

    /**
     * Why staff may not update this order's delivery now, or null when they may.
     *
     * Anything but Shipped or Out for delivery is refused, on hold included: not
     * shipped yet before the parcel leaves, and otherwise nothing to update. The
     * one exception is a partial delivery whose kept units nobody has recorded
     * (D74): the courier's word alone never says how many.
     * Only staff's update is held to this; a COD correction, a return received
     * and a reversal still work the settlement out again through {@see plan()}.
     */
    public static function refusal(Order $order): ?string
    {
        $stage = OrderStage::of($order);

        if (in_array($stage, self::OPEN, true) || OrderDeliveryOutcome::awaitsCount($order)) {
            return null;
        }

        return in_array($stage, self::BEFORE_SHIPPING, true)
            ? __('delivery_outcome.refused.not_shipped')
            : __('delivery_outcome.refused.settled');
    }

    /** Whether the order was ever delivered: a later return is a D35 case, not this. */
    public function wasDelivered(Order $order): bool
    {
        return OrderDeliveryStatusChange::query()
            ->where('order_id', $order->id)
            ->where('new_status', OrderDeliveryStatus::Delivered->value)
            ->exists();
    }

    /**
     * Each party's part of the total, exact.
     *
     * @param  array<string, Money>  $given
     * @return array<string, Money>
     */
    public function split(ChargeResponsibility $responsibility, array $given, Money $total): array
    {
        if ($party = $responsibility->party()) {
            return [$party->value => $total];
        }

        $parts = [];
        $sum = Money::zero($total->currency);

        foreach ($given as $party => $amount) {
            if (ChargeParty::tryFrom($party) === null || $amount->isNegative()) {
                throw new InvalidArgumentException(__('delivery_outcome.refused.split_invalid'));
            }

            if ($amount->isPositive()) {
                $parts[$party] = $amount;
                $sum = $sum->plus($amount);
            }
        }

        if (! $sum->equals($total)) {
            throw new InvalidArgumentException(__('delivery_outcome.refused.split_must_add_up', ['total' => $total->toDecimal(), 'sum' => $sum->toDecimal()]));
        }

        return $parts;
    }

    /**
     * Spread each party's part over what is due: the delivery shortfall first,
     * then the return charge. Exact; nothing is rounded.
     *
     * @param  list<array{0: DeliveryChargeKind, 1: Money}>  $due
     * @param  array<string, Money>  $split
     * @return list<array{kind: DeliveryChargeKind, party: ChargeParty, amount: Money}>
     */
    protected function allocate(array $due, array $split): array
    {
        $charges = [];
        $remaining = array_map(fn (array $item) => [$item[0], $item[1]], $due);

        foreach ($split as $party => $part) {
            foreach ($remaining as $index => [$kind, $left]) {
                if (! $part->isPositive()) {
                    break;
                }

                if (! $left->isPositive()) {
                    continue;
                }

                $take = $part->greaterThan($left) ? $left : $part;
                $charges[] = ['kind' => $kind, 'party' => ChargeParty::from($party), 'amount' => $take];
                $remaining[$index][1] = $left->minus($take);
                $part = $part->minus($take);
            }
        }

        return $charges;
    }

    /**
     * The settlement preview staff review before confirming.
     *
     * @param  list<array{kind: DeliveryChargeKind, party: ChargeParty, amount: Money}>  $charges
     * @param  array<int, int>|null  $returned  a partial delivery's units not kept, by order line id
     * @return array<string, Money|string|null>
     */
    protected function preview(Order $order, DeliveryOutcome $outcome, bool $online, ?Money $collectedCod, Money $adjustment, ?Money $deliveryCollected, Money $returnCharge, bool $payable, array $charges, Money $zero, ?array $returned = null): array
    {
        $partnerCharges = array_reduce(
            array_filter($charges, fn (array $charge) => $charge['party'] === ChargeParty::Partner),
            fn (Money $sum, array $charge) => $sum->plus($charge['amount']),
            $zero,
        );

        // The Platform fee it is under, or on one paid before that the COD charge: never
        // both (D140), and no line for a fee of nothing.
        $terms = $this->platformFeeTerms->of($order->isExchange() ? $order->originalOrder : $order);
        $platformFee = null;
        $productCost = $zero;
        $codCharge = $terms === null ? $zero : null;
        $gatewayFee = $zero;
        $otherCharges = $zero;
        $profit = null;
        $collected = $online ? ($order->paidWithOrder() ?? $order->total) : ($collectedCod ?? $deliveryCollected ?? $zero);

        if (($outcome->isDelivered() || $returned !== null) && $order->source === OrderSource::Website) {
            $totals = $this->profits->totals($order, $this->profits->lines($order, $returned), null, $adjustment);
            $productCost = $totals['cost'] ?? $zero;
            $platformFee = $totals['platform_fee']->isPositive() ? $totals['platform_fee'] : null;
            $codCharge = $terms === null ? $totals['cod_charge'] : null;
            $gatewayFee = $totals['gateway_fee'];
            $otherCharges = $totals['fees'];
            $profit = $totals['profit'];
        }

        $pending = $this->pendingDeductions($order, $zero);
        $partnerProfit = $profit ?? $zero;

        return [
            'total_collected' => $collected,
            'product_cost' => $productCost,
            'delivery_charge' => $order->delivery,
            'return_charge' => $payable ? $returnCharge : $zero,
            'platform_fee' => $platformFee,
            'cod_charge' => $codCharge,
            'gateway_fee' => $gatewayFee,
            'other_charges' => $otherCharges,
            'cod_adjustment' => $adjustment,
            'partner_profit' => $profit,
            'partner_payable' => $partnerCharges->plus($partnerProfit->isNegative() ? $partnerProfit->negated() : $zero),
            'pending_deductions' => $pending,
            'final_settlement' => $partnerProfit->minus($partnerCharges),
        ];
    }

    /** What the Partner already owes and has not paid, across every order. */
    protected function pendingDeductions(Order $order, Money $zero): Money
    {
        return app(PartnerOwed::class)->total($order->business_account_id, $zero->currency);
    }
}
