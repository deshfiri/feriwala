<?php

namespace App\Domain\Notification\Models;

use App\Concerns\HasPublicId;
use App\Domain\Notification\Enums\AnnouncementAudience;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An update Banij sent its partners, by email, SMS and the bell.
 *
 * @property int $id
 * @property string $public_id
 * @property list<string> $channels
 * @property AnnouncementAudience $audience
 * @property list<int>|null $account_ids
 * @property string|null $email_subject
 * @property string|null $email_body
 * @property string|null $sms_body
 * @property string $status
 * @property int $recipients
 * @property int|null $created_by
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $created_at
 * @property-read User|null $creator
 */
class PartnerAnnouncement extends Model
{
    use HasPublicId;

    public const CHANNELS = ['email', 'sms', 'bell'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'channels' => 'array',
            'audience' => AnnouncementAudience::class,
            'account_ids' => 'array',
            'recipients' => 'integer',
            'sent_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<PartnerAnnouncementDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(PartnerAnnouncementDelivery::class);
    }

    public function sends(string $channel): bool
    {
        return in_array($channel, $this->channels, true);
    }
}
