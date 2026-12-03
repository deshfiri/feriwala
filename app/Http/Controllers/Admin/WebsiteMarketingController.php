<?php

namespace App\Http\Controllers\Admin;

use App\Concerns\ResolvesWebsiteForStaff;
use App\Http\Controllers\Erp\WebsiteMarketingController as PartnerWebsiteMarketingController;

/**
 * A partner storefront's marketing and tracking integrations, managed by
 * platform staff on their behalf. The partner's controller, unchanged; see
 * {@see ResolvesWebsiteForStaff}.
 */
class WebsiteMarketingController extends PartnerWebsiteMarketingController
{
    use ResolvesWebsiteForStaff;
}
