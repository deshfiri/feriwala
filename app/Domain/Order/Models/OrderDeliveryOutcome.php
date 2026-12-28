<?php

namespace App\Domain\Order\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\ProductAcceptance;
use App\Domain\Order\Enums\ReturnProgress;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One confirmed account of what happened to a shipped order (D55).
 *
 * Append-only: the database refuses to update or delete a row. A correction is
 * the next revision of the same order, pointing at the one it replaces. The
 * order's current outcome is its latest revision.
 *
 * @property int $id
 * @property string $public_id
 * @property int $order_id
 * @property int $revision
 * @property int $attempt
 * @property int|null $supersedes_id
 * @property DeliveryOutcome $outcome
 * @property OrderDeliveryStatus $delivery_status_before
 * @property OrderDeliveryStatus $delivery_status_after
 * @property string $payment_method
 * @property string $currency_code
 * @property Money $original_cod_amount
 * @property Money|null $collected_cod_amount
 * @property Money $cod_adjustment_amount
 * @property string|null $adjustment_reason
 * @property Money $original_delivery_charge
 * @property Money|null $delivery_charge_collected
 * @property ProductAcceptance|null $product_acceptance
 * @property ReturnProgress $return_status
 * @property string|null $return_charge_percent
 * @property Money $return_charge_amount
 * @property ChargeResponsibility|null $responsibility
 * @property array<string, string>|null $responsibility_split
 * @property array<int, int>|null $kept_quantities a partial delivery's units kept, by order line id (D65)
 * @property string|null $courier_reference
 * @property string|null $remarks
 * @property string|null $evidence_path
 * @property string $source
 * @property int|null $actor_id
 * @property CarbonImmutable $created_at
 * @property-read Order $order
 * @property-read User|null $actor
 */
class OrderDeliveryOutcome extends Model
{
    use HasPublicId;

    public const UPDATED_AT = null;

    public const SOURCE_STAFF = 'staff';

    public const SOURCE_COURIER = 'courier';

    protected $guarded = [];

    protected static function booted(): void
    {
        // What the customer kept decides what a partly delivered order reads as (D74),
        // and the order's own save does not see a count.
        static::created(function (OrderDeliveryOutcome $outcome): void {
            if ($outcome->delivery_status_after === OrderDeliveryStatus::PartiallyDelivered) {
                Order::query()->find($outcome->order_id)?->refreshStage();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'outcome' => DeliveryOutcome::class,
            'delivery_status_before' => OrderDeliveryStatus::class,
            'delivery_status_after' => OrderDeliveryStatus::class,
            'original_cod_amount' => MoneyCast::class,
            'collected_cod_amount' => MoneyCast::class,
            'cod_adjustment_amount' => MoneyCast::class,
            'original_delivery_charge' => MoneyCast::class,
            'delivery_charge_collected' => MoneyCast::class,
            'product_acceptance' => ProductAcceptance::class,
            'return_status' => ReturnProgress::class,
            'return_charge_amount' => MoneyCast::class,
            'responsibility' => ChargeResponsibility::class,
            'responsibility_split' => 'array',
            'kept_quantities' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return HasMany<OrderDeliveryCharge, $this> */
    public function charges(): HasMany
    {
        return $this->hasMany(OrderDeliveryCharge::class);
    }

    /**
     * A partial delivery's units the customer did not keep, by order line id
     * (D65). Empty for any other outcome.
     *
     * @return array<int, int>
     */
    public function returnedQuantities(Order $order): array
    {
        if ($this->outcome !== DeliveryOutcome::PartiallyDelivered || ! is_array($this->kept_quantities)) {
            return [];
        }

        $returned = [];

        foreach ($order->items as $item) {
            $kept = (int) ($this->kept_quantities[$item->id] ?? $item->quantity);
            $returned[$item->id] = max(0, $item->quantity - min($kept, $item->quantity));
        }

        return array_filter($returned);
    }

    /**
     * Whether staff counted this partial delivery and the customer kept none of it
     * (D74): nothing was sold, whatever the courier called it.
     */
    public function nothingKept(): bool
    {
        return $this->outcome === DeliveryOutcome::PartiallyDelivered
            && is_array($this->kept_quantities)
            && array_sum($this->kept_quantities) === 0;
    }

    /**
     * The outcome as screens name it (D74): a partial delivery is called by what the
     * customer kept of it. Nothing is a failed delivery, everything is delivered, and
     * only some of it is partly delivered.
     */
    public function shownAs(Order $order): DeliveryOutcome
    {
        return match (true) {
            $this->nothingKept() => DeliveryOutcome::FailedDelivery,
            $this->outcome === DeliveryOutcome::PartiallyDelivered
                && is_array($this->kept_quantities)
                && $this->returnedQuantities($order) === [] => DeliveryOutcome::Delivered,
            default => $this->outcome,
        };
    }

    /**
     * Whether this is a partial delivery's count first saved after the profit was
     * credited (D74): the credit was for the whole order, and what it says now
     * decides. A count made in time and only confirmed again since, as when its
     * parcel arrives, is not.
     */
    public function countedAfter(?CarbonImmutable $creditedAt): bool
    {
        return $creditedAt !== null
            && $this->outcome === DeliveryOutcome::PartiallyDelivered
            && $this->kept_quantities !== null
            && $this->created_at->greaterThan($creditedAt)
            && self::query()
                ->where('order_id', $this->order_id)
                ->where('attempt', $this->attempt)
                ->where('outcome', DeliveryOutcome::PartiallyDelivered->value)
                ->whereNotNull('kept_quantities')
                ->where('created_at', '<=', $creditedAt)
                ->doesntExist();
    }

    /**
     * Whether the order was partly delivered and nobody has recorded how many
     * units the customer kept (D74): the courier's word alone, or an outcome saved
     * without them. Nothing is earned on it until somebody does.
     */
    public static function awaitsCount(Order $order): bool
    {
        if ($order->delivery_status !== OrderDeliveryStatus::PartiallyDelivered || $order->cancelled_at !== null) {
            return false;
        }

        $outcome = self::currentFor($order);

        return $outcome === null || $outcome->outcome !== DeliveryOutcome::PartiallyDelivered || $outcome->kept_quantities === null;
    }

    /**
     * Whether the customer kept part or all of a partly delivered order, and staff
     * recorded it: what was kept was paid for at the door. The order stays partly
     * delivered for good (D74), so its delivery status alone never says so.
     */
    public static function keptAndCounted(Order $order): bool
    {
        return (int) self::unitsKept($order) > 0;
    }

    /**
     * How many units of a partly delivered order the customer kept, as staff
     * recorded it (D74): 0 when they kept nothing, null while nobody has counted
     * or when the order is not partly delivered.
     */
    public static function unitsKept(Order $order): ?int
    {
        $count = self::countFor($order);

        return $count === null ? null : (int) array_sum((array) $count->kept_quantities);
    }

    /** The outcome that says what the customer kept of a partly delivered order, once staff recorded it (D74). */
    public static function countFor(Order $order): ?self
    {
        if ($order->delivery_status !== OrderDeliveryStatus::PartiallyDelivered) {
            return null;
        }

        $outcome = self::currentFor($order);

        return $outcome?->outcome === DeliveryOutcome::PartiallyDelivered && is_array($outcome->kept_quantities) ? $outcome : null;
    }

    /** The order's current outcome: its latest revision, if staff recorded one. */
    public static function currentFor(Order $order): ?self
    {
        /** @var self|null $outcome */
        $outcome = self::query()->where('order_id', $order->id)->orderByDesc('revision')->first();

        return $outcome;
    }

    /** Whether staff recorded a reduced COD collection, with a reason, on a delivered or partly delivered order. */
    public function hasApprovedCodAdjustment(): bool
    {
        return in_array($this->outcome, [DeliveryOutcome::Delivered, DeliveryOutcome::PartiallyDelivered], true)
            && $this->collected_cod_amount !== null
            && $this->cod_adjustment_amount->isPositive()
            && trim((string) $this->adjustment_reason) !== '';
    }
}
