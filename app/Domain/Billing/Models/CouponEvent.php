<?php

namespace App\Domain\Billing\Models;

use App\Casts\MoneyCast;
use App\Domain\Account\Models\BusinessAccount;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing that happened to a coupon (D124): made, changed, switched, given to
 * a partner, held by a checkout, used, released, given back. Only ever added.
 *
 * @property int $id
 * @property int $coupon_id
 * @property int|null $coupon_redemption_id
 * @property int|null $business_account_id
 * @property string $event
 * @property Money|null $amount
 * @property string|null $currency_code
 * @property int|null $actor_id
 * @property array<string, mixed>|null $details
 * @property CarbonImmutable|null $created_at
 * @property-read BusinessAccount|null $businessAccount
 * @property-read User|null $actor
 */
class CouponEvent extends Model
{
    public const CREATED = 'created';

    public const CHANGED = 'changed';

    public const SWITCHED_ON = 'switched_on';

    public const SWITCHED_OFF = 'switched_off';

    public const ARCHIVED = 'archived';

    public const RESTORED = 'restored';

    public const ASSIGNED = 'assigned';

    public const UNASSIGNED = 'unassigned';

    public const HELD = 'held';

    public const USED = 'used';

    public const RELEASED = 'released';

    public const GIVEN_BACK = 'given_back';

    /** A wholesale order was changed and its coupon worked out again (D124). */
    public const ADJUSTED = 'adjusted';

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class,
            'details' => 'array',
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
     * @return BelongsTo<BusinessAccount, $this>
     */
    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
