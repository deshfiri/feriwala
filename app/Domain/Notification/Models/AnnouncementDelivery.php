<?php

namespace App\Domain\Notification\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One notification on one channel to one recipient: a partner's business
 * account (to its owner) or a vendor (a supplier), never both. Claimed before
 * it is sent, so a retried job never sends it twice.
 *
 * @property int $id
 * @property int $announcement_id
 * @property int|null $business_account_id
 * @property int|null $supplier_id
 * @property int|null $user_id
 * @property string $channel
 * @property string $status
 * @property string|null $reason
 */
class AnnouncementDelivery extends Model
{
    protected $guarded = [];

    /** @return BelongsTo<Announcement, $this> */
    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }
}
