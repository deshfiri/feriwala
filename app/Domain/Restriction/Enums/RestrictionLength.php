<?php

namespace App\Domain\Restriction\Enums;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * How long a restriction lasts, as staff choose it (D137).
 */
enum RestrictionLength: string
{
    case Hours24 = '24_hours';
    case Days3 = '3_days';
    case Days7 = '7_days';
    case Days15 = '15_days';
    case Days30 = '30_days';
    case Custom = 'custom';
    case UntilRemoved = 'until_removed';

    public function label(): string
    {
        return __('restriction.lengths.'.$this->value);
    }

    /**
     * When it ends, counted from `$from`; null when it lasts until somebody
     * removes it. A custom end is the time staff chose.
     */
    public function endsAt(CarbonInterface $from, ?CarbonInterface $custom = null): ?CarbonImmutable
    {
        $from = CarbonImmutable::instance($from);

        return match ($this) {
            self::Hours24 => $from->addHours(24),
            self::Days3 => $from->addDays(3),
            self::Days7 => $from->addDays(7),
            self::Days15 => $from->addDays(15),
            self::Days30 => $from->addDays(30),
            self::Custom => $custom === null ? null : CarbonImmutable::instance($custom),
            self::UntilRemoved => null,
        };
    }
}
