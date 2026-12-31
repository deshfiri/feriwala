<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Models\Order;

/**
 * An order's progress as the seven stages everybody sees (D50) — Pending,
 * Confirmed, Processing, Packed, Shipped, Out for delivery, Delivered — the
 * same names, in the same order, on the order page, the quick view, the
 * Partner's screens and the customer's tracking.
 *
 * Where the order stands comes from its stage, not from which history rows
 * happen to exist: every step before it is done, even one never recorded (an
 * order that arrived already confirmed was still pending once). A step's when
 * and who come from history when there is a row for it.
 */
class StageSteps
{
    /**
     * @param  array<string, array{at: string|null, by: string|null}|null>  $marks  when and by whom, by stage value
     * @return list<array{key: string, label: string, state: string, at: string|null, by: string|null}>
     */
    public static function for(Order $order, array $marks): array
    {
        $stage = $order->stage;

        // Where the steps stand: the stage itself, or the last step reached before the exception.
        $at = match (true) {
            $stage->isStep() => $stage->position(),
            $order->cameBackUndelivered() => OrderStage::Shipped->position(),
            in_array($stage, [OrderStage::PartiallyDelivered, OrderStage::ExchangeRequested, OrderStage::Exchanged, OrderStage::Returned], true) => OrderStage::Delivered->position(),
            $stage === OrderStage::DeliveryFailed => OrderStage::Shipped->position(),
            default => self::lastMarked($marks),
        };

        return array_map(function (OrderStage $step) use ($stage, $at, $marks): array {
            $position = (int) $step->position();
            $state = match (true) {
                $at === null || $position > $at => 'upcoming',
                // The step it is at is current, unless an exception stands in the way.
                $position === $at && $stage->isStep() => 'current',
                default => 'done',
            };

            return [
                'key' => $step->value,
                'label' => $step->label(),
                'state' => $state,
                'at' => $state === 'upcoming' ? null : ($marks[$step->value]['at'] ?? null),
                'by' => $state === 'upcoming' ? null : ($marks[$step->value]['by'] ?? null),
            ];
        }, OrderStage::steps());
    }

    /**
     * The last step history says was reached, for an order on hold or
     * cancelled: its steps stay where they were.
     *
     * @param  array<string, array{at: string|null, by: string|null}|null>  $marks
     */
    protected static function lastMarked(array $marks): ?int
    {
        $last = null;

        foreach (OrderStage::steps() as $step) {
            if (($marks[$step->value] ?? null) !== null) {
                $last = $step->position();
            }
        }

        return $last;
    }
}
