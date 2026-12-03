<?php

namespace App\Domain\StoreUpdate\Models;

use App\Concerns\HasPublicId;
use App\Domain\StoreUpdate\Enums\RolloutStatus;
use App\Domain\Website\Models\Website;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One version being sent to the stores, group by group.
 *
 * @property int $id
 * @property string $public_id
 * @property int $store_release_id
 * @property int|null $test_website_id
 * @property RolloutStatus $status
 * @property int $current_group 0 is the test store
 * @property int|null $started_by
 * @property int|null $sent_by
 * @property string|null $stopped_because
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read StoreRelease $release
 * @property-read Website|null $testWebsite
 * @property-read User|null $sentBy
 */
class StoreRollout extends Model
{
    use HasPublicId;

    /** The last group: every store not in an earlier one. */
    public const LAST_GROUP = 3;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RolloutStatus::class,
            'sent_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public static function open(): ?self
    {
        /** @var self|null $rollout */
        $rollout = self::query()->whereIn('status', RolloutStatus::open())->first();

        return $rollout;
    }

    /**
     * @return BelongsTo<StoreRelease, $this>
     */
    public function release(): BelongsTo
    {
        return $this->belongsTo(StoreRelease::class, 'store_release_id');
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function testWebsite(): BelongsTo
    {
        return $this->belongsTo(Website::class, 'test_website_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /**
     * @return HasMany<StoreUpdate, $this>
     */
    public function updates(): HasMany
    {
        return $this->hasMany(StoreUpdate::class);
    }
}
