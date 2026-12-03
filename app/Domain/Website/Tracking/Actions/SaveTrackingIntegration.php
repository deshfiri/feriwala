<?php

namespace App\Domain\Website\Tracking\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Website\Actions\AnnounceWebsiteUpdated;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteTrackingIntegration;
use App\Domain\Website\Tracking\TrackingPlatform;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Save one website's settings for one platform.
 *
 * A secret field left empty keeps the secret already saved (the dashboard
 * never shows a saved secret, so an empty box means "unchanged"); `clear`
 * removes one. The audit log records which fields changed, never a value of a
 * secret. The storefront is told, so its tags follow at once.
 */
class SaveTrackingIntegration
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected AnnounceWebsiteUpdated $announce,
    ) {}

    /**
     * @param  array<string, mixed>  $input  already validated
     * @param  list<string>  $clear  secret fields to remove
     */
    public function handle(Website $website, User $actor, TrackingPlatform $platform, array $input, array $clear = []): WebsiteTrackingIntegration
    {
        /** @var WebsiteTrackingIntegration $integration */
        $integration = WebsiteTrackingIntegration::query()->firstOrNew(
            ['website_id' => $website->id, 'platform' => $platform->value],
        );

        $settings = $integration->settings ?? [];
        $credentials = $integration->credentials ?? [];
        $before = ['settings' => $settings, 'secrets' => array_keys(array_filter($credentials)), 'enabled' => (bool) $integration->is_enabled];

        foreach ([...array_keys($platform->publicFields()), ...array_keys($platform->choiceFields())] as $field) {
            if (array_key_exists($field, $input)) {
                $value = trim((string) ($input[$field] ?? ''));
                $settings[$field] = $field === 'sgtm_url' ? rtrim($value, '/') : $value;
            }
        }

        foreach (array_keys($platform->secretFields()) as $field) {
            if (in_array($field, $clear, true)) {
                unset($credentials[$field]);
            } elseif (trim((string) ($input[$field] ?? '')) !== '') {
                $credentials[$field] = trim((string) $input[$field]);
            }
        }

        // The key Google Ads uses to fetch the offline-conversion file.
        if ($platform === TrackingPlatform::Google && ($credentials['offline_feed_key'] ?? '') === '') {
            $credentials['offline_feed_key'] = Str::random(40);
        }

        $settingsChanged = $settings !== ($integration->settings ?? []) || $credentials !== ($integration->credentials ?? []);

        $integration->fill([
            'is_enabled' => (bool) ($input['is_enabled'] ?? $integration->is_enabled ?? false),
            'settings' => array_filter($settings, static fn ($v) => $v !== ''),
            'credentials' => array_filter($credentials, static fn ($v) => $v !== ''),
        ]);

        // A change to what is used to connect: the last test no longer says anything.
        if ($settingsChanged) {
            $integration->status = WebsiteTrackingIntegration::NOT_TESTED;
        }

        $integration->save();

        $this->audit->handle(new AuditEntry(
            action: 'website.tracking_saved',
            actorId: $actor->id,
            auditableType: Website::class,
            auditableId: $website->id,
            before: $before,
            after: [
                'platform' => $platform->value,
                'enabled' => $integration->is_enabled,
                'settings' => $integration->settings,
                // Which secrets are set, never what they are.
                'secrets' => array_keys(array_filter($integration->credentials ?? [])),
            ],
            accountId: $website->business_account_id,
            module: 'website',
            isSensitive: true,
        ));

        $this->announce->handle($website);

        return $integration;
    }
}
