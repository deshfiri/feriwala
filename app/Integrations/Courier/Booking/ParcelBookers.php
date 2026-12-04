<?php

namespace App\Integrations\Courier\Booking;

use App\Domain\Courier\Enums\CourierProviderCode;
use Illuminate\Contracts\Container\Container;

/**
 * The booker for each courier booked through this path. Steadfast is not
 * here: it keeps its own.
 */
class ParcelBookers
{
    /** @var array<string, class-string<ParcelBooker>> */
    public const CLASSES = [
        'pathao' => PathaoBooker::class,
        'redx' => RedxBooker::class,
        'carrybee' => CarrybeeBooker::class,
    ];

    public function __construct(protected Container $container) {}

    public function has(CourierProviderCode $courier): bool
    {
        return isset(self::CLASSES[$courier->value]);
    }

    public function for(CourierProviderCode $courier): ParcelBooker
    {
        $class = self::CLASSES[$courier->value] ?? throw new \InvalidArgumentException("No booker for [{$courier->value}].");

        /** @var ParcelBooker */
        return $this->container->make($class);
    }
}
