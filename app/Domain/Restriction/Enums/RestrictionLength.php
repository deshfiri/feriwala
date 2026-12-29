<?php

namespace App\Domain\Restriction\Enums;

use App\Domain\Restriction\Exceptions\RestrictionRefused;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * How long a restriction (D137) or a suspension (D149) lasts, as staff choose it.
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
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $length) => ['value' => $length->value, 'label' => $length->label()], self::cases());
    }

    /**
     * As {@see endsAt()}, for a choice staff sent: `$field` is where theirs is
     * wrong.
     *
     * @throws RestrictionRefused when a custom end is missing or not in the future
     */
    public function resolve(CarbonImmutable $from, ?CarbonImmutable $custom, string $field): ?CarbonImmutable
    {
        if ($this === self::Custom && $custom === null) {
            throw RestrictionRefused::endMissing($field);
        }

        $endsAt = $this->endsAt($from, $custom);

        if ($endsAt !== null && $endsAt->lessThanOrEqualTo($from)) {
            throw RestrictionRefused::endInPast($field);
        }

        return $endsAt;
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
