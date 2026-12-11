<?php

namespace App\Domain\Order;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Models\Order;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use InvalidArgumentException;
use Throwable;

/**
 * How many days an order may stand in one stage before it is flagged as stuck
 * (D58): on the order list, in its own filter, and on the admin dashboard.
 *
 * Only stages an order is meant to move on from have a limit; Delivered,
 * Exchanged, Returned and Cancelled are where an order ends, so it is never
 * stuck there. A limit of 0 turns the alert off for that stage. Set in
 * Admin → Settings → Payments, beside the delivery attempt limit.
 */
class StuckOrderThresholds
{
    public const KEY = 'orders.stuck_after_days';

    public const CEILING = 90;

    /** Days per stage when nothing has been set. */
    public const DEFAULTS = [
        'pending' => 2,
        'confirmed' => 2,
        'processing' => 3,
        'packed' => 2,
        'shipped' => 7,
        'out_for_delivery' => 2,
        'on_hold' => 5,
        'delivery_failed' => 3,
        'partially_delivered' => 5,
        'exchange_requested' => 7,
    ];

    public function __construct(
        protected SettingsRepository $settings,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * The stages that can be stuck.
     *
     * @return list<OrderStage>
     */
    public static function stages(): array
    {
        return array_map(fn (string $stage) => OrderStage::from($stage), array_keys(self::DEFAULTS));
    }

    /**
     * Days per stage, 0 meaning off. Anything stored out of range falls back
     * to that stage's default.
     *
     * @return array<string, int>
     */
    public function days(): array
    {
        try {
            $stored = $this->settings->get(self::KEY);
        } catch (Throwable) {
            $stored = null;
        }

        $stored = is_string($stored) ? json_decode($stored, true) : $stored;
        $stored = is_array($stored) ? $stored : [];

        $days = [];

        foreach (self::DEFAULTS as $stage => $default) {
            $value = $stored[$stage] ?? null;
            $days[$stage] = is_int($value) && $value >= 0 && $value <= self::CEILING ? $value : $default;
        }

        return $days;
    }

    /**
     * The days an order has stood in its stage, when that is past the stage's
     * limit; null when it is not stuck.
     */
    public function stuckFor(Order $order, ?CarbonImmutable $now = null): ?int
    {
        $limit = $this->days()[$order->stage->value] ?? 0;

        if ($limit === 0 || $order->stage_changed_at === null) {
            return null;
        }

        $days = (int) $order->stage_changed_at->diffInDays($now ?? CarbonImmutable::now());

        return $days >= $limit ? $days : null;
    }

    /**
     * Narrow a query on orders to the stuck ones.
     *
     * @param  EloquentBuilder<Order>  $query
     * @return EloquentBuilder<Order>
     */
    public function scope(EloquentBuilder $query, ?CarbonImmutable $now = null): EloquentBuilder
    {
        $now ??= CarbonImmutable::now();
        $limits = array_filter($this->days());

        if ($limits === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $inner) use ($limits, $now): void {
            foreach ($limits as $stage => $days) {
                $inner->orWhere(fn (Builder $one) => $one
                    ->where('orders.stage', $stage)
                    ->where('orders.stage_changed_at', '<=', $now->subDays($days)));
            }
        });
    }

    /**
     * How many orders are stuck, in all and per stage.
     *
     * @return array{total: int, stages: array<string, int>}
     */
    public function counts(): array
    {
        $byStage = $this->scope(Order::query())
            ->toBase()
            ->selectRaw('orders.stage as stage, count(*) as aggregate')
            ->groupBy('orders.stage')
            ->pluck('aggregate', 'stage')
            ->map(fn (mixed $count) => (int) $count)
            ->all();

        return ['total' => array_sum($byStage), 'stages' => $byStage];
    }

    /**
     * Change the limits, audited with what they were.
     *
     * @param  array<string, int>  $days
     */
    public function configure(User $actor, array $days): void
    {
        $next = [];

        foreach (self::DEFAULTS as $stage => $default) {
            $value = $days[$stage] ?? $default;

            if ($value < 0 || $value > self::CEILING) {
                throw new InvalidArgumentException('A stuck-order limit must be between 0 and '.self::CEILING.' days.');
            }

            $next[$stage] = $value;
        }

        $before = $this->days();

        $this->settings->define(self::KEY, 'orders', SettingType::Json, self::DEFAULTS, label: 'Days in one stage before an order is flagged as stuck');
        $this->settings->set(self::KEY, $next, $actor->id);

        $this->audit->handle(new AuditEntry(
            action: 'orders.stuck_thresholds_updated',
            actorId: $actor->id,
            auditableType: null,
            auditableId: null,
            before: $before,
            after: $next,
            module: 'order',
        ));
    }
}
