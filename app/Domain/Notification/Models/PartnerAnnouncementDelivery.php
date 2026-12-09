<?php

namespace App\Domain\Notification\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One partner, one channel, one update: sent, skipped (and why) or failed.
 *
 * @property int $id
 * @property int $partner_announcement_id
 * @property int $business_account_id
 * @property int|null $user_id
 * @property string $channel
 * @property string $status
 * @property string|null $reason
 */
class PartnerAnnouncementDelivery extends Model
{
    protected $guarded = [];

    /** @return BelongsTo<PartnerAnnouncement, $this> */
    public function announcement(): BelongsTo
    {
        return $this->belongsTo(PartnerAnnouncement::class, 'partner_announcement_id');
    }
}
