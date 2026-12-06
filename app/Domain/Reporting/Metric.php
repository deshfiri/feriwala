<?php

namespace App\Domain\Reporting;

use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * How a dashboard figure is shaped for the page: the value already formatted
 * on the server, the previous period's beside it, and the change between them
 * only when that change means something. Money stays an exact decimal string
 * throughout; the percentage is bcmath, never a float.
 */
final class Metric
{
    /**
     * A money figure, with its comparison when there is one.
     *
     * @return array{kind: 'money', value: array<string, mixed>, formatted: string, previous: string|null, change: array{percent: string, direction: string}|null, available: true}
     */
    public static function money(string $current, ?string $previous = null): array
    {
        $now = Money::fromDecimal(self::decimal($current), Currency::BDT);
        // Money keeps the decimal exact; its own string is numeric by construction.
        $before = $previous === null ? null : Money::fromDecimal(self::decimal($previous), Currency::BDT);

        return [
            'kind' => 'money',
            'value' => $now->jsonSerialize(),
            'formatted' => $now->format(),
            'previous' => $before?->format(),
            'change' => $before === null ? null : self::change(self::decimal($now->toDecimal()), self::decimal($before->toDecimal())),
            'available' => true,
        ];
    }

    /**
     * A count, with its comparison when there is one.
     *
     * @return array{kind: 'count', value: int, formatted: string, previous: string|null, change: array{percent: string, direction: string}|null, available: true}
     */
    public static function count(int $current, ?int $previous = null): array
    {
        return [
            'kind' => 'count',
            'value' => $current,
            'formatted' => number_format($current),
            'previous' => $previous === null ? null : number_format($previous),
            'change' => $previous === null ? null : self::change(self::decimal($current), self::decimal($previous)),
            'available' => true,
        ];
    }

    /**
     * A rate as a percentage of a stated denominator; N/A when the denominator is zero.
     *
     * @return array{kind: 'rate', value: string|null, formatted: string, numerator: int, denominator: int, available: bool}
     */
    public static function rate(int $numerator, int $denominator): array
    {
        $percent = $denominator === 0 ? null : bcdiv(bcmul((string) $numerator, '100', 4), (string) $denominator, 1);

        return [
            'kind' => 'rate',
            'value' => $percent,
            'formatted' => $percent === null ? 'N/A' : $percent.'%',
            'numerator' => $numerator,
            'denominator' => $denominator,
            'available' => $percent !== null,
        ];
    }

    /**
     * A figure Banij cannot compute, and why.
     *
     * @return array{kind: 'unavailable', formatted: string, reason: string, available: false}
     */
    public static function unavailable(string $reason): array
    {
        return ['kind' => 'unavailable', 'formatted' => 'N/A', 'reason' => $reason, 'available' => false];
    }

    /**
     * Percentage change, one decimal place; none when the previous figure is zero.
     *
     * @param  numeric-string  $current
     * @param  numeric-string  $previous
     * @return array{percent: string, direction: string}|null
     */
    public static function change(string $current, string $previous): ?array
    {
        if (bccomp($previous, '0', 2) === 0) {
            return null;
        }

        $percent = bcdiv(bcmul(bcsub($current, $previous, 2), '100', 4), ltrim($previous, '-'), 1);

        return [
            'percent' => ltrim($percent, '-'),
            'direction' => match (bccomp($percent, '0', 1)) {
                1 => 'up',
                -1 => 'down',
                default => 'flat',
            },
        ];
    }

    /**
     * A SUM() result as a decimal string, NULL (or anything not a number) as zero.
     *
     * @return numeric-string
     */
    public static function decimal(mixed $value): string
    {
        $value = is_string($value) || is_int($value) ? (string) $value : '';

        return is_numeric($value) ? $value : '0.00';
    }
}
