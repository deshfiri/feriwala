<?php

namespace App\Http\Controllers\Admin;

use App\Concerns\ResolvesWebsiteForStaff;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Queries\WebsiteConnectionStatus;
use App\Http\Controllers\Erp\WebsiteIntegrationController as PartnerWebsiteIntegrationController;
use Illuminate\Http\Request;

/**
 * A partner storefront's connection, for platform staff (2026-12-18): every
 * update it was sent, what did not arrive and why, "Retry", "Synchronise now",
 * and its last calls. The partner's controller; see {@see ResolvesWebsiteForStaff}.
 *
 * Staff also read how the connection stands in one word and one sentence, and
 * those who may manage integrations are led to where its keys are changed.
 */
class WebsiteIntegrationController extends PartnerWebsiteIntegrationController
{
    use ResolvesWebsiteForStaff;

    /**
     * @return array<string, mixed>
     */
    protected function extraShowProps(Request $request, Website $website): array
    {
        return [
            'connection' => app(WebsiteConnectionStatus::class)->of($website),
            'can' => ['manage_integration' => $request->user()?->can('manageIntegration', $website) ?? false],
        ];
    }
}
