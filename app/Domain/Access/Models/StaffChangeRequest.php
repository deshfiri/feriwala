<?php

namespace App\Domain\Access\Models;

use App\Concerns\HasPublicId;
use App\Concerns\HasStateMachine;
use App\Domain\Access\Enums\StaffChange;
use App\Domain\Access\Enums\StaffChangeRequestStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change one Super Admin asked to make to another Super Admin's login,
 * waiting for, or decided by, the person it is about.
 *
 * @property int $id
 * @property string $public_id
 * @property int $requester_id
 * @property int $subject_id
 * @property StaffChange $change
 * @property list<string>|null $roles
 * @property string $reason
 * @property StaffChangeRequestStatus $status
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 * @property CarbonImmutable $created_at
 * @property-read User $requester
 * @property-read User $subject
 */
class StaffChangeRequest extends Model
{
    use HasPublicId, HasStateMachine;

    /** How long a request waits for its answer before it lapses. */
    public const EXPIRES_AFTER_DAYS = 7;

    protected $guarded = [];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return [
            'change' => StaffChange::class,
            'roles' => 'array',
            'status' => StaffChangeRequestStatus::class,
            'expires_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', StaffChangeRequestStatus::Pending->value)
            ->where('expires_at', '>', now());
    }

    public function isOpen(): bool
    {
        return $this->status === StaffChangeRequestStatus::Pending && $this->expires_at->isFuture();
    }
}
