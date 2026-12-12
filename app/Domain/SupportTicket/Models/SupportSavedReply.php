<?php

namespace App\Domain\SupportTicket\Models;

use App\Concerns\HasPublicId;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message an agent writes once and sends again from the reply box.
 *
 * No owner: the team's, shared with every agent. An owner: that agent's own.
 *
 * @property int $id
 * @property string $public_id
 * @property int|null $user_id
 * @property string $title
 * @property string $shortcut
 * @property string $body
 * @property int $usage_count
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class SupportSavedReply extends Model
{
    use HasPublicId;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'usage_count' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isTeams(): bool
    {
        return $this->user_id === null;
    }

    /**
     * The team's replies and this agent's own: what their reply box offers.
     *
     * @param  Builder<SupportSavedReply>  $query
     * @return Builder<SupportSavedReply>
     */
    public function scopeAvailableTo(Builder $query, User $agent): Builder
    {
        return $query->where(fn (Builder $inner) => $inner->whereNull('user_id')->orWhere('user_id', $agent->id));
    }
}
