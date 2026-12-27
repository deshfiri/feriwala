<?php

namespace App\Domain\PlatformFee\Models;

use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One rate a Platform fee has had (D140). The highest version of a category is
 * the one in force; the rest are its history. Written once, never edited.
 *
 * @property int $id
 * @property PlatformFeeCategory $category
 * @property int $version
 * @property bool $is_enabled
 * @property numeric-string $percent an exact decimal string ("1.00")
 * @property int|null $changed_by null for the rate the fee started at
 * @property CarbonImmutable $created_at
 * @property-read User|null $changedBy
 */
class PlatformFeeRate extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => PlatformFeeCategory::class,
            'version' => 'integer',
            'is_enabled' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A Platform fee rate is a record of what was charged and cannot be changed.'));
        static::deleting(fn () => throw new LogicException('A Platform fee rate is a record of what was charged and cannot be removed.'));
    }

    /**
     * Only the kinds this version of Banij knows. While a new release goes live its own
     * may already be in the table, and the version still running has to work without them.
     *
     * @param  Builder<PlatformFeeRate>  $query
     * @return Builder<PlatformFeeRate>
     */
    public function scopeKnown(Builder $query): Builder
    {
        return $query->whereIn('category', PlatformFeeCategory::cases());
    }

    /** What an order is charged at it: nothing while the fee is off. */
    public function charged(): string
    {
        return $this->is_enabled ? $this->percent : '0.00';
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
