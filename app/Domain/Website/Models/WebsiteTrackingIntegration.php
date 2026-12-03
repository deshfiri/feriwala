<?php

namespace App\Domain\Website\Models;

use App\Concerns\HasPublicId;
use App\Domain\Website\Tracking\TrackingPlatform;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One website's connection to one tracking platform.
 *
 * `credentials` are encrypted at rest and hidden from serialisation: nothing
 * that renders a page or answers an API call can carry a server-side token.
 *
 * @property int $id
 * @property string $public_id
 * @property int $website_id
 * @property TrackingPlatform $platform
 * @property bool $is_enabled
 * @property array<string, string>|null $settings public ids and switches
 * @property array<string, string>|null $credentials server-side secrets
 * @property string $status not_tested | connected | failing
 * @property CarbonImmutable|null $status_checked_at
 * @property CarbonImmutable|null $last_success_at
 * @property CarbonImmutable|null $last_failure_at
 * @property string|null $last_error
 * @property CarbonImmutable|null $feed_last_fetched_at
 * @property int|null $feed_item_count
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Website $website
 */
class WebsiteTrackingIntegration extends Model
{
    use HasPublicId;

    public const NOT_TESTED = 'not_tested';

    public const CONNECTED = 'connected';

    public const FAILING = 'failing';

    protected $guarded = [];

    protected $hidden = ['credentials'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => TrackingPlatform::class,
            'is_enabled' => 'boolean',
            'settings' => 'array',
            'credentials' => 'encrypted:array',
            'status_checked_at' => 'immutable_datetime',
            'last_success_at' => 'immutable_datetime',
            'last_failure_at' => 'immutable_datetime',
            'feed_last_fetched_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    /**
     * @return HasMany<TrackedEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(TrackedEvent::class, 'integration_id');
    }

    public function setting(string $key): string
    {
        return (string) (($this->settings ?? [])[$key] ?? '');
    }

    public function secret(string $key): string
    {
        return (string) (($this->credentials ?? [])[$key] ?? '');
    }

    /** Switched on and with what server-side events need. */
    public function sendsServerEvents(): bool
    {
        return $this->is_enabled && $this->platform->serverReady($this->settings ?? [], $this->credentials ?? []);
    }
}
