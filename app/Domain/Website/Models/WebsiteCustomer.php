<?php

namespace App\Domain\Website\Models;

use App\Concerns\HasPublicId;
use App\Domain\Order\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer of one partner website (contract §6.2, §16.3, P5-13, P5-23).
 *
 * Keyed on the website and a normalised mobile number: **the same number on two
 * partners' shops is two customers**, and nothing here reaches across. A guest
 * is never an ERP user — no account, no KYC, no wallet.
 *
 * This is the live record, for the shop's own customer list. What an order says
 * about who placed it is the order's own snapshot, and a later edit here never
 * rewrites it.
 *
 * A customer may also hold an account on this website (D53): `registered_at`,
 * and the number and email they proved they own with a code. Accounts on two
 * websites are two accounts, whatever number or email they share.
 *
 * @property int $id
 * @property string $public_id
 * @property int $website_id
 * @property string $mobile
 * @property string $name
 * @property string|null $email
 * @property string|null $email_normalized the email trimmed and lowercased, what matching reads
 * @property string|null $storefront_customer_reference
 * @property bool $is_guest
 * @property CarbonImmutable|null $registered_at when the customer opened an account on this website
 * @property CarbonImmutable|null $mobile_verified_at
 * @property CarbonImmutable|null $email_verified_at
 * @property CarbonImmutable|null $last_order_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Website $website
 */
class WebsiteCustomer extends Model
{
    use HasPublicId;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_guest' => 'boolean',
            'registered_at' => 'immutable_datetime',
            'mobile_verified_at' => 'immutable_datetime',
            'email_verified_at' => 'immutable_datetime',
            'last_order_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** An email as it is matched and kept unique: trimmed and lowercased; null when empty. */
    public static function normaliseEmail(?string $email): ?string
    {
        $email = $email === null ? '' : mb_strtolower(trim($email));

        return $email === '' ? null : $email;
    }

    public function isRegistered(): bool
    {
        return $this->registered_at !== null;
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class)->withoutGlobalScope(Website::WITHOUT_MANUAL_CHANNEL);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
