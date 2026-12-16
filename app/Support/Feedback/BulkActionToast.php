<?php

namespace App\Support\Feedback;

/**
 * What a bulk action did, as the one notification the page shows: "9 orders
 * moved to Packed, 2 not moved", with the refusals and their reasons listed
 * under it, so nothing is refused silently.
 *
 * A count of nothing is left out: when every order moved it reads "11 orders
 * moved to Packed" and no more. Refusals for one reason share a line, so twenty
 * orders a courier could not take are one sentence, not twenty.
 *
 * The words sit together under one translation key: `done` (by count, saying so
 * when there were none), `unchanged`, `refused`, and `none` when every one was
 * refused.
 */
final class BulkActionToast
{
    /** How many refused for one reason are named; the rest are counted. */
    private const NAMED = 3;

    /**
     * @param  string  $words  the translation key the phrases sit under
     * @param  list<array{name: string|null, reason: string}>  $refused  what was refused and why; no name for one that no longer exists
     * @param  array<string, string>  $replace  what `done` names, such as the step
     * @return array{type: 'success'|'info'|'warning'|'error', message: string, details: list<string>}
     */
    public static function make(string $words, int $changed, int $unchanged, array $refused, array $replace = []): array
    {
        $count = count($refused);

        $phrases = $changed === 0 && $unchanged === 0 && $count > 0
            ? [trans_choice("{$words}.none", $count, ['count' => $count])]
            : array_filter([
                trans_choice("{$words}.done", $changed, ['count' => $changed, ...$replace]),
                $unchanged > 0 ? trans_choice("{$words}.unchanged", $unchanged, ['count' => $unchanged]) : null,
                $count > 0 ? trans_choice("{$words}.refused", $count, ['count' => $count]) : null,
            ]);

        return [
            'type' => match (true) {
                $count > 0 => $changed > 0 ? 'warning' : 'error',
                $changed > 0 => 'success',
                default => 'info',
            },
            'message' => implode(', ', $phrases),
            'details' => self::byReason($refused),
        ];
    }

    /**
     * One line for each reason, in the order they first came up: "ORD-1, ORD-2,
     * ORD-3 +5 — No parcel booked."
     *
     * @param  list<array{name: string|null, reason: string}>  $refused
     * @return list<string>
     */
    private static function byReason(array $refused): array
    {
        $lines = [];

        foreach (collect($refused)->groupBy('reason') as $reason => $group) {
            $names = $group->pluck('name')->filter();
            $more = $names->count() - self::NAMED;

            $lines[] = $names->isEmpty()
                ? (string) $reason
                : $names->take(self::NAMED)->implode(', ').($more > 0 ? " +{$more}" : '').' — '.$reason;
        }

        return $lines;
    }
}
