<?php

namespace App\Domain\Order\Actions;

use App\Domain\Account\VerificationCodes;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\StockEnforcement;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Risk\Actions\AssessOrderRisk;
use App\Domain\Risk\OrderHolds;
use App\Domain\Website\CheckoutVerification;
use App\Support\Concurrency\DistributedLock;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * A customer confirming their cash-on-delivery order with the code they were
 * sent (contract §6.1.2, §6.2, P6-10).
 *
 * **Confirmed once, whatever arrives twice.** The code is one-time, but the
 * guarantee does not rest on that: the order is re-read under a row lock and
 * only a order still waiting for its customer is moved, so two requests
 * carrying the same correct code — or the same request retried — produce one
 * confirmation, one status entry, one webhook and one committed reservation.
 * The second is answered with the order as it now stands.
 *
 * Confirming commits the stock the order has been holding since it was placed;
 * it does **not** make the order paid. The money is collected on delivery and
 * settled through §28, which is a later phase — so no invoice is issued here.
 *
 * A code that is wrong, spent or never issued gets one answer, and a window
 * that has closed gets another: which it was must not tell somebody guessing
 * whether an order exists.
 */
class ConfirmCodOrder
{
    public function __construct(
        protected VerificationCodes $codes,
        protected SendCodConfirmationCode $sender,
        protected StockReservations $reservations,
        protected DatabaseManager $database,
        protected DistributedLock $lock,
        protected StockEnforcement $enforcement,
        protected OrderHolds $holds,
        protected AssessOrderRisk $risk,
    ) {}

    /**
     * @throws WebsiteOrderRefused
     */
    public function handle(Order $order, string $code): Order
    {
        try {
            return $this->lock->run(
                key: 'cod-confirm:'.$order->id,
                callback: fn () => $this->confirm($order, $code),
                ttlSeconds: 30,
                waitSeconds: 10,
            );
        } catch (LockTimeout) {
            throw WebsiteOrderRefused::busy();
        }
    }

    /**
     * @throws WebsiteOrderRefused
     */
    protected function confirm(Order $order, string $code): Order
    {
        /** @var Order $current */
        $current = Order::query()->lockForUpdate()->findOrFail($order->id);

        // Already confirmed by the request that got here first.
        if ($this->isDone($current)) {
            return $current;
        }

        if ($current->status !== OrderStatus::CustomerVerificationPending) {
            throw WebsiteOrderRefused::notAwaitingConfirmation();
        }

        if ($this->windowClosed($current)) {
            throw WebsiteOrderRefused::confirmationExpired();
        }

        if (! $this->codes->verify(SendCodConfirmationCode::PURPOSE, $this->sender->identifierFor($current), $code)) {
            throw WebsiteOrderRefused::confirmationRefused();
        }

        return $this->database->transaction(function () use ($current) {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($current->id);

            if ($this->isDone($locked)) {
                return $locked;
            }

            // The code counts in the customer's favour; a risky order still
            // waits for a person, its stock kept set aside (D47).
            $this->risk->again($locked, codeVerified: true);

            if ($this->holds->wants($locked)) {
                $this->assertStockHeld($locked);
                $this->holds->hold($locked, OrderStatus::Confirmed, publicNote: 'orders.notes.cod_confirmed_held');
                $this->sender->forget($locked);

                return $locked;
            }

            $this->commitStock($locked);

            $locked->moveTo(
                OrderStatus::Confirmed,
                new StatusChange(
                    reason: 'The customer confirmed the order with the code they were sent.',
                    publicNote: 'orders.notes.cod_confirmed',
                ),
                OrderStatusChangeSource::Storefront,
            );

            $this->sender->forget($locked);

            return $locked;
        });
    }

    /**
     * Confirm an order whose shop asks its customers for no SMS code
     * ({@see CheckoutVerification}).
     *
     * The same confirmation a code would have made — the held stock is committed
     * and the order moves to confirmed, once, under the same lock — but its
     * history says honestly that nobody entered a code. The customer's number is
     * never recorded as verified: nothing here proves it.
     *
     * @throws WebsiteOrderRefused
     */
    public function withoutCode(Order $order): Order
    {
        try {
            return $this->lock->run(
                key: 'cod-confirm:'.$order->id,
                callback: fn () => $this->database->transaction(function () use ($order) {
                    /** @var Order $locked */
                    $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

                    if ($this->isDone($locked)) {
                        return $locked;
                    }

                    if ($locked->status !== OrderStatus::CustomerVerificationPending) {
                        throw WebsiteOrderRefused::notAwaitingConfirmation();
                    }

                    // A risky order waits for a person, its stock kept set aside (D47).
                    if ($this->holds->wants($locked)) {
                        $this->holds->hold($locked, OrderStatus::Confirmed);

                        return $locked;
                    }

                    $this->commitStock($locked);

                    $locked->moveTo(
                        OrderStatus::Confirmed,
                        new StatusChange(
                            reason: 'The shop does not ask for an SMS code, so the order was confirmed as placed.',
                            publicNote: 'orders.notes.cod_confirmed_without_code',
                        ),
                        OrderStatusChangeSource::Storefront,
                    );

                    return $locked;
                }),
                ttlSeconds: 30,
                waitSeconds: 10,
            );
        } catch (LockTimeout) {
            throw WebsiteOrderRefused::busy();
        }
    }

    /**
     * Already confirmed, or confirmed and waiting for a person to look at it.
     */
    protected function isDone(Order $order): bool
    {
        return $order->status === OrderStatus::Confirmed || $this->holds->isHeld($order);
    }

    /**
     * Take the stock of an order that was let through after a review (D47): what
     * its confirmation would have taken. Stock already taken is left as it is.
     *
     * @throws WebsiteOrderRefused when what it was holding is gone
     */
    public function commitHeldStock(Order $order): void
    {
        $this->commitStock($order, alreadyTaken: true);
    }

    /**
     * @throws WebsiteOrderRefused
     */
    protected function assertStockHeld(Order $order): void
    {
        if (! $this->enforcement->enforced()) {
            return;
        }

        foreach ($order->items()->with('stockReservation')->get() as $item) {
            if (OrderLineReservation::current($item)?->status !== StockReservationStatus::Active) {
                throw WebsiteOrderRefused::confirmationExpired();
            }
        }
    }

    /**
     * Whether the time to confirm has passed.
     *
     * The stock's own deadline is the order's: a confirmation after it would
     * commit units the sweep has already given back.
     */
    protected function windowClosed(Order $order): bool
    {
        $deadline = $order->items()->with('stockReservation')->get()
            ->map(fn (OrderItem $item) => OrderLineReservation::current($item)?->expires_at)
            ->filter()
            ->min();

        // Nothing held (stock does not block orders): the order's own payment
        // window is the deadline.
        if ($deadline === null && ! $this->enforcement->enforced()) {
            $deadline = $order->payment?->expires_at;
        }

        return $deadline === null || $deadline->lessThanOrEqualTo(CarbonImmutable::now());
    }

    /**
     * Commit what the order has been holding (contract §6.1.2).
     *
     * Stock that is no longer held means the sweep reached it first; the
     * confirmation loses, and the order is left for the sweep to close.
     *
     * @throws WebsiteOrderRefused
     */
    protected function commitStock(Order $order, bool $alreadyTaken = false): void
    {
        foreach ($order->items()->with('stockReservation')->get() as $item) {
            // The line's own reservation, or the stock set aside again for it.
            $reservation = OrderLineReservation::current($item);

            // Nothing of the line's own holds it: the parts staff picked from warehouses
            // are its stock, and are taken with the confirmation (2026-12-17). One that
            // lapsed meanwhile holds nothing, as a lapsed line does.
            foreach (OrderLineReservation::waitingPartPicks($item) as $part) {
                try {
                    $this->reservations->commit($part);
                } catch (InventoryRefused) {
                }
            }

            if ($alreadyTaken && $reservation?->status === StockReservationStatus::Committed) {
                continue;
            }

            if ($reservation === null || $reservation->status !== StockReservationStatus::Active) {
                if (! $this->enforcement->enforced()) {
                    continue;
                }

                throw WebsiteOrderRefused::confirmationExpired();
            }

            try {
                if ($reservation->isPartnerSourced()) {
                    // Confirmation keeps the stock held; dispatch is what consumes it (D34).
                    $this->reservations->holdUntilDispatch($reservation);

                    continue;
                }

                $this->reservations->commit($reservation);
            } catch (InventoryRefused) {
                throw WebsiteOrderRefused::confirmationExpired();
            }
        }
    }
}
