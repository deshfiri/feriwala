<?php

namespace App\Domain\SupportTicket\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing that happened to a ticket: a status change, an assignment, a
 * transfer, a priority change. Append-only. `is_public` events appear in the
 * partner's history; the rest are staff-only.
 *
 * @property int $id
 * @property int $support_ticket_id
 * @property int|null $actor_id
 * @property string $type
 * @property string|null $from_value
 * @property string|null $to_value
 * @property string|null $reason
 * @property bool $is_public
 * @property CarbonImmutable $created_at
 * @property-read User|null $actor
 */
class SupportTicketEvent extends Model
{
    public const STATUS = 'status';

    public const ASSIGNED = 'assigned';

    public const TRANSFERRED = 'transferred';

    public const PRIORITY = 'priority';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_public' => 'boolean', 'created_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
