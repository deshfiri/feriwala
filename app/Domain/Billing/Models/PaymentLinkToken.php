<?php

namespace App\Domain\Billing\Models;

use App\Domain\Order\Models\Order;
use App\Domain\Website\Models\Website;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One Banij payment hub link (D41): the hash of an opaque token, bound to one
 * payment, its order and its website, with an expiry. The token itself is
 * never stored and never logged.
 *
 * `checkout_url` is the gateway's hosted checkout the link last opened, kept
 * encrypted (it can carry the provider's session key) and only reused for a
 * few minutes.
 *
 * @property int $id
 * @property int $payment_id
 * @property int $order_id
 * @property int $website_id
 * @property string $token_hash
 * @property CarbonImmutable $expires_at
 * @property string|null $gateway
 * @property string|null $checkout_url
 * @property CarbonImmutable|null $checkout_url_at
 * @property int $open_count
 * @property CarbonImmutable|null $first_opened_at
 * @property CarbonImmutable|null $last_opened_at
 * @property-read Payment $payment
 * @property-read Order $order
 * @property-read Website $website
 */
class PaymentLinkToken extends Model
{
    use MassPrunable;

    protected $guarded = [];

    protected $hidden = ['token_hash', 'checkout_url'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'checkout_url' => 'encrypted',
            'checkout_url_at' => 'immutable_datetime',
            'first_opened_at' => 'immutable_datetime',
            'last_opened_at' => 'immutable_datetime',
            'open_count' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class)->withoutGlobalScope(Website::WITHOUT_MANUAL_CHANNEL);
    }

    public function hasExpired(): bool
    {
        return ! $this->expires_at->isFuture();
    }

    /**
     * Links a month past their expiry: nothing reads them any more.
     *
     * @return Builder<PaymentLinkToken>
     */
    public function prunable(): Builder
    {
        return self::query()->where('expires_at', '<', now()->subDays(30));
    }
}
