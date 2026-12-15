<?php

use App\Http\Controllers\Admin\StorefrontPoliciesController;
use App\Http\Controllers\Admin\TrackingMonitorController;
use App\Http\Controllers\Admin\WebsitePricingController;
use Illuminate\Support\Facades\Route;

/*
 * Rules and policies for every storefront: tracking, policy pages and pricing.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * What partners may charge for what they sell (§15.1, P5-5). Behind
 * `website.manage_settings`: deciding the bounds for every partner is
 * not the same job as administering one storefront. Rules are opened
 * and closed, never edited.
 */
// Every storefront's tracking integrations: health, queues, errors, retry.
Route::get('marketing-tracking', [TrackingMonitorController::class, 'index'])
    ->name('marketing-tracking.index');
Route::post('marketing-tracking/retry', [TrackingMonitorController::class, 'retry'])
    ->name('marketing-tracking.retry');

// The policy pages every storefront shows, kept once for all websites.
Route::get('storefront-policies', [StorefrontPoliciesController::class, 'index'])
    ->name('storefront-policies.index');
Route::put('storefront-policies', [StorefrontPoliciesController::class, 'update'])
    ->name('storefront-policies.update');

Route::get('website-pricing', [WebsitePricingController::class, 'index'])
    ->name('website-pricing.index');
Route::post('website-pricing', [WebsitePricingController::class, 'store'])
    ->name('website-pricing.store');
Route::delete('website-pricing/{rule}', [WebsitePricingController::class, 'close'])
    ->name('website-pricing.close');
