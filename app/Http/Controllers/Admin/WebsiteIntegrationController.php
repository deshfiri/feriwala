<?php

namespace App\Http\Controllers\Admin;

use App\Concerns\ResolvesWebsiteForStaff;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Queries\WebsiteConnectionStatus;
use App\Http\Controllers\Erp\WebsiteIntegrationController as PartnerWebsiteIntegrationController;
use Illuminate\Http\Request;

/**
 * A partner storefront's connection, for platform staff (D80): every update it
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
     * @return array<string, mixed>
     */
    protected function extraShowProps(Request $request, Website $website): array
    {
        $managesIntegration = $request->user()?->can('manageIntegration', $website) ?? false;

        return [
            'connection' => app(WebsiteConnectionStatus::class)->of($website),
            'can' => ['manage_integration' => $managesIntegration],
            // As on the website's own page: its keys, for those who may manage them.
            ...($managesIntegration ? [] : ['credentials' => null]),
        ];
    }
}
