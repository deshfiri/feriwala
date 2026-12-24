<?php

namespace App\Domain\Billing\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A coupon's terms as they stood at one version (D124). Written once and never
 * changed: a purchase names the version it was made under, so changing the
 * coupon later changes nothing already bought.
 *
 * @property int $id
 * @property int $coupon_id
 * @property int $version
 * @property array<string, mixed> $terms
 * @property int|null $changed_by
 * @property CarbonImmutable|null $created_at
 * @property-read User|null $changer
 */
class CouponVersion extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'terms' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
