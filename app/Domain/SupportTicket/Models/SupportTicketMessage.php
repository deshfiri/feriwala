<?php

namespace App\Domain\SupportTicket\Models;

use App\Concerns\HasPublicId;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One message in a ticket. `internal` is staff-only, and that is decided here,
 * in the query, never by what a page chooses to render.
 *
 * @property int $id
 * @property string $public_id
 * @property int $support_ticket_id
 * @property int|null $author_id
 * @property string $author_type
 * @property string $visibility
 * @property string $body
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable|null $edited_at when its agent last changed its words (D157)
 * @property-read User|null $author
 * @property-read SupportTicket $ticket
 */
class SupportTicketMessage extends Model
{
    use HasPublicId;

    public const PUBLIC = 'public';

    public const INTERNAL = 'internal';

    public const BY_PARTNER = 'partner';

    public const BY_STAFF = 'staff';

    /** A vendor's own message on its ticket (D137); no user behind it. */
    public const BY_VENDOR = 'vendor';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime', 'edited_at' => 'immutable_datetime'];
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopePublic(Builder $query): void
    {
        $query->where('visibility', self::PUBLIC);
    }

    public function isInternal(): bool
    {
        return $this->visibility === self::INTERNAL;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * @return BelongsTo<SupportTicket, $this>
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }

    /**
     * @return HasMany<SupportTicketAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(SupportTicketAttachment::class);
    }
}
