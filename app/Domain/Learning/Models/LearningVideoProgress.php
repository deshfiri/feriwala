<?php

namespace App\Domain\Learning\Models;

use App\Domain\Account\Models\BusinessAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's progress through one learning video, kept across devices
 * (decided 2026-12-14): where they stopped, how much they actually watched,
 * and when they finished (90% or more).
 *
 * @property int $id
 * @property int $learning_video_id
 * @property int $user_id
 * @property int|null $business_account_id
 * @property int $position_seconds
 * @property int $watched_seconds
 * @property int|null $duration_seconds
 * @property int $percent
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable $last_watched_at
 * @property CarbonImmutable|null $completed_at
 * @property-read LearningVideo $video
 */
class LearningVideoProgress extends Model
{
    protected $table = 'learning_video_progress';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position_seconds' => 'integer',
            'watched_seconds' => 'integer',
            'duration_seconds' => 'integer',
            'percent' => 'integer',
            'started_at' => 'immutable_datetime',
            'last_watched_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<LearningVideo, $this>
     */
    public function video(): BelongsTo
    {
        return $this->belongsTo(LearningVideo::class, 'learning_video_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<BusinessAccount, $this>
     */
    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }
}
