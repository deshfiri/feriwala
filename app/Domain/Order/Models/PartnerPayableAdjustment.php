<?php

namespace App\Domain\Order\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One adjustment staff made to a payable (D126): what it stood at, what it was
 * set to, and what that raised, let go of and gave back. Written once, under the
 * key of the click that made it; the database refuses to change or remove it.
 *
 * @property int $id
 * @property string $public_id
 * @property int $partner_payable_id
 * @property string $kind
 * @property string $currency_code
 * @property Money $amount_before
 * @property Money $amount_after
 * @property Money $paid_before
 * @property Money $increased
 * @property Money $let_go
 * @property Money $refunded
 * @property string $reason
 * @property int $actor_id
 * @property string $idempotency_key
 * @property CarbonImmutable $created_at
 * @property-read PartnerPayable $payable
 * @property-read User $actor
 */
class PartnerPayableAdjustment extends Model
{
    use HasPublicId;

    public const ADJUST = 'adjust';

    public const CANCEL = 'cancel';

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_before' => MoneyCast::class,
            'amount_after' => MoneyCast::class,
            'paid_before' => MoneyCast::class,
            'increased' => MoneyCast::class,
            'let_go' => MoneyCast::class,
            'refunded' => MoneyCast::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<PartnerPayable, $this>
     */
    public function payable(): BelongsTo
    {
        return $this->belongsTo(PartnerPayable::class, 'partner_payable_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
