<?php

namespace App\Domain\Risk;

use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Risk\Enums\RiskHoldState;
use App\Domain\Risk\Enums\RiskLevel;
use App\Domain\Risk\Models\OrderRiskAssessment;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;

/**
 * Orders waiting for a person to look at them (D47).
 *
 * A hold is the order's own `on_hold` status with the reason kept on its
 * assessment, so it is told apart from an order held over money or stock. What
 * the order has set aside stays set aside until somebody decides.
 */
class OrderHolds
{
    /** Where an order may still be stopped: confirmed or paid, and not yet worked on. */
    public const HOLDABLE = [OrderStatus::Confirmed, OrderStatus::Paid];

    public const REASON = 'Held by fraud protection for a person to review.';

    public function __construct(
        protected RiskSettings $settings,
        protected StockReservations $reservations,
    ) {}

    public function of(Order $order): ?OrderRiskAssessment
    {
        /** @var OrderRiskAssessment|null $assessment */
        $assessment = OrderRiskAssessment::query()->where('order_id', $order->id)->first();

        return $assessment;
    }

    /** Held here, rather than over money or stock. */
    public function isHeld(Order $order): bool
    {
        return $order->status === OrderStatus::OnHold && ($this->of($order)?->isHeld() ?? false);
    }

    /**
     * Whether an order must wait for a person. One somebody already let through
     * is not stopped again.
     */
    public function wants(Order $order): bool
    {
        if (! $this->settings->enabled()) {
            return false;
        }

        $assessment = $this->of($order);

        if ($assessment === null || $assessment->hold_state !== RiskHoldState::None || $assessment->is_whitelisted) {
            return false;
        }

        if (! $order->isCashOnDelivery() && ! $this->settings->on('hold_online')) {
            return false;
        }

        // A blocked customer whose orders are taken and held waits whatever the score says.
        $blocked = in_array('blocked', array_column($assessment->signals, 'rule'), true);

        return $blocked || ($this->settings->on('hold') && $assessment->level === RiskLevel::High);
    }

    /**
     * Stop the order. The caller holds its row lock inside a transaction.
     *
     * @param  OrderStatus  $resume  where it goes when somebody lets it through
     */
    public function hold(Order $locked, OrderStatus $resume, ?User $actor = null, ?string $note = null, string $publicNote = 'orders.notes.held_for_review'): void
    {
        $now = CarbonImmutable::now();

        foreach ($locked->items()->with('stockReservation')->get() as $item) {
            $reservation = OrderLineReservation::current($item);

            if ($reservation?->status === StockReservationStatus::Active) {
                $this->reservations->extend($reservation, $now->addYear());
            }

            // Parts staff picked from warehouses for a line nothing else holds wait the
            // same: letting the order through takes them, rejecting it gives them back.
            foreach (OrderLineReservation::waitingPartPicks($item) as $part) {
                $this->reservations->extend($part, $now->addYear());
            }
        }

        /** @var OrderRiskAssessment $assessment */
        $assessment = OrderRiskAssessment::query()->firstOrNew(['order_id' => $locked->id]);
        $assessment->forceFill([
            'business_account_id' => $locked->business_account_id,
            'website_id' => $locked->website_id,
            'hold_state' => RiskHoldState::Held,
            'resume_status' => $resume,
            'held_at' => $now,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_note' => null,
        ])->save();

        $locked->forceFill(['held_at' => $now, 'hold_reason' => $note ?? self::REASON]);

        $locked->moveTo(
            OrderStatus::OnHold,
            new StatusChange(actorId: $actor?->id, reason: $note ?? self::REASON, publicNote: $publicNote),
            $actor === null ? OrderStatusChangeSource::System : OrderStatusChangeSource::Staff,
        );
    }

    /** Somebody decided: the hold is over, whichever way. */
    public function close(Order $locked, RiskHoldState $outcome, ?User $actor, ?string $note = null): void
    {
        OrderRiskAssessment::query()
            ->where('order_id', $locked->id)
            ->where('hold_state', RiskHoldState::Held)
            ->first()
            ?->forceFill([
                'hold_state' => $outcome,
                'reviewed_by' => $actor?->id,
                'reviewed_at' => CarbonImmutable::now(),
                'review_note' => $note === null ? null : mb_substr($note, 0, 500),
            ])
            ->save();
    }
}
