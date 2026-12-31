<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Package\Models\Package;
use App\Models\User;

/** The tabs of the Coupons page, the same whichever one is open. */
trait ListsCouponTabs
{
    /**
     * Banij's coupons by module, wholesale once Banij offers them (D44, D124), and
     * the discounts on packages (D156) for staff who may see packages.
     *
     * @return list<array{value: string, label: string, url: string}>
     */
    protected function couponTabs(User $viewer): array
    {
        $modules = config('payment.platform_coupons') ? CouponModule::cases() : [CouponModule::Package];

        $tabs = array_map(fn (CouponModule $one) => [
            'value' => $one->value,
            'label' => (string) __('billing.package_coupons.module.'.$one->value),
            'url' => route('admin.coupons.index', ['module' => $one->value]),
        ], $modules);

        if ($viewer->can('viewAny', Package::class)) {
            $tabs[] = [
                'value' => 'discounts',
                'label' => (string) __('package.offer.tab'),
                'url' => route('admin.coupons.discounts.index'),
            ];
        }

        return $tabs;
    }
}
