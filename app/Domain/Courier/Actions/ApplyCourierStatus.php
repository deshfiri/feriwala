<?php

namespace App\Domain\Courier\Actions;

use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Enums\ShipmentStatusChangeSource;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Notification\Actions\AnnounceCourierEvent;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Integrations\Courier\Webhooks\CourierStatusMap;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * A status from Pathao, RedX or Carrybee reaching Banij's records: the same
 * rules as Steadfast's ({@see ApplySteadfastStatus}).
 *
 * - Every move goes through {@see RecordManualCourierStatusUpdate}, so the
 *   order's own rules decide what is allowed (stock sold, Partner profit).
 * - The same status twice changes nothing.
 * - A status behind where the parcel already is (a late "in transit" after
 *   "delivered") is kept as news and moves nothing: couriers do not always
 *   send in order.
 * - An unknown status, or one with no allowed way there, moves nothing and
 *   flags the parcel for a person, once.
 */
class ApplyCourierStatus
{
    /** How far along a parcel is, for telling a late status from news. */
    private const PROGRESS = [
        'unassigned' => 0,
        'assigned' => 1,
        'pickup_requested' => 2,
        'picked_up' => 3,
        'in_transit' => 4,
        'out_for_delivery' => 5,
    ];

    public function __construct(
        protected DatabaseManager $database,
        protected RecordManualCourierStatusUpdate $record,
        protected AnnounceCourierEvent $announce,
    ) {}

    /** True when the parcel's status moved. */
    public function handle(Shipment $shipment, CourierProviderCode $courier, string $raw, ShipmentStatusChangeSource $source): bool
    {
        $meaning = CourierStatusMap::meaning($courier, $raw);

        return $this->database->transaction(function () use ($shipment, $courier, $raw, $source, $meaning): bool {
            /** @var Shipment $locked */
            $locked = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);

            if ($locked->provider_status === $raw) {
                $locked->forceFill(['provider_synced_at' => now(), 'provider_sync_error' => null])->save();

                return false;
            }

            $review = $meaning === null || $meaning->review;
            $moved = false;
            $target = $meaning?->target;

            if ($target !== null && ! $this->isBehind($locked->status, $target)) {
                $path = $this->path($locked->status, $target);

                if ($path === null) {
                    $review = true;
                } else {
                    try {
                        $this->database->transaction(function () use ($locked, $path, $raw, $courier, $source): void {
                            foreach ($path as $step) {
                                $this->record->handle(
                                    $locked,
                                    $step,
                                    null,
                                    $step === OrderCourierStatus::Cancelled
                                        ? __('courier.status.cancelled_at_courier', ['courier' => $courier->label()])
                                        : __('courier.status.implied', ['courier' => $courier->label(), 'status' => $raw]),
                                    $source,
                                );
                            }
                        });

                        $moved = $path !== [];
                    } catch (Throwable $exception) {
                        // Rolled back whole: never half-way.
                        report($exception);
                        $review = true;
                    }
                }
            }

            $locked->refresh();
            $wasFlagged = (bool) $locked->needs_review;

            $locked->forceFill([
                'provider_status' => mb_substr($raw, 0, 64),
                'provider_status_at' => now(),
                'provider_synced_at' => now(),
                'provider_sync_error' => null,
                'needs_review' => $wasFlagged || $review,
            ])->save();

            $locked->trackingEvents()->create([
                'event_code' => $courier->value.'.'.CourierStatusMap::normalise($raw),
                'description' => null,
                'occurred_at' => now(),
                'source' => $source->value,
            ]);

            if ($review && ! $wasFlagged) {
                // Told after the change is saved, and only once.
                $this->announce->statusNeedsReview($locked->load('order'), $meaning === null);
            }

            return $moved;
        });
    }

    /** A status the parcel is already at or past. */
    protected function isBehind(OrderCourierStatus $current, OrderCourierStatus $target): bool
    {
        if (! isset(self::PROGRESS[$target->value])) {
            return false;
        }

        // Past every step on the way: delivered, failed, returned or cancelled.
        if (! isset(self::PROGRESS[$current->value])) {
            return true;
        }

        return self::PROGRESS[$current->value] >= self::PROGRESS[$target->value];
    }

    /**
     * The shortest run of allowed moves there, or null when there is none. A
     * failed delivery is a stop only on the way to "returned"; delivered,
     * returned and cancelled are only ever the end.
     *
     * @return array<int, OrderCourierStatus>|null
     */
    protected function path(OrderCourierStatus $from, OrderCourierStatus $to): ?array
    {
        if ($from === $to) {
            return [];
        }

        $never = [
            OrderCourierStatus::Assigned,
            OrderCourierStatus::ReturnedToOrigin,
            OrderCourierStatus::Cancelled,
            OrderCourierStatus::Delivered,
            OrderCourierStatus::PartiallyDelivered,
        ];

        if ($to !== OrderCourierStatus::ReturnedToOrigin) {
            $never[] = OrderCourierStatus::FailedDelivery;
        }

        $queue = [[$from, []]];
        $seen = [$from->value => true];

        while ($queue !== []) {
            [$state, $steps] = array_shift($queue);

            foreach ($state->transitionsTo() as $next) {
                if (isset($seen[$next->value])) {
                    continue;
                }

                $seen[$next->value] = true;

                if ($next === $to) {
                    return [...$steps, $next];
                }

                if (! in_array($next, $never, true)) {
                    $queue[] = [$next, [...$steps, $next]];
                }
            }
        }

        return null;
    }
}
