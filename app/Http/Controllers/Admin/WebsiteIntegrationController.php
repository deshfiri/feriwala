<?php

namespace App\Http\Controllers\Admin;

use App\Concerns\ResolvesWebsiteForStaff;
use App\Domain\Website\Actions\AttemptWebhookDelivery;
use App\Domain\Website\Actions\TestWebhookEndpoint;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use App\Domain\Website\Queries\HostingTrouble;
use App\Domain\Website\Queries\WebsiteConnectionStatus;
use App\Http\Controllers\Erp\WebsiteIntegrationController as PartnerWebsiteIntegrationController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * A partner storefront's connection, for platform staff (D83): every update it
 * was sent, what did not arrive and why, "Retry", "Synchronise now", and its
 * last calls. The partner's controller; see {@see ResolvesWebsiteForStaff}.
 *
 * Staff also read how the connection stands in one word and one sentence. Its
 * keys are shown, and led to, only for those who may manage integrations, as
 * on the website's own page.
 */
class WebsiteIntegrationController extends PartnerWebsiteIntegrationController
{
    use ResolvesWebsiteForStaff;

    /**
     * Send the store a signed test now, and say whether it took it (D85): what
     * a person checks after giving a store its address or secret.
     */
    public function testWebhook(Request $request, string $website, TestWebhookEndpoint $test): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        /** @var WebsiteWebhookEndpoint|null $endpoint */
        $endpoint = WebsiteWebhookEndpoint::query()->where('website_id', $record->id)->where('is_active', true)->first();

        if ($endpoint === null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('website.connection.test.no_webhook')]);

            return to_route('admin.websites.integration.show', $record->public_id);
        }

        $answer = $test->confirm($endpoint);

        Inertia::flash('toast', TestWebhookEndpoint::acknowledged($answer)
            ? ['type' => 'success', 'message' => __('website.connection.test.passed')]
            : ['type' => 'error', 'message' => __('website.connection.test.failed', [
                'answer' => (AttemptWebhookDelivery::describe($answer->status, $answer->error) ?? __('website.connection.test.not_a_store'))
                    .($answer->storeReason() !== null ? ' ('.$answer->storeReason().')' : ''),
            ])]);

        return to_route('admin.websites.integration.show', $record->public_id);
    }

    /**
     * @return array<string, mixed>
     */
    protected function extraShowProps(Request $request, Website $website): array
    {
        $managesIntegration = $request->user()?->can('manageIntegration', $website) ?? false;

        $administers = $request->user()?->can('administer', $website) ?? false;

        return [
            // Staff see the record as staff (D83): the domain's verification token.
            'website' => $this->overview->detail($website, forStaff: true),
            'connection' => app(WebsiteConnectionStatus::class)->of($website),
            // Its hosting cannot be connected to, and what to send the host (D93).
            'hosting_trouble' => app(HostingTrouble::class)->of($website),
            'can' => [
                'manage_integration' => $managesIntegration,
                // The store's address and domain verification, on this one page.
                'administer' => $administers,
                'edit_details' => $administers && $website->status !== WebsiteStatus::Closed,
            ],
            // Its status is changed here (owner, 2026-12-21).
            ...app(WebsiteController::class)->statusMoves($website),
            // Keys, webhook and setup, once on this page (owner, 2026-12-19).
            'store_keys' => app(WebsiteController::class)->storeKeys($request, $website),
            // As on the website's own page: its keys, for those who may manage them.
            // Nor the webhook, to staff who may not manage it.
            ...($managesIntegration ? [] : ['credentials' => null, 'webhook' => null]),
        ];
    }
}
