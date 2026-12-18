<?php

namespace App\Http\Controllers\Admin;

use App\Concerns\ResolvesWebsiteForStaff;
use App\Http\Controllers\Erp\WebsiteCouponController as PartnerWebsiteCouponController;

/**
 * A partner storefront's coupons, managed by platform staff on their behalf
 * (2026-12-18). The partner's controller, unchanged; see
 * {@see ResolvesWebsiteForStaff}.
 */
class WebsiteCouponController extends PartnerWebsiteCouponController
{
    use ResolvesWebsiteForStaff;
}
