<?php

namespace App\Integrations\Courier\Booking;

use Illuminate\Support\Str;

/**
 * Finds a courier's own number for a place by its name: "Mirpur" in Banij is
 * "Mirpur" (or "Mirpur 10") in the courier's list. Exact names win, then a
 * name that starts the same way, then one that holds the other. Districts
 * renamed in 2018 match either spelling (Chittagong and Chattogram).
 */
final class AreaMatcher
{
    private const ALIASES = [
        'chittagong' => 'chattogram',
        'comilla' => 'cumilla',
        'barisal' => 'barishal',
        'jessore' => 'jashore',
        'bogra' => 'bogura',
    ];

    /**
     * @param  array<int|string, string>  $options  the courier's places, number => name
     * @param  list<string|null>  $names  Banij's names for the place, best first
     */
    public static function best(array $options, array $names): int|string|null
    {
        $wanted = array_values(array_filter(array_map(
            static fn (?string $name) => $name === null ? '' : self::normalise($name),
            $names,
        ), static fn (string $name) => $name !== ''));

        if ($wanted === [] || $options === []) {
            return null;
        }

        $known = array_map(static fn (string $name) => self::normalise($name), $options);

        foreach ([
            static fn (string $option, string $name) => $option === $name,
            static fn (string $option, string $name) => strlen($name) >= 4 && str_starts_with($option, $name),
            static fn (string $option, string $name) => strlen($name) >= 4 && (str_contains($option, $name) || (strlen($option) >= 4 && str_contains($name, $option))),
        ] as $test) {
            foreach ($wanted as $name) {
                foreach ($known as $id => $option) {
                    if ($test($option, $name)) {
                        return $id;
                    }
                }
            }
        }

        return null;
    }

    public static function normalise(string $name): string
    {
        $plain = (string) preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::ascii($name)));

        foreach (self::ALIASES as $old => $new) {
            $plain = str_replace($old, $new, $plain);
        }

        return $plain;
    }
}
