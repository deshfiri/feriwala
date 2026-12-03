<?php

namespace App\Domain\Website\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\Models\Website;
use App\Domain\Website\StorefrontPolicies;
use App\Models\User;

/**
 * Change the policy pages every storefront shows, and tell every storefront.
 *
 * One wording for all websites (see {@see StorefrontPolicies}). Each website
 * Banij still serves is sent `website.updated`, so its storefront reads the new
 * text at once instead of when its cache runs out; a website without a webhook
 * simply picks it up on its next read.
 */
class ConfigureStorefrontPolicies
{
    public function __construct(
        protected SettingsRepository $settings,
        protected StorefrontPolicies $policies,
        protected AnnounceWebsiteUpdated $announce,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input  already validated against {@see StorefrontPolicies::rules()}
     */
    public function handle(User $actor, array $input): void
    {
        $before = $this->policies->all();
        $pages = StorefrontPolicies::normalise($input, fromEditor: true);

        $this->settings->define(
            StorefrontPolicies::SETTING,
            'website',
            SettingType::Json,
            null,
            label: 'Storefront policy pages',
            description: 'Privacy policy, terms of service and delivery & return policy shown on every storefront.',
        );

        $this->settings->set(StorefrontPolicies::SETTING, $pages, $actor->id);

        $this->audit->handle(new AuditEntry(
            action: 'website.storefront_policies_updated',
            actorId: $actor->id,
            after: ['changed' => array_keys(array_filter($pages, fn (array $texts, string $page) => $texts !== ($before[$page] ?? null), ARRAY_FILTER_USE_BOTH))],
            module: 'website',
        ));

        if ($pages === $before) {
            return;
        }

        Website::query()->open()->chunkById(200, function ($websites): void {
            foreach ($websites as $website) {
                $this->announce->handle($website);
            }
        });
    }
}
