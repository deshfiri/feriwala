<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Courier\Actions\BookWithDefaultCourier;
use App\Domain\Courier\Enums\CourierBookingStatus;
use App\Domain\Courier\Exceptions\CourierBookingRefused;
use App\Domain\Courier\Exceptions\CourierProviderUnavailable;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\DispatchGate;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStepAction;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Many orders, each one step on, at once (§18.4). Only ever an order's next
 * step: a step further on is refused, never walked to.
 *
 * Each order is checked and moved on its own, in its own transaction, through
 * {@see TakeOrderStep}: one that may not take the step is reported with the
 * reason and the rest go on. Nothing is forced — an order that is not at the
 * step before is refused exactly as it would be one at a time — and an order
 * already past the step is counted as unchanged, so sending the same request
 * twice moves nothing twice.
 */
class AdvanceOrdersInBulk
{
    /** As many as one page of the list can hold, four times over. */
    public const LIMIT = 100;

    public function __construct(
        protected TakeOrderStep $take,
        protected RecordAuditLog $audit,
        protected BookWithDefaultCourier $book,
        protected DispatchGate $gate,
    ) {}

    /**
     * The same step for every order: each takes it only when it is that
     * order's next step.
     *
     * @param  list<string>  $publicIds
     * @return array{changed: int, unchanged: int, refused: list<array{id: string, reference: string, reason: string}>}
     */
    public function handle(User $actor, array $publicIds, OrderStepAction $step, ?string $note = null): array
    {
        return $this->each($actor, array_fill_keys(array_values(array_unique($publicIds)), $step), $note, $step->value);
    }

    /**
     * Each order its own next step, as the list showed it (D34): never a step
     * further on. Sending the same request twice moves nothing twice, because
     * an order already past its step is "unchanged".
     *
     * @param  array<string, OrderStepAction>  $steps  by order public id
     * @return array{changed: int, unchanged: int, refused: list<array{id: string, reference: string, reason: string}>}
     */
    public function each(User $actor, array $steps, ?string $note = null, string $audited = 'next'): array
    {
        $orders = Order::query()->whereIn('public_id', array_keys($steps))->get()->keyBy('public_id');
        $result = ['changed' => 0, 'unchanged' => 0, 'refused' => []];

        foreach ($steps as $id => $step) {
            $id = (string) $id;
            $order = $orders->get($id);

            if (! $order instanceof Order) {
                $result['refused'][] = ['id' => $id, 'reference' => $id, 'reason' => __('orders.admin.bulk.not_found')];

                continue;
            }

            if (! Gate::forUser($actor)->allows('transition', $order)) {
                $result['refused'][] = ['id' => $id, 'reference' => $order->reference, 'reason' => __('orders.admin.bulk.not_allowed')];

                continue;
            }

            $next = TakeOrderStep::nextFor($order);

            if ($next !== $step && ! $this->isBehind($order, $step, $next)) {
                // Only ever the next step: never two or three at once.
                $result['refused'][] = ['id' => $id, 'reference' => $order->reference, 'reason' => $next === null
                    ? __('orders.admin.bulk.nothing_next')
                    : __('orders.admin.bulk.not_next', ['step' => $next->label()])];

                continue;
            }

            // Moving into Processing books the parcel first (D50), as the
            // order page's "Move to Processing" does; the label comes with it.
            // An order that got past Processing unbooked is booked the same way
            // on its next step, so nobody has to book it by hand (2026-12-14).
            $booksFirst = $step === OrderStepAction::StartProcessing || in_array($step, self::PAST_PROCESSING, true);

            if ($booksFirst && $next === $step && ! $this->gate->hasLabel($order) && ! $this->isBooked($order)) {
                $booking = $this->bookFirst($order, $actor);

                if ($booking !== null) {
                    $result['refused'][] = ['id' => $id, 'reference' => $order->reference, 'reason' => $booking];

                    continue;
                }

                $order->refresh();
            }

            try {
                $this->take->handle($order, $step, $actor, $note) ? $result['changed']++ : $result['unchanged']++;
            } catch (StoreOrderRefused $refused) {
                $result['refused'][] = ['id' => $id, 'reference' => $order->reference, 'reason' => $refused->getMessage()];
            }
        }

        $this->audit->handle(new AuditEntry(
            action: 'order.bulk_step',
            actorId: $actor->id,
            after: [
                'step' => $audited,
                'orders' => count($steps),
                'changed' => $result['changed'],
                'unchanged' => $result['unchanged'],
                'refused' => array_map(fn (array $refusal) => $refusal['reference'], $result['refused']),
            ],
            module: PermissionModule::Order->value,
        ));

        return $result;
    }

    /**
     * The steps an order has after "Move to Processing": an order whose next
     * step is one of these is in Processing or Packed.
     */
    public const PAST_PROCESSING = [OrderStepAction::StartPacking, OrderStepAction::MarkPacked, OrderStepAction::Dispatch];

    /**
     * Books each order with the default courier, for orders that reached
     * Processing or Packed before moving into Processing booked the courier,
     * and so have no parcel, no label, and cannot be packed or sent. The label
     * comes with the booking.
     *
     * Only those orders: a Confirmed order is booked by "Move to Processing",
     * and one already booked is counted as unchanged (its label, if missing,
     * is made when the labels are printed). Nothing moves a step.
     *
     * @param  list<string>  $publicIds
     * @return array{changed: int, unchanged: int, refused: list<array{id: string, reference: string, reason: string}>}
     */
    public function book(User $actor, array $publicIds): array
    {
        $publicIds = array_values(array_unique($publicIds));
        $orders = Order::query()->with('shipments')->whereIn('public_id', $publicIds)->get()->keyBy('public_id');
        $result = ['changed' => 0, 'unchanged' => 0, 'refused' => []];

        foreach ($publicIds as $id) {
            $order = $orders->get($id);

            if (! $order instanceof Order) {
                $result['refused'][] = ['id' => $id, 'reference' => $id, 'reason' => $this->say('orders.admin.bulk.not_found')];

                continue;
            }

            if ($this->gate->hasLabel($order) || $this->isBooked($order)) {
                $result['unchanged']++;

                continue;
            }

            if (! in_array(TakeOrderStep::nextFor($order), self::PAST_PROCESSING, true)) {
                $result['refused'][] = ['id' => $id, 'reference' => $order->reference, 'reason' => $this->say('orders.admin.bulk.book_not_now')];

                continue;
            }

            $refused = $this->bookFirst($order, $actor);

            if ($refused === null) {
                $result['changed']++;
            } else {
                $result['refused'][] = ['id' => $id, 'reference' => $order->reference, 'reason' => $refused];
            }
        }

        $this->audit->handle(new AuditEntry(
            action: 'order.bulk_book',
            actorId: $actor->id,
            after: [
                'orders' => count($publicIds),
                'booked' => $result['changed'],
                'unchanged' => $result['unchanged'],
                'refused' => array_map(fn (array $refusal) => $refusal['reference'], $result['refused']),
            ],
            module: PermissionModule::Order->value,
        ));

        return $result;
    }

    /** Its latest parcel, unless cancelled, has the courier's tracking or consignment code. */
    protected function isBooked(Order $order): bool
    {
        $parcel = $order->shipments
            ->reject(fn (Shipment $shipment) => $shipment->status === OrderCourierStatus::Cancelled)
            ->sortByDesc('id')
            ->first();

        return $parcel !== null && (trim((string) $parcel->tracking_number) !== '' || trim((string) $parcel->external_id) !== '');
    }

    /**
     * Whether the order is already past this step, so taking it again is a
     * repeat ("unchanged") rather than a jump.
     */
    protected function isBehind(Order $order, OrderStepAction $step, ?OrderStepAction $next): bool
    {
        if ($order->source !== OrderSource::Website && AdvanceOrderStep::reached($order, $step)) {
            return true;
        }

        $sequence = array_map(fn (OrderStepAction $action) => $action->value, OrderStepAction::cases());
        $at = array_search($step->value, $sequence, true);

        return $next !== null && $at !== false && $at < array_search($next->value, $sequence, true);
    }

    /**
     * Books the order with the default courier. Null when it is booked (and
     * labelled); otherwise why not, in staff's words.
     */
    protected function bookFirst(Order $order, User $actor): ?string
    {
        if (! Gate::forUser($actor)->allows('manageShipments', Shipment::class)) {
            return $this->say('orders.admin.bulk.cannot_book');
        }

        try {
            $attempt = $this->book->handle($order, $actor);
        } catch (CourierBookingRefused|CourierProviderUnavailable $refused) {
            return $this->say('orders.admin.bulk.booking_refused', ['reason' => $refused->getMessage()]);
        }

        return match ($attempt->status) {
            CourierBookingStatus::Booked => $this->gate->hasLabel($order->refresh())
                ? null
                : $this->say('orders.admin.bulk.label_not_made'),
            CourierBookingStatus::Uncertain => $this->say('courier.booking.flash.uncertain'),
            CourierBookingStatus::Failed => $this->say('courier.booking.flash.failed', ['reason' => (string) $attempt->failure_message]),
            CourierBookingStatus::Pending => $this->say('courier.booking.flash.pending'),
        };
    }

    /**
     * A translated line; the key itself if the line is missing or a group.
     *
     * @param  array<string, string>  $replace
     */
    protected function say(string $key, array $replace = []): string
    {
        $line = __($key, $replace);

        return is_string($line) ? $line : $key;
    }
}
