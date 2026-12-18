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

    public const PRESETS = ['today', 'yesterday', 'last_7_days', 'last_30_days', 'this_month', 'last_month', 'this_year', 'all_time', 'custom'];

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

        [$start, $end] = match ($preset) {
            'today' => [$now->startOfDay(), $now->endOfDay()],
            'yesterday' => [$now->subDay()->startOfDay(), $now->subDay()->endOfDay()],
            'last_7_days' => [$now->subDays(6)->startOfDay(), $now->endOfDay()],
            'last_30_days' => [$now->subDays(29)->startOfDay(), $now->endOfDay()],
            'this_month' => [$now->startOfMonth(), $now->endOfDay()],
            'last_month' => [$now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()],
            'this_year' => [$now->startOfYear(), $now->endOfDay()],
            'all_time' => [null, $now->endOfDay()],
            'custom' => self::custom($request, $now),
        };

        if ($preset === 'custom' && $start === null) {
            $preset = self::DEFAULT_PRESET;
            [$start, $end] = [null, $now->endOfDay()];
        }

        [$previousStart, $previousEnd] = self::previous($preset, $start, $end, $now);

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
     * The period alone, for a dashboard with no partner or website to narrow to:
     * a Vendor's own.
     */
    public static function forPeriod(Request $request, ?CarbonImmutable $now = null): self
    {
        return self::fromRequest(
            $request->duplicate(array_diff_key($request->query(), ['partner' => null, 'website' => null])),
            $now,
        );
    }

    /**
     * The same partner and website over another period: what the "today" and
     * "this month" figures read, whatever period the page is showing.
     */
    public function over(string $preset, ?CarbonImmutable $now = null): self
    {
        $period = self::fromRequest(Request::create('/', 'GET', ['period' => $preset]), $now);

        return new self(
            $period->preset,
            $period->start,
            $period->end,
            $period->previousStart,
            $period->previousEnd,
            $this->accountId,
            $this->accountPublicId,
            $this->accountName,
            $this->websiteId,
            $this->websitePublicId,
            $this->websiteName,
        );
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
    private static function previous(string $preset, ?CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $now): array
    {
        if ($start === null) {
            return [null, null];
        }

        // A day still running is held against yesterday up to this same time: at
        // nine in the morning a whole yesterday would always read as a collapse.
        if ($preset === 'today') {
            return [$start->subDay(), $now->subDay()];
        }

        if ($preset === 'this_month' || $preset === 'last_month') {
            $previousStart = $start->subMonthNoOverflow()->startOfMonth();

            // Never past the end of that month: on 31 December the thirty-one days
            // before would reach into December itself.
            return [$previousStart, $preset === 'last_month'
                ? $previousStart->endOfMonth()
                : $previousStart->addDays((int) $start->diffInDays($end))->endOfDay()->min($previousStart->endOfMonth())];
        }

        if ($preset === 'this_year') {
            $previousStart = $start->subYear()->startOfYear();

            return [$previousStart, $previousStart->addDays((int) $start->diffInDays($end))->endOfDay()];
        }

        $days = (int) $start->diffInDays($end->startOfDay()) + 1;

        return [$start->subDays($days), $start->subSecond()];
    }

    public function hasComparison(): bool
    {
        return $this->previousStart !== null;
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
            // Said only when the comparison stops part-way through a day.
            'previous_until' => $this->previousEnd === null || $this->previousEnd->format('H:i:s') === '23:59:59'
                ? null
                : $this->previousEnd->translatedFormat('g:i A'),
            'partner' => $this->accountPublicId === null ? null : ['value' => $this->accountPublicId, 'label' => $this->accountName],
            'website' => $this->websitePublicId === null ? null : ['value' => $this->websitePublicId, 'label' => $this->websiteName],
        ];
    }
}
