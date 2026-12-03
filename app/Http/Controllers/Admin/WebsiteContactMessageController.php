<?php

namespace App\Http\Controllers\Admin;

use App\Concerns\ResolvesWebsiteForStaff;
use App\Http\Controllers\Erp\WebsiteContactMessageController as PartnerWebsiteContactMessageController;

/**
 * A partner storefront's contact-page messages, read by platform staff on their
 * behalf. The partner's controller, unchanged; see {@see ResolvesWebsiteForStaff}.
 */
class WebsiteContactMessageController extends PartnerWebsiteContactMessageController
{
    use ResolvesWebsiteForStaff;
}
