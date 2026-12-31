<?php

namespace App\Domain\Account\Models;

use App\Concerns\HasPublicId;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\PendingRegistrationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A registration whose email address is not verified yet (D152).
 *
 * Not an account, and nothing in it opens one: it holds what the form said
 * until the link or the code in the email is used. Then the account is made
 * from it, once, and it stays a day longer so that the browser the form was
 * filled in on can carry on when the link was opened on another device.
 *
 * @property string $public_id
 * @property string $name
 * @property string $email
 * @property string $mobile
 * @property string $password
 * @property string $country
 * @property CarbonImmutable|null $date_of_birth
 * @property string|null $gender
 * @property string|null $nationality
 * @property string $locale
 * @property string|null $referral_code
 * @property string|null $invitation
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $completed_at
 * @property int|null $user_id
 * @property CarbonImmutable $created_at
 * @property-read User|null $user
 */
class PendingRegistration extends Model
{
    /** @use HasFactory<PendingRegistrationFactory> */
    use HasFactory, HasPublicId, MassPrunable;

    /** How long somebody has to come back and verify before starting again. */
    public const DAYS = 7;

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['password'];

    protected static function newFactory(): PendingRegistrationFactory
    {
        return PendingRegistrationFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'date_of_birth' => 'immutable_date',
            'expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    /**
     * Still waiting for its address to be verified.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWaiting(Builder $query): void
    {
        $query->whereNull('completed_at')->where('expires_at', '>', now());
    }

    public function isWaiting(): bool
    {
        return $this->completed_at === null && $this->expires_at->isFuture();
    }

    /**
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()
            ->where(fn (Builder $query) => $query->whereNull('completed_at')->where('expires_at', '<', now()))
            ->orWhere('completed_at', '<', now()->subDay());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
}
