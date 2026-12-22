<?php

namespace App\Domain\Backup\Models;

use App\Concerns\HasPublicId;
use App\Concerns\HasStateMachine;
use App\Domain\Backup\Enums\BackupStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One copy of the database in the backup bucket, or a try that failed (D97).
 *
 * @property int $id
 * @property string $public_id
 * @property BackupStatus $status
 * @property int|null $requested_by null for the nightly one
 * @property string|null $object_key
 * @property int|null $bytes
 * @property string|null $sha256
 * @property string|null $error
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $removed_at deleted from the bucket, having been kept long enough
 * @property CarbonImmutable $created_at
 * @property-read User|null $requestedBy
 */
class DatabaseBackup extends Model
{
    use HasPublicId;
    use HasStateMachine;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => BackupStatus::class,
            'bytes' => 'integer',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * In the bucket now.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeKept(Builder $query): Builder
    {
        return $query->where('status', BackupStatus::Done)->whereNull('removed_at');
    }

    public static function newestGood(): ?self
    {
        /** @var self|null $backup */
        $backup = self::query()->where('status', BackupStatus::Done)->latest('finished_at')->first();

        return $backup;
    }
}
