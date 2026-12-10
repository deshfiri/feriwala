<?php

namespace App\Domain\Notification\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A short address for a text message ("/t/Ab3xK9pQ2z") that redirects to a
 * page on this site. It grants nothing: the page it leads to still checks who
 * is signed in and what they may see.
 *
 * @property int $id
 * @property string $code
 * @property string $purpose
 * @property string $target a path on this site, starting with "/"
 * @property int|null $user_id who it was sent to
 * @property CarbonImmutable|null $expires_at
 * @property int $clicks
 * @property CarbonImmutable|null $last_clicked_at
 * @property-read User|null $user
 */
class ShortLink extends Model
{
    protected $fillable = ['code', 'purpose', 'target', 'user_id', 'expires_at'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'last_clicked_at' => 'immutable_datetime',
            'clicks' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
