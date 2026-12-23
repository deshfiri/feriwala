<?php

use App\Http\Controllers\Admin\BrandingController;
use App\Http\Controllers\Admin\CompanyProfileController;
use App\Http\Controllers\Admin\CourierSettingsController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\SmsController;
use App\Http\Controllers\Admin\SteadfastSettingsController;
use App\Http\Controllers\Admin\SystemHealthController;
use App\Http\Controllers\Admin\WholesaleOrderSettingsController;
use Illuminate\Support\Facades\Route;

/*
 * SMS, partner updates, couriers, system health, branding and company details.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * SMS (§30, P1-55). Its own permission: turning messaging off decides
 * whether customers hear about their own payments.
 */
Route::get('sms', [SmsController::class, 'index'])->name('sms.index');
Route::put('sms', [SmsController::class, 'update'])->name('sms.update');
// Per-provider credentials, encrypted at rest (§30.1, §36) -- the
// same shape as a payment gateway's own credential form.
Route::put('sms/credentials', [SmsController::class, 'updateCredentials'])->name('sms.credentials.update');
// A provider's remaining balance, and one test message through it.
Route::post('sms/balance', [SmsController::class, 'checkBalance'])->name('sms.balance');
Route::post('sms/test', [SmsController::class, 'sendTest'])->middleware('throttle:6,1')->name('sms.test');
// §30's per-event switch: one business event's texts on or off.
Route::put('sms/events', [SmsController::class, 'toggleEvent'])->name('sms.events.toggle');
// What one website SMS costs its owner, and Banij's SMTP server (D42).
Route::put('sms/website-price', [SmsController::class, 'updateWebsitePrice'])->name('sms.website-price.update');
/*
 * Admin → Notifications: what Banij tells its partners and its vendors, each
 * list on its own (`partners` or `vendors`). Reading needs notification.view;
 * writing, publishing and archiving need notification.create. The old
 * Partner updates address leads to Partner Notifications.
 */
Route::get('partner-updates', [NotificationController::class, 'legacy'])->name('partner-updates.index');
Route::prefix('notifications/{panel}')
    ->whereIn('panel', ['partners', 'vendors'])
    ->name('notifications.')
    ->group(function (): void {
        Route::get('/', [NotificationController::class, 'index'])->name('index');
        Route::get('create', [NotificationController::class, 'create'])->name('create');
        Route::get('recipients', [NotificationController::class, 'recipients'])->name('recipients');
        Route::post('/', [NotificationController::class, 'store'])->middleware('throttle:20,1')->name('store');
        Route::get('{announcement}', [NotificationController::class, 'show'])->name('show');
        Route::get('{announcement}/edit', [NotificationController::class, 'edit'])->name('edit');
        Route::put('{announcement}', [NotificationController::class, 'update'])->middleware('throttle:20,1')->name('update');
        Route::post('{announcement}/publish', [NotificationController::class, 'publish'])->middleware('throttle:10,1')->name('publish');
        Route::post('{announcement}/archive', [NotificationController::class, 'archive'])->name('archive');
        Route::delete('{announcement}', [NotificationController::class, 'destroy'])->name('destroy');
    });

Route::put('sms/mail', [SmsController::class, 'updateMail'])->name('sms.mail.update');
Route::post('sms/mail/test', [SmsController::class, 'testMail'])->middleware('throttle:6,1')->name('sms.mail.test');
// Require the order confirmation code of every storefront (platform policy).
Route::put('sms/storefront-verification', [SmsController::class, 'updateStorefrontVerification'])->name('sms.storefront-verification.update');

// Settings → Couriers: every courier's account, and the default one.
Route::get('courier', [CourierSettingsController::class, 'index'])->name('courier.index');
Route::put('courier/default', [CourierSettingsController::class, 'makeDefault'])->name('courier.default');
Route::put('courier/accounts/{courier}', [CourierSettingsController::class, 'update'])
    ->whereIn('courier', ['pathao', 'redx', 'carrybee'])->name('courier.accounts.update');
Route::post('courier/accounts/{courier}/test', [CourierSettingsController::class, 'test'])
    ->whereIn('courier', ['pathao', 'redx', 'carrybee'])->middleware('throttle:6,1')->name('courier.accounts.test');
Route::post('courier/accounts/{courier}/webhook-secret', [CourierSettingsController::class, 'rotateWebhookSecret'])
    ->whereIn('courier', ['pathao', 'redx', 'carrybee'])->middleware('throttle:6,1')->name('courier.accounts.webhook-secret');

/*
 * Steadfast's keys, switch, callback details and Test connection, behind
 * `courier.manage_integrations`. Test connection reads the balance only.
 */
Route::get('courier/steadfast', [SteadfastSettingsController::class, 'index'])->name('courier.steadfast.index');
Route::put('courier/steadfast', [SteadfastSettingsController::class, 'update'])->name('courier.steadfast.update');
Route::post('courier/steadfast/webhook-token', [SteadfastSettingsController::class, 'rotateWebhookToken'])
    ->middleware('throttle:6,1')->name('courier.steadfast.webhook-token');
Route::post('courier/steadfast/test', [SteadfastSettingsController::class, 'test'])
    ->middleware('throttle:6,1')->name('courier.steadfast.test');

/*
 * The platform's logo, browser icon and accent colour, behind `system.manage_settings`.
 * Uploads are POST because a browser cannot send a file with PUT.
 */
// Queues, workers, scheduler and failed jobs, live (Admin → System health).
Route::get('system-health', [SystemHealthController::class, 'index'])->name('system-health.index');
Route::post('system-health/failed-jobs/{failedJob}/retry', [SystemHealthController::class, 'retry'])
    ->whereUuid('failedJob')->middleware('throttle:60,1')->name('system-health.failed-jobs.retry');
Route::delete('system-health/failed-jobs/{failedJob}', [SystemHealthController::class, 'destroy'])
    ->whereUuid('failedJob')->middleware('throttle:60,1')->name('system-health.failed-jobs.destroy');
Route::delete('system-health/failed-jobs', [SystemHealthController::class, 'destroyAll'])
    ->middleware('throttle:10,1')->name('system-health.failed-jobs.destroy-all');

/*
 * Banij's legal company details, printed on every invoice and receipt:
 * legal and trading names, office contact lines, VAT BIN, TIN and trade
 * licence. Same permission as Branding (`system.manage_settings`).
 */
Route::get('settings/company', [CompanyProfileController::class, 'edit'])->name('company-profile.edit');
Route::put('settings/company', [CompanyProfileController::class, 'update'])->name('company-profile.update');

Route::get('settings/branding', [BrandingController::class, 'edit'])->name('branding.edit');
Route::put('settings/branding/accent', [BrandingController::class, 'updateAccent'])
    ->name('branding.accent.update');
Route::delete('settings/branding/accent', [BrandingController::class, 'destroyAccent'])
    ->name('branding.accent.destroy');
Route::put('settings/branding/button', [BrandingController::class, 'updateButton'])
    ->name('branding.button.update');
Route::delete('settings/branding/button', [BrandingController::class, 'destroyButton'])
    ->name('branding.button.destroy');
Route::put('settings/branding/nav', [BrandingController::class, 'updateNav'])
    ->name('branding.nav.update');
Route::delete('settings/branding/nav', [BrandingController::class, 'destroyNav'])
    ->name('branding.nav.destroy');
Route::put('settings/branding/background', [BrandingController::class, 'updateBackground'])
    ->name('branding.background.update');
Route::delete('settings/branding/background', [BrandingController::class, 'destroyBackground'])
    ->name('branding.background.destroy');
Route::post('settings/branding/{asset}', [BrandingController::class, 'update'])
    ->whereIn('asset', ['logo', 'favicon'])
    ->middleware('direct-uploads:5,1,file')
    ->name('branding.update');
Route::delete('settings/branding/{asset}', [BrandingController::class, 'destroy'])
    ->whereIn('asset', ['logo', 'favicon'])
    ->name('branding.destroy');

/*
 * The wholesale minimum order rules (D116): seen with `wholesale.view`,
 * changed with `wholesale.edit`.
 */
Route::get('settings/wholesale-orders', [WholesaleOrderSettingsController::class, 'index'])
    ->name('wholesale-order-settings.index');
Route::put('settings/wholesale-orders', [WholesaleOrderSettingsController::class, 'update'])
    ->name('wholesale-order-settings.update');
Route::post('settings/wholesale-orders/reset', [WholesaleOrderSettingsController::class, 'reset'])
    ->name('wholesale-order-settings.reset');
