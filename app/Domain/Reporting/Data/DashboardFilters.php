<?php

namespace App\Domain\Reporting\Data;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Website\Models\Website;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Throwable;

/**
 * The admin dashboard's period and scope, read once from the request and
 * handed to every widget so they all agree.
 *
 * Dates are calendar days in Asia/Dhaka (the application timezone). The
 * comparison period is the one of equal length immediately before. "All time"
 * has no comparison. A partner or website that does not exist is ignored, and
 * a website that is not the chosen partner's is dropped.
 */
final class DashboardFilters
{
    /** Overall figures unless a shorter period is chosen. */
    public const DEFAULT_PRESET = 'all_time';

    public const PRESETS = ['today', 'yesterday', 'last_7_days', 'last_30_days', 'last_90_days', 'last_365_days', 'this_month', 'last_month', 'this_year', 'all_time', 'custom'];

    private function __construct(
        public readonly string $preset,
        public readonly ?CarbonImmutable $start,
        public readonly CarbonImmutable $end,
        public readonly ?CarbonImmutable $previousStart,
        public readonly ?CarbonImmutable $previousEnd,
        public readonly ?int $accountId,
        public readonly ?string $accountPublicId,
        public readonly ?string $accountName,
        public readonly ?int $websiteId,
        public readonly ?string $websitePublicId,
        public readonly ?string $websiteName,
    ) {}

    public static function fromRequest(Request $request, ?CarbonImmutable $now = null): self
    {
        $now ??= CarbonImmutable::now();
        $preset = in_array($request->string('period')->toString(), self::PRESETS, true)
            ? $request->string('period')->toString()
            : self::DEFAULT_PRESET;

        [$start, $end] = $preset === 'custom' ? self::custom($request, $now) : self::range($preset, $now);

        if ($preset === 'custom' && $start === null) {
            $preset = self::DEFAULT_PRESET;
            [$start, $end] = [null, $now->endOfDay()];
        }

        [$previousStart, $previousEnd] = self::previous($preset, $start, $end);

        $account = null;
        $website = null;

        if (($accountId = $request->string('partner')->toString()) !== '') {
            $account = BusinessAccount::query()->where('public_id', $accountId)->first(['id', 'public_id', 'name']);
        }

        if (($websiteId = $request->string('website')->toString()) !== '') {
            $accountKey = $account?->id;

            $website = Website::query()
                ->where('public_id', $websiteId)
                ->when($accountKey !== null, fn ($q) => $q->where('business_account_id', $accountKey))
                ->first(['id', 'public_id', 'name', 'business_account_id']);
        }

        return new self(
            $preset,
            $start,
            $end,
            $previousStart,
            $previousEnd,
            $account?->id,
            $account?->public_id,
            $account?->name,
            $website?->id,
            $website?->public_id,
            $website?->name,
        );
    }

    /**
     * The same filters, always scoped to one business: a partner's own
     * dashboard. Whatever partner the request names is replaced, and a website
     * is honoured only if it is this business's.
     */
    public static function forAccount(Request $request, BusinessAccount $account, ?CarbonImmutable $now = null): self
    {
        return self::fromRequest(
            $request->duplicate([...$request->query(), 'partner' => $account->public_id]),
            $now,
        );
    }

    /**
     * Today so far, compared with yesterday up to the same moment: the "Today"
     * row, whatever period the rest of the dashboard shows. A partner's own
     * dashboard passes its business; Banij's own covers every partner.
     */
    public static function today(?BusinessAccount $account = null, ?CarbonImmutable $now = null): self
    {
        $now ??= CarbonImmutable::now();

        return new self(
            'today',
            $now->startOfDay(),
            $now,
            $now->subDay()->startOfDay(),
            $now->subDay(),
            $account?->id,
            $account?->public_id,
            $account?->name,
            null,
            null,
            null,
        );
    }

    /**
     * The days a preset covers, as of now.
     *
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable}
     */
    private static function range(string $preset, CarbonImmutable $now): array
    {
        return match ($preset) {
            'today' => [$now->startOfDay(), $now->endOfDay()],
            'yesterday' => [$now->subDay()->startOfDay(), $now->subDay()->endOfDay()],
            'last_7_days' => [$now->subDays(6)->startOfDay(), $now->endOfDay()],
            'last_30_days' => [$now->subDays(29)->startOfDay(), $now->endOfDay()],
            'last_90_days' => [$now->subDays(89)->startOfDay(), $now->endOfDay()],
            'last_365_days' => [$now->subDays(364)->startOfDay(), $now->endOfDay()],
            'this_month' => [$now->startOfMonth(), $now->endOfDay()],
            'last_month' => [$now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()],
            'this_year' => [$now->startOfYear(), $now->endOfDay()],
            default => [null, $now->endOfDay()],
        };
    }

    /**
     * Each preset's first and last day as of now, for the date picker to draw:
     * the browser shows the server's days, it never works them out. "All time"
     * has no first day.
     *
     * @return array<string, array{from: string|null, to: string}>
     */
    public static function ranges(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $ranges = [];

        foreach (array_diff(self::PRESETS, ['custom']) as $preset) {
            [$start, $end] = self::range($preset, $now);
            $ranges[$preset] = ['from' => $start?->toDateString(), 'to' => $end->toDateString()];
        }

        return $ranges;
    }

    /**
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable}
     */
    private static function custom(Request $request, CarbonImmutable $now): array
    {
        $from = self::date($request->string('from')->toString());
        $to = self::date($request->string('to')->toString()) ?? $now;

        if ($from === null || $from->greaterThan($to)) {
            return [null, $now->endOfDay()];
        }

        // A year and a half at most: a dashboard, not an archive query.
        if ($from->diffInDays($to) > 550) {
            $from = $to->subDays(550);
        }

        return [$from->startOfDay(), $to->endOfDay()];
    }

    private static function date(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value)?->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null}
     */
    private static function previous(string $preset, ?CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($start === null) {
            return [null, null];
        }

        if ($preset === 'this_month' || $preset === 'last_month') {
            $previousStart = $start->subMonthNoOverflow()->startOfMonth();

            return [$previousStart, $preset === 'last_month' ? $previousStart->endOfMonth() : $previousStart->addDays($start->diffInDays($end))->endOfDay()];
        }

        if ($preset === 'this_year') {
            $previousStart = $start->subYear()->startOfYear();

            return [$previousStart, $previousStart->addDays($start->diffInDays($end))->endOfDay()];
        }

        $days = (int) $start->diffInDays($end->startOfDay()) + 1;

        return [$start->subDays($days), $start->subSecond()];
    }

    public function hasComparison(): bool
    {
        return $this->previousStart !== null;
    }

    /**
     * Day for up to 45 days, week for up to a year, month beyond.
     */
    public function granularity(): string
    {
        if ($this->start === null) {
            return 'month';
        }

        $days = $this->start->diffInDays($this->end);

        return match (true) {
            $days <= 45 => 'day',
            $days <= 366 => 'week',
            default => 'month',
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'period' => $this->preset,
            'from' => $this->start?->toDateString(),
            'to' => $this->end->toDateString(),
            'previous_from' => $this->previousStart?->toDateString(),
            'previous_to' => $this->previousEnd?->toDateString(),
            'partner' => $this->accountPublicId === null ? null : ['value' => $this->accountPublicId, 'label' => $this->accountName],
            'website' => $this->websitePublicId === null ? null : ['value' => $this->websitePublicId, 'label' => $this->websiteName],
            'granularity' => $this->granularity(),
            // For the date picker: today (it picks no day after it) and every preset's days.
            'today' => CarbonImmutable::now()->toDateString(),
            'ranges' => self::ranges(),
        ];
    }
}
