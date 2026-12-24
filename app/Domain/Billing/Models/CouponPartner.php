<?php

namespace App\Domain\Billing\Models;

use App\Domain\Account\Models\BusinessAccount;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A partner a coupon is limited to (`include`) or kept from (`exclude`) (D124).
 *
 * When a coupon has any `include` rows, only those partners may use it. An
 * `exclude` row refuses that partner whatever else allows them.
 *
 * @property int $id
 * @property int $coupon_id
 * @property int $business_account_id
 * @property string $rule
 * @property CarbonImmutable|null $created_at
 * @property-read BusinessAccount $businessAccount
 */
class CouponPartner extends Model
{
    public const INCLUDE = 'include';

    public const EXCLUDE = 'exclude';

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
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
}
