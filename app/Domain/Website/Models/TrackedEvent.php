<?php

namespace App\Domain\Website\Models;

use App\Concerns\HasPublicId;
use App\Domain\Order\Models\Order;
use App\Domain\Website\Tracking\TrackingPlatform;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One server-side event Banij sends for a website to one platform, and how its
 * delivery went.
 *
 * `payload` is what is sent, already mapped to the platform's names and with
 * customer data hashed; tokens are never in it — they are added at the moment
 * of sending. `(integration_id, event_id)` is unique: asking for the same event
 * again adds to `duplicates` rather than sending it twice.
 *
 * @property int $id
 * @property string $public_id
 * @property int $website_id
 * @property int $integration_id
 * @property TrackingPlatform $platform
 * @property string $event canonical name (CommerceEvent)
 * @property string $platform_event the platform's name for it
 * @property string $event_id the deduplication id the browser tag shares
 * @property string $source browser | order | test
 * @property int|null $order_id
 * @property array<string, mixed> $payload
 * @property string $status pending | sent | failed | skipped
 * @property int $attempts
 * @property CarbonImmutable|null $next_attempt_at
 * @property int|null $response_status
 * @property string|null $last_error
 * @property int $duplicates
 * @property bool $is_test
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read WebsiteTrackingIntegration $integration
 * @property-read Website $website
 */
class TrackedEvent extends Model
{
    use HasPublicId;

    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    protected $table = 'tracking_events';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => TrackingPlatform::class,
            'payload' => 'array',
            'is_test' => 'boolean',
            'next_attempt_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<WebsiteTrackingIntegration, $this>
     */
    public function integration(): BelongsTo
    {
        return $this->belongsTo(WebsiteTrackingIntegration::class, 'integration_id');
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class)->withoutGlobalScope(Website::WITHOUT_MANUAL_CHANNEL);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
