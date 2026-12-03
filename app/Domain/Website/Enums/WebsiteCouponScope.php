<?php

namespace App\Domain\Website\Enums;

/** What a website coupon applies to (D44). */
enum WebsiteCouponScope: string
{
    case All = 'all';
    case Categories = 'categories';
    case Products = 'products';
    case Brands = 'brands';
}
