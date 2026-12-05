<?php

namespace App\Http\Controllers\Admin;

use App\Concerns\ResolvesWebsiteForStaff;
use App\Http\Controllers\Erp\WebsiteHomeController as PartnerWebsiteHomeController;

/**
 * A partner's home page sections and product labels, arranged by platform
 * staff on their behalf: the partner's own controller, with the website found
 * among every website and `website.edit` required ({@see ResolvesWebsiteForStaff}).
 */
class WebsiteHomeController extends PartnerWebsiteHomeController
{
    use ResolvesWebsiteForStaff;
}
