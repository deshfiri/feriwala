<?php

namespace App\Domain\Reporting;

use App\Domain\Reporting\Data\DashboardFilters;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The x-axis every dashboard chart shares: the period cut into hours, days,
 * weeks or months, every step present whether or not anything happened in it.
 *
 * A single day is drawn by the hour. "All time" starts at the first thing that
 * happened, so a young business gets a chart of days rather than two dots a
 * month apart. Steps still to come are left out: a line that falls to zero at
 * the end of the day reads as a loss, not as an evening not here yet.
 */
final class Timeline
{
    /** The most days drawn one by one, and the most drawn week by week. */
    private const DAYS = 45;

    private const WEEKS = 366;

    /**
     * @param  'hour'|'day'|'week'|'month'  $unit
     */
    private function __construct(
        public readonly string $unit,
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
    ) {}

    /**
     * @param  CarbonImmutable|null  $first  when the first thing happened, for a period with no start of its own
     */
    public static function for(DashboardFilters $filters, ?CarbonImmutable $first = null, ?CarbonImmutable $now = null): self
    {
        $now ??= CarbonImmutable::now();
        $end = $filters->end->min($now);
        $start = $filters->start ?? ($first ?? $end->subDays(29))->startOfDay();

        return new self(self::unitFor($start, $filters->end), $start, $end->max($start));
    }

    /**
     * The period before, cut the same way, so the two can be laid over each
     * other step by step. Null when the period has nothing before it.
     */
    public function before(DashboardFilters $filters): ?self
    {
        return $filters->previousStart === null || $filters->previousEnd === null
            ? null
            : new self($this->unit, $filters->previousStart, $filters->previousEnd);
    }

    /**
     * The SQL naming the step a timestamp falls in, matching {@see steps()}.
     *
     * @param  literal-string  $column  a column named in this codebase, never by a request
     * @return literal-string
     */
    public function bucket(string $column): string
    {
        return "to_char(date_trunc('{$this->unit}', {$column}), 'YYYY-MM-DD HH24')";
    }

    /**
     * Every step of the period in order: its key, and the words under it.
     *
     * @return array<string, string>
     */
    public function steps(): array
    {
        $steps = [];

        for ($at = $this->floor($this->start); $at->lessThanOrEqualTo($this->end); $at = $this->next($at)) {
            $steps[$at->format('Y-m-d H')] = $this->label($at);
        }

        return $steps;
    }

    private function label(CarbonImmutable $at): string
    {
        return match ($this->unit) {
            'hour' => $at->translatedFormat('g A'),
            'month' => $at->translatedFormat('M Y'),
            // The first week may have started before the period did.
            default => $at->max($this->start)->translatedFormat('j M'),
        };
    }

    private function floor(CarbonImmutable $at): CarbonImmutable
    {
        return match ($this->unit) {
            'hour' => $at->startOfHour(),
            'day' => $at->startOfDay(),
            // Monday, as the database counts weeks, whatever the language says.
            'week' => $at->startOfWeek(CarbonInterface::MONDAY),
            'month' => $at->startOfMonth(),
        };
    }

    private function next(CarbonImmutable $at): CarbonImmutable
    {
        return match ($this->unit) {
            'hour' => $at->addHour(),
            'day' => $at->addDay(),
            'week' => $at->addWeek(),
            'month' => $at->addMonth(),
        };
    }

    /**
     * @return 'hour'|'day'|'week'|'month'
     */
    private static function unitFor(CarbonImmutable $start, CarbonImmutable $end): string
    {
        $days = $start->diffInDays($end);

        return match (true) {
            $days <= 1 => 'hour',
            $days <= self::DAYS => 'day',
            $days <= self::WEEKS => 'week',
            default => 'month',
        };
    }
}
