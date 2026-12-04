<?php

namespace App\Domain\Risk\Queries;

use App\Domain\Order\Models\Order;
use App\Domain\Risk\Courier\CourierHistory;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\Enums\RiskRule;
use App\Domain\Risk\Models\CourierCustomerCheck;
use App\Domain\Risk\RiskFingerprint;
use App\Domain\Risk\RiskSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Each listed order's customer, as the couriers last rated them (D47): of their
 * parcels that ended, how many in a hundred were delivered.
 *
 * Read only from what was already asked and kept — a list never calls a
 * courier service. One query for the whole page, whatever its length.
 */
class CustomerSuccessRates
{
    public function __construct(
        protected CustomerHistory $history,
        protected CourierHistory $couriers,
        protected RiskFingerprint $fingerprint,
        protected RiskSettings $settings,
    ) {}

    /**
     * @param  iterable<Order>  $orders
     * @return array<int, array{rate: int|null, parcels: int|null, tone: string}|null> by order id; null when never checked
     */
    public function for(iterable $orders): array
    {
        /** @var array<int, string> $hashes by order id */
        $hashes = [];

        foreach ($orders as $order) {
            $mobile = $this->history->mobileOf($order);
            $hash = $mobile !== null && CourierHistory::localNumber($mobile) !== null
                ? $this->fingerprint->of(RiskListKind::Mobile, $mobile)
                : null;

            if ($hash !== null) {
                $hashes[$order->id] = $hash;
            }
        }

        if ($hashes === []) {
            return [];
        }

        /** @var Collection<string, Collection<int, CourierCustomerCheck>> $checks */
        $checks = CourierCustomerCheck::query()
            ->whereIn('mobile_hash', array_values(array_unique($hashes)))
            ->where('checked_at', '>=', CarbonImmutable::now()->subDays(CourierCustomerCheck::KEEP_DAYS))
            ->get()
            ->groupBy('mobile_hash');

        $limit = $this->settings->rule(RiskRule::CourierSuccess)['limit'];
        $rates = [];

        foreach ($hashes as $orderId => $hash) {
            $known = $checks->get($hash);
            $summary = $known === null ? null : $this->couriers->summaryOf($known->keyBy('provider'));

            $rates[$orderId] = $summary === null ? null : [
                'rate' => $summary['success_rate'],
                'parcels' => $summary['total'],
                'tone' => self::tone($summary['success_rate'], $summary['total'], $limit),
            ];
        }

        return $rates;
    }

    /**
     * Below the shop's own limit is what the risk check flags (RiskRule::CourierSuccess);
     * a few parcels say nothing either way.
     */
    public static function tone(?int $rate, ?int $parcels, int $limit): string
    {
        return match (true) {
            $rate === null, $parcels !== null && $parcels < CourierHistory::ENOUGH_PARCELS => 'neutral',
            $rate < $limit => 'danger',
            $rate < min(100, $limit + 20) => 'warning',
            default => 'success',
        };
    }
}
