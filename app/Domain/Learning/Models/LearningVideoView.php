<?php

namespace App\Domain\Learning\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A playback actually started (decided 2026-12-14) — the player reported it,
 * so opening or refreshing the page is never a view.
 *
 * @property int $id
 * @property int $learning_video_id
 * @property int $user_id
 * @property int|null $business_account_id
 * @property CarbonImmutable $viewed_at
 */
class LearningVideoView extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['viewed_at' => 'immutable_datetime'];
    }
}
