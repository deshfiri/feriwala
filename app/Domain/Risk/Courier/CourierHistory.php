<?php

namespace App\Domain\Risk\Courier;

use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\Models\CourierCustomerCheck;
use App\Domain\Risk\RiskFingerprint;
use App\Domain\Risk\RiskSettings;
use Carbon\CarbonImmutable;
use Illuminate\Log\LogManager;
use Illuminate\Support\Collection;

/**
 * A customer's record with the courier companies (D47).
 *
 * Every switched-on service is asked, its answer kept for a while under the
 * number's hash, and one that fails spoils nothing for the others. A failure is
 * never kept, so it is never mistaken for a clean record.
 */
class CourierHistory
{
    /** Fewer parcels than this say nothing about a rate. */
    public const ENOUGH_PARCELS = 3;

    public function __construct(
        protected SteadfastHistory $steadfast,
        protected PathaoHistory $pathao,
        protected BdCourierHistory $bdcourier,
        protected CourierHistorySettings $settings,
        protected RiskSettings $risk,
        protected RiskFingerprint $fingerprint,
        protected LogManager $log,
    ) {}

    /**
     * @return array<string, CourierHistoryProvider>
     */
    public function providers(): array
    {
        return [
            $this->steadfast->code() => $this->steadfast,
            $this->pathao->code() => $this->pathao,
            $this->bdcourier->code() => $this->bdcourier,
        ];
    }

    /**
     * The services that are switched on and have what they need.
     *
     * @return array<string, CourierHistoryProvider>
     */
    public function ready(): array
    {
        return array_filter(
            $this->providers(),
            fn (CourierHistoryProvider $provider) => $this->settings->enabled($provider->code()) && $provider->isConfigured(),
        );
    }

    /**
     * What is remembered, without asking anybody.
     *
     * @return Collection<string, CourierCustomerCheck> by service
     */
    public function remembered(string $mobile): Collection
    {
        return CourierCustomerCheck::query()
            ->where('mobile_hash', $this->fingerprint->of(RiskListKind::Mobile, $mobile))
            ->where('checked_at', '>=', CarbonImmutable::now()->subDays(CourierCustomerCheck::KEEP_DAYS))
            ->get()
            ->keyBy('provider');
    }

    /** Whether a switched-on service has not been asked lately. */
    public function needsAsking(string $mobile): bool
    {
        $known = $this->remembered($mobile);

        foreach (array_keys($this->ready()) as $code) {
            if (! $this->isFresh($known->get($code))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ask the services whose answer is old or missing.
     *
     * @param  list<string>|null  $only  these services, or every one
     * @return array<string, string> what went wrong, by service
     */
    public function ask(string $mobile, ?array $only = null): array
    {
        $local = self::localNumber($mobile);

        if ($local === null) {
            return [];
        }

        $known = $this->remembered($mobile);
        $problems = [];

        foreach ($this->ready() as $code => $provider) {
            if (($only !== null && ! in_array($code, $only, true)) || $this->isFresh($known->get($code))) {
                continue;
            }

            try {
                $records = $provider->lookup($local);
            } catch (CourierHistoryUnavailable $unavailable) {
                // Never the number, never what they sent.
                $this->log->warning('Courier history not available', ['service' => $code, 'why' => $unavailable->why]);
                $problems[$code] = $unavailable->label();

                continue;
            }

            CourierCustomerCheck::query()->updateOrCreate(
                ['mobile_hash' => $this->fingerprint->of(RiskListKind::Mobile, $mobile), 'provider' => $code],
                ['records' => array_map(fn (CourierRecord $record) => $record->toArray(), $records), 'checked_at' => CarbonImmutable::now()],
            );
        }

        return $problems;
    }

    /**
     * Every courier once, from whatever the services said. A courier's own
     * answer is kept beside another service's counts for it, never added to them.
     *
     * @param  Collection<string, CourierCustomerCheck>  $checks
     * @return list<CourierRecord>
     */
    public function recordsOf(Collection $checks): array
    {
        /** @var array<string, CourierRecord> $merged */
        $merged = [];

        foreach ($checks as $check) {
            foreach ($check->records as $stored) {
                $record = CourierRecord::fromArray($stored);

                if ($record->courier === '') {
                    continue;
                }

                $have = $merged[$record->courier] ?? null;
                $counts = $have !== null && $have->total !== null ? $have : $record;
                $other = $counts === $have ? $record : $have;
                $merged[$record->courier] = new CourierRecord(
                    courier: $record->courier,
                    total: $counts->total,
                    delivered: $counts->delivered,
                    returned: $counts->returned,
                    successRate: $counts->successRate ?? $other?->successRate,
                    rating: $counts->rating ?? $other?->rating,
                    reports: max($counts->reports, $other->reports ?? 0),
                );
            }
        }

        return array_values($merged);
    }

    /**
     * All the couriers together, or null when nothing is known.
     *
     * @param  Collection<string, CourierCustomerCheck>  $checks
     * @return array{total: int|null, delivered: int|null, returned: int|null, success_rate: int|null, reports: int}|null
     */
    public function summaryOf(Collection $checks): ?array
    {
        $records = collect($this->recordsOf($checks));

        if ($records->isEmpty()) {
            return null;
        }

        $counted = $records->filter(fn (CourierRecord $record) => $record->total !== null);
        $total = (int) $counted->sum('total');
        $delivered = (int) $counted->sum('delivered');

        // Without counts there are only the couriers' own rates: the lowest one
        // is the careful reading.
        $rates = $records->map(fn (CourierRecord $record) => $record->successRate)->filter(fn (?int $rate) => $rate !== null);

        return [
            'total' => $counted->isEmpty() ? null : $total,
            'delivered' => $counted->isEmpty() ? null : $delivered,
            'returned' => $counted->isEmpty() ? null : (int) $counted->sum('returned'),
            'success_rate' => match (true) {
                $total > 0 => intdiv($delivered * 100 + intdiv($total, 2), $total),
                $rates->isNotEmpty() => (int) $rates->min(),
                default => null,
            },
            'reports' => (int) $records->sum('reports'),
        ];
    }

    protected function isFresh(?CourierCustomerCheck $check): bool
    {
        return $check !== null
            && $check->checked_at->greaterThan(CarbonImmutable::now()->subHours(max(1, $this->risk->number('courier_cache_hours'))));
    }

    /** The number as the services take it: 01XXXXXXXXX, Bangladesh only. */
    public static function localNumber(string $mobile): ?string
    {
        return preg_match('/^\+880(1[3-9]\d{8})$/', $mobile, $match) === 1 ? '0'.$match[1] : null;
    }
}
