<?php

namespace App\Domain\Order;

use App\Domain\Inventory\ReservationWindows;

/**
 * How long a customer may take to pay an online order the Partner took for
 * them (D68): the choices the Partner picks from, within the online
 * reservation bounds — never so short nobody can pay, never so long the stock
 * is quietly off sale.
 */
class PartnerPaymentWindows
{
    /**
     * In minutes: half an hour to a day, all inside
     * {@see ReservationWindows::MINIMUM_ONLINE_MINUTES} and
     * {@see ReservationWindows::MAXIMUM_ONLINE_MINUTES}; placing the order
     * holds it to those bounds again.
     */
    public const CHOICES = [30, 60, 180, 360, 720, 1440];

    public const DEFAULT = 60;

    /**
     * @return list<int>
     */
    public static function choices(): array
    {
        return self::CHOICES;
    }

    /**
     * The choices as the form lists them.
     *
     * @return list<array{minutes: int, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (int $minutes) => [
            'minutes' => $minutes,
            'label' => $minutes < 60
                ? (string) __('store_orders.paying.window_minutes', ['count' => $minutes])
                : (string) trans_choice('store_orders.paying.window_hours', intdiv($minutes, 60), ['count' => intdiv($minutes, 60)]),
        ], self::choices());
    }
}
