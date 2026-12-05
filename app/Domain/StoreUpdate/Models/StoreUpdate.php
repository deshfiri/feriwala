<?php

namespace App\Domain\StoreUpdate\Models;

use App\Domain\StoreUpdate\Enums\StoreUpdateStatus;
use App\Domain\Website\Models\Website;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version at one store.
 *
 * @property int $id
 * @property int $store_rollout_id
 * @property int $website_id
 * @property int $group_number
 * @property string $wants install or rollback
 * @property StoreUpdateStatus $status
 * @property int $attempt
 * @property int $asks
 * @property string|null $step
 * @property string|null $reason
 * @property string|null $detail
 * @property string|null $from_version
 * @property CarbonImmutable|null $asked_at
 * @property CarbonImmutable|null $heard_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read StoreRollout $rollout
 * @property-read Website $website
 */
class StoreUpdate extends Model
{
    public const INSTALL = 'install';

    public const ROLLBACK = 'rollback';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => StoreUpdateStatus::class,
            'asked_at' => 'immutable_datetime',
            'heard_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<StoreRollout, $this>
     */
    public function rollout(): BelongsTo
    {
        return $this->belongsTo(StoreRollout::class, 'store_rollout_id');
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function finish(StoreUpdateStatus $status, ?string $reason = null, ?string $detail = null): void
    {
        $this->forceFill([
            'status' => $status, 'step' => null, 'reason' => $reason, 'detail' => $detail, 'finished_at' => CarbonImmutable::now(),
        ])->save();
    }
}
