<?php

namespace App\Domain\StoreUpdate\Models;

use App\Concerns\HasPublicId;
use App\Domain\StoreUpdate\Enums\RolloutStatus;
use App\Domain\Website\Models\Website;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One version being sent to a set of stores, one by one (D49, D51): stores staff
 * chose, the stores that update automatically once it is released, or one
 * partner's own store.
 *
 * @property int $id
 * @property string $public_id
 * @property int $store_release_id
 * @property int|null $test_website_id
 * @property string $kind push, release or partner
 * @property RolloutStatus $status
 * @property int $current_group 0 is the test store (D49's groups, kept for the record)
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
 * @property-read User|null $startedBy
 */
class StoreRollout extends Model
{
    use HasPublicId;

    /** Stores staff chose. */
    public const PUSH = 'push';

    /** Every store that updates automatically, once the version is released. */
    public const RELEASE = 'release';

    /** One partner's own store, on their request. */
    public const PARTNER = 'partner';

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

    /**
     * Every sending still under way, oldest first.
     *
     * @return Collection<int, self>
     */
    public static function open(): Collection
    {
        return self::query()->with('release')->whereIn('status', RolloutStatus::open())->orderBy('id')->get();
    }

    /** Whether trouble here says something about the version, and stops it. */
    public function stopsOnTrouble(): bool
    {
        return $this->kind !== self::PARTNER;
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
     * @return BelongsTo<User, $this>
     */
    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /**
     * @return HasMany<StoreUpdate, $this>
     */
    public function updates(): HasMany
    {
        return $this->hasMany(StoreUpdate::class);
    }
}
