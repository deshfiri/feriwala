<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\DeliveryChargeKind;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderRedelivery;
use App\Domain\Order\Queries\DeliveryOutcomeSettlement;
use App\Models\User;
use App\Support\Money\Money;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Staff confirm what happened to a shipped order, and what it cost (D55).
 *
 * In one transaction, under the order's lock:
 *
 *   1. the figures are worked out again by {@see DeliveryOutcomeSettlement}
 *      and checked against the order;
 *   2. the delivery status moves to the outcome's status, one legal step at a
 *      time, through the same action every other status change uses;
 *   3. the outcome is written as the order's next revision;
 *   4. the charges are brought in line with it. A charge the previous revision
 *      raised that no longer stands is reversed; a new one is posted. A charge
 *      that is unchanged is left alone, so a correction that changes nothing
 *      moves no money.
 *
 * Then the order's Storefront profit is worked out again: a delivered COD
 * order's profit follows what was actually collected.
 */
class RecordDeliveryOutcome
{
    /** Delivery outcome charges that a revision owns; a profit's COD shortfall is not one. */
    private const OUTCOME_KINDS = [DeliveryChargeKind::DeliveryShortfall, DeliveryChargeKind::ReturnCharge];

    private const NEVER_ON_THE_WAY = [
        OrderDeliveryStatus::Delivered,
        OrderDeliveryStatus::PartiallyDelivered,
        OrderDeliveryStatus::Cancelled,
        OrderDeliveryStatus::OnHold,
        OrderDeliveryStatus::Refunded,
    ];

    public function __construct(
        protected DatabaseManager $database,
        protected DeliveryOutcomeSettlement $settlement,
        protected AdvanceOrderDeliveryStatus $advance,
        protected PostDeliveryCharge $post,
        protected ReverseDeliveryCharge $reverse,
        protected SettleStorefrontProfit $profits,
        protected RecordAuditLog $audit,
        protected TrackCourierReturn $courierReturns,
        protected MarkPartnerStockSold $partnerStockSold,
        protected RequestPartialDeliveryRefund $partialRefunds,
        protected SettleExchangeShare $exchangeShares,
    ) {}

    /**
     * @param  bool  $updating  staff update the delivery from the order or the list, which is
     *                          held to {@see DeliveryOutcomeSettlement::refusal()}; a COD
     *                          correction or a parcel received works it out again whenever
     */
    public function handle(User $actor, Order $order, DeliveryOutcomeSubmission $submission, bool $updating = false): OrderDeliveryOutcome
    {
        // Checked before the lock too, so a mistake is refused without waiting on it.
        $this->settlement->plan($order, $submission);

        $firstCount = false;

        $outcome = $this->database->transaction(function () use ($actor, $order, $submission, $updating, &$firstCount) {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            // Somebody else may have recorded it while this one waited for the lock.
            if ($updating && ($refusal = DeliveryOutcomeSettlement::refusal($locked)) !== null) {
                throw new InvalidArgumentException($refusal);
            }

            // Counted after the courier's word (D74): whether its parcel is back yet
            // decides the return charge, so nobody may receive it meanwhile.
            if ($locked->delivery_status === OrderDeliveryStatus::PartiallyDelivered) {
                CourierReturn::query()->where('order_id', $locked->id)->lockForUpdate()->get(['id']);
            }

            $plan = $this->settlement->plan($locked, $submission);
            // This save says what was kept, and nothing before it did.
            $firstCount = $plan['kept_quantities'] !== null && OrderDeliveryOutcome::awaitsCount($locked);
            $before = $locked->delivery_status;
            $reason = trim((string) ($submission->remarks ?? '')) ?: $plan['outcome']->label();

            // Refunded while its parcel was still on the way back (D56): that is where the
            // order ends, and only the return is confirmed.
            $steps = $before === OrderDeliveryStatus::Refunded && $plan['outcome']->isUndelivered() ? [] : $this->path($before, $plan['delivery_status']);

            foreach ($steps as $step) {
                $this->advance->handle($locked->refresh(), $step, $actor, $reason, endingAt: $plan['delivery_status']);
            }

            $previous = OrderDeliveryOutcome::query()->where('order_id', $locked->id)->orderByDesc('revision')->lockForUpdate()->first();

            /** @var OrderDeliveryOutcome $outcome */
            $outcome = OrderDeliveryOutcome::create([
                'order_id' => $locked->id,
                'revision' => ($previous->revision ?? 0) + 1,
                // Which delivery attempt this is about (D56): one more than the resends so far.
                'attempt' => OrderRedelivery::currentAttempt($locked),
                'supersedes_id' => $previous?->id,
                'outcome' => $plan['outcome'],
                'delivery_status_before' => $before,
                'delivery_status_after' => $locked->refresh()->delivery_status,
                'payment_method' => $plan['payment_method'],
                'currency_code' => $locked->currency_code,
                'original_cod_amount' => $plan['original_cod'],
                'collected_cod_amount' => $plan['collected_cod'],
                'cod_adjustment_amount' => $plan['cod_adjustment'],
                'adjustment_reason' => $plan['adjustment_reason'],
                'original_delivery_charge' => $plan['original_delivery'],
                'delivery_charge_collected' => $plan['delivery_collected'],
                'product_acceptance' => $plan['product_acceptance'],
                'kept_quantities' => $plan['kept_quantities'],
                'return_status' => $plan['return_status'],
                'return_charge_percent' => $plan['return_percent'],
                'return_charge_amount' => $plan['return_charge'],
                'responsibility' => $plan['responsibility'],
                'responsibility_split' => $plan['split'] === [] ? null : array_map(fn (Money $amount) => $amount->toDecimal(), $plan['split']),
                'courier_reference' => trim((string) $submission->courierReference) ?: null,
                'remarks' => trim((string) $submission->remarks) ?: null,
                'evidence_path' => $submission->evidencePath,
                'source' => OrderDeliveryOutcome::SOURCE_STAFF,
                'actor_id' => $actor->id,
                'created_at' => now(),
            ]);

            [$posted, $reversed] = $this->reconcileCharges($locked, $outcome, $plan['charges'], $actor);

            // A partial delivery (D65): the kept units are sold, and only the rest is expected back.
            if ($plan['kept_quantities'] !== null) {
                $returned = $outcome->returnedQuantities($locked->refresh()->load('items'));
                $this->courierReturns->expectOnly($locked, $returned);
                $this->partnerStockSold->kept($locked, $plan['kept_quantities']);
            }

            // Paid online (D67): the customer is refunded the goods they did not keep. Once
            // for a count: the same one again, as when its parcel is received, asks for nothing.
            $sameCount = $previous !== null && $previous->attempt === $outcome->attempt && $previous->kept_quantities == $outcome->kept_quantities;

            if ($plan['customer_refund']?->isPositive() === true && ! $sameCount) {
                $this->partialRefunds->handle($actor, $locked, $plan['customer_refund'], $plan['customer_refund_fee']);
            }

            $this->audit->handle(new AuditEntry(
                action: 'order.delivery_outcome_recorded',
                actorId: $actor->id,
                auditableType: Order::class,
                auditableId: $locked->id,
                before: [
                    'delivery_status' => $before->value,
                    'revision' => $previous?->revision,
                    'outcome' => $previous?->outcome->value,
                    'collected_cod' => $previous?->collected_cod_amount?->toDecimal(),
                    'delivery_charge_collected' => $previous?->delivery_charge_collected?->toDecimal(),
                ],
                after: [
                    'order' => $locked->reference,
                    'delivery_status' => $outcome->delivery_status_after->value,
                    'revision' => $outcome->revision,
                    'outcome' => $outcome->outcome->value,
                    'original_cod' => $outcome->original_cod_amount->toDecimal(),
                    'collected_cod' => $outcome->collected_cod_amount?->toDecimal(),
                    'cod_adjustment' => $outcome->cod_adjustment_amount->toDecimal(),
                    'adjustment_reason' => $outcome->adjustment_reason,
                    'delivery_charge_collected' => $outcome->delivery_charge_collected?->toDecimal(),
                    'return_status' => $outcome->return_status->value,
                    'return_charge' => $outcome->return_charge_amount->toDecimal(),
                    'responsibility' => $outcome->responsibility?->value,
                    'courier_reference' => $outcome->courier_reference,
                    'charges_posted' => $posted,
                    'charges_reversed' => $reversed,
                ],
                accountId: $locked->business_account_id,
                module: PermissionModule::Order->value,
                isSensitive: $outcome->cod_adjustment_amount->isPositive() || $posted !== [] || $reversed !== [],
            ));

            return $outcome;
        });

        $this->profits->sync($order->refresh());

        // Credited on the whole order before anybody counted, and what was kept earned
        // more than that (a product sold at a loss came back): the rest is paid (D74).
        if ($firstCount) {
            $this->profits->topUp($order, 'What the customer kept was recorded after the profit was credited.');
        }

        // An exchange's share waits for the count too (D74): recorded without a
        // delivery move, nothing else would tell it.
        if ($order->source === OrderSource::Exchange && $order->exchange_return_id !== null) {
            $firstCount
                ? $this->exchangeShares->counted($order->exchange_return_id)
                : $this->exchangeShares->settle($order->exchange_return_id);
        }

        return $outcome;
    }

    /**
     * Bring the order's live outcome charges in line with the new revision.
     *
     * @param  list<array{kind: DeliveryChargeKind, party: ChargeParty, amount: Money}>  $wanted
     * @return array{0: list<string>, 1: list<string>} the public ids posted and reversed
     */
    protected function reconcileCharges(Order $order, OrderDeliveryOutcome $outcome, array $wanted, User $actor): array
    {
        // Only this attempt's charges are open to correction; an earlier failed
        // attempt's stand once the order has been sent again (D56).
        $live = OrderDeliveryCharge::query()
            ->where('order_id', $order->id)
            ->where('entry_type', OrderDeliveryCharge::CHARGE)
            ->whereIn('kind', array_map(fn (DeliveryChargeKind $kind) => $kind->value, self::OUTCOME_KINDS))
            ->whereIn('order_delivery_outcome_id', OrderDeliveryOutcome::query()
                ->where('order_id', $order->id)
                ->where('attempt', $outcome->attempt)
                ->select('id'))
            ->get()
            ->filter(fn (OrderDeliveryCharge $charge) => $charge->isLive())
            ->values();

        $posted = [];
        $reversed = [];
        $keep = [];

        foreach ($wanted as $index => $charge) {
            $match = $live->first(fn (OrderDeliveryCharge $existing) => ! in_array($existing->id, $keep, true)
                && $existing->kind === $charge['kind']
                && $existing->party === $charge['party']
                && $existing->amount->equals($charge['amount']));

            if ($match !== null) {
                $keep[] = $match->id;
                unset($wanted[$index]);
            }
        }

        foreach ($live as $charge) {
            if (! in_array($charge->id, $keep, true)) {
                $reversal = $this->reverse->handle($charge, __('delivery_outcome.reason.corrected', ['revision' => $outcome->revision]), $actor);

                if ($reversal !== null) {
                    $reversed[] = $charge->public_id;
                }
            }
        }

        foreach ($wanted as $charge) {
            $row = $this->post->handle(
                order: $order,
                kind: $charge['kind'],
                party: $charge['party'],
                amount: $charge['amount'],
                reason: __('delivery_outcome.reason.charge', ['outcome' => $outcome->outcome->label(), 'order' => $order->reference]),
                outcome: $outcome,
                actor: $actor,
            );

            if ($row !== null) {
                $posted[] = $row->public_id;
            }
        }

        return [$posted, $reversed];
    }

    /**
     * The shortest run of legal delivery moves from one status to another.
     *
     * @return list<OrderDeliveryStatus>
     */
    public function path(OrderDeliveryStatus $from, OrderDeliveryStatus $to): array
    {
        if ($from === $to) {
            return [];
        }

        // Shortest first: try every route of one step, then two, and so on.
        for ($depth = 1; $depth <= count(OrderDeliveryStatus::cases()); $depth++) {
            if (($route = $this->route($from, $to, $depth)) !== null) {
                return $route;
            }
        }

        throw new InvalidArgumentException(__('delivery_outcome.refused.no_route', [
            'from' => $from->label(),
            'to' => $to->label(),
        ]));
    }

    /**
     * A route of exactly `$depth` legal moves, or null.
     *
     * @return list<OrderDeliveryStatus>|null
     */
    protected function route(OrderDeliveryStatus $from, OrderDeliveryStatus $to, int $depth): ?array
    {
        foreach ($from->transitionsTo() as $next) {
            if ($next === $to) {
                if ($depth === 1) {
                    return [$next];
                }

                continue;
            }

            // Never pass through a state that claims something happened:
            // delivered, cancelled, on hold or refunded are only ever the end.
            if ($depth === 1 || in_array($next, self::NEVER_ON_THE_WAY, true)) {
                continue;
            }

            if (($rest = $this->route($next, $to, $depth - 1)) !== null) {
                return [$next, ...$rest];
            }
        }

        return null;
    }
}
