<?php

namespace App\Domain\Website\Enums;

/** How a website coupon takes money off (D44). */
enum WebsiteCouponType: string
{
    case Fixed = 'fixed';
    case Percent = 'percent';
}
