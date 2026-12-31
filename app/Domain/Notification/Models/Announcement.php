<?php

namespace App\Domain\Notification\Models;

use App\Concerns\HasPublicId;
use App\Domain\Notification\Enums\AnnouncementAudience;
use App\Domain\Notification\Enums\AnnouncementKind;
use App\Domain\Notification\Enums\AnnouncementPanel;
use App\Domain\Notification\Enums\AnnouncementStatus;
use App\Models\User;
use App\Support\Localization\Locale;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A notification Banij sends its partners or its vendors (Admin → Notifications):
 * by email, SMS and the bell, with a kind as its label. Kept as a draft until
 * it is published or its scheduled time comes; then sending, sent, and in the
 * end perhaps archived, out of the bell.
 *
 * `account_ids` holds the hand-picked recipients: business accounts for
 * partners, suppliers for vendors. Each recipient and channel is one delivery.
 * `locale` is the language it is written in, whoever reads it (D157).
 *
 * @property int $id
 * @property string $public_id
 * @property AnnouncementPanel $panel
 * @property AnnouncementKind $kind
 * @property Locale $locale
 * @property list<string> $channels
 * @property AnnouncementAudience $audience
 * @property list<int>|null $account_ids
 * @property string|null $email_subject
 * @property string|null $email_body
 * @property string|null $sms_body
 * @property AnnouncementStatus $status
 * @property int $recipients
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonImmutable|null $scheduled_at
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Announcement extends Model
{
    use HasPublicId;

    public const CHANNELS = ['email', 'sms', 'bell'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'panel' => AnnouncementPanel::class,
            'kind' => AnnouncementKind::class,
            'locale' => Locale::class,
            'status' => AnnouncementStatus::class,
            'channels' => 'array',
            'audience' => AnnouncementAudience::class,
            'account_ids' => 'array',
            'recipients' => 'integer',
            'scheduled_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @return HasMany<AnnouncementDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(AnnouncementDelivery::class);
    }

    public function sends(string $channel): bool
    {
        return in_array($channel, $this->channels, true);
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeFor(Builder $query, AnnouncementPanel $panel): Builder
    {
        return $query->where('panel', $panel->value);
    }
}
