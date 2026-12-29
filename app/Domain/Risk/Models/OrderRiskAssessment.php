<?php

namespace App\Domain\Risk\Models;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Risk\Enums\RiskHoldState;
use App\Domain\Risk\Enums\RiskLevel;
use App\Domain\Website\Models\Website;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What fraud protection worked out about one order (D47).
 *
 * @property int $id
 * @property int $order_id
 * @property int $business_account_id
 * @property int|null $website_id
 * @property string|null $mobile_hash
 * @property string|null $ip_hash
 * @property string|null $device_hash
 * @property string|null $ip_masked
 * @property string|null $browser
 * @property bool $is_manual
 * @property int $score
 * @property RiskLevel $level
 * @property list<array{rule: string, points: int, detail?: array<string, int>}> $signals
 * @property bool $is_whitelisted
 * @property RiskHoldState $hold_state
 * @property OrderStatus|null $resume_status
 * @property CarbonImmutable|null $held_at
 * @property int|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 * @property string|null $review_note
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Order $order
 * @property-read BusinessAccount $businessAccount
 * @property-read Website|null $website
 * @property-read User|null $reviewer
 */
class OrderRiskAssessment extends Model
{
    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = [
        'score' => 0,
        'level' => 'low',
        'signals' => '[]',
        'hold_state' => 'none',
        'is_manual' => false,
        'is_whitelisted' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'score' => 'integer',
            'level' => RiskLevel::class,
            'signals' => 'array',
            'is_manual' => 'boolean',
            'is_whitelisted' => 'boolean',
            'hold_state' => RiskHoldState::class,
            'resume_status' => OrderStatus::class,
            'held_at' => 'immutable_datetime',
            'reviewed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function isHeld(): bool
    {
        return $this->hold_state === RiskHoldState::Held;
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<BusinessAccount, $this>
     */
    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class)->withoutGlobalScope(Website::WITHOUT_MANUAL_CHANNEL);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
