<?php

use App\Http\Controllers\Admin\BillingController;
use App\Http\Controllers\Admin\DeliveryAttemptLimitController;
use App\Http\Controllers\Admin\PaymentGatewayController;
use App\Http\Controllers\Admin\PaymentGatewayFeeController;
use App\Http\Controllers\Admin\PaymentLogController;
use App\Http\Controllers\Admin\PlatformFeeController;
use App\Http\Controllers\Admin\PlatformFeeReportController;
use App\Http\Controllers\Admin\ReturnChargeRateController;
use App\Http\Controllers\Admin\StorefrontPaymentHubController;
use App\Http\Controllers\Admin\StuckOrderThresholdController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
 * Tax, payment gateways, payment settings and the payment trail.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * Tax rates and the rules that point at them (D19, P1-47).
 *
 * Two things, not one: a rate is what a code is worth on a date, a rule
 * is what that code applies to. Editing either in place would rewrite
 * the arithmetic of invoices already issued, so both are opened and
 * closed rather than changed.
 */
Route::post('billing/tax-rates', [BillingController::class, 'storeTaxRate'])
    ->name('billing.tax-rates.store');
Route::delete('billing/tax-rates/{rate}', [BillingController::class, 'closeTaxRate'])
    ->name('billing.tax-rates.close');
Route::post('billing/tax-rules', [BillingController::class, 'storeTaxRule'])
    ->name('billing.tax-rules.store');
Route::delete('billing/tax-rules/{rule}', [BillingController::class, 'closeTaxRule'])
    ->name('billing.tax-rules.close');

// How long an unpaid checkout stays open (§9, P1-48). Not
// retrospective: every payment carries the deadline it was given.
Route::put('billing/payment-deadline', [BillingController::class, 'updateDeadline'])
    ->name('billing.payment-deadline');

/*
 * The gateways themselves (§26.4, P1-51).
 *
 * Separate from billing rules, and behind a separate permission:
 * setting a fee changes an invoice, but holding a merchant account's
 * credentials means holding the keys to where the money lands.
 */
Route::get('gateways', [PaymentGatewayController::class, 'index'])
    ->name('gateways.index');
Route::put('gateways', [PaymentGatewayController::class, 'update'])
    ->name('gateways.update');

// A real authentication call with the stored credentials; moves no money.
Route::post('gateways/test-connection', [PaymentGatewayController::class, 'testConnection'])
    ->name('gateways.test-connection');

// Switching a gateway on is its own action: entering a store password
// is preparation, but this is the moment real customers reach it.
Route::put('gateways/enabled', [PaymentGatewayController::class, 'toggle'])
    ->name('gateways.toggle');

// Every gateway on one list with its own on/off switch — the Payments
// card in the settings hub. The switches post to `gateways.toggle`.
Route::get('settings/payments', [PaymentGatewayController::class, 'switches'])
    ->name('gateways.switches');

// The gateway every new payment goes through, like the default courier.
Route::put('settings/payments/default', [PaymentGatewayController::class, 'makeDefault'])
    ->name('gateways.default');

// The Platform fee (D140): its rates, for new orders only.
Route::put('settings/payments/platform-fee', [PlatformFeeController::class, 'update'])
    ->middleware(RequirePassword::class)
    ->name('gateways.platform-fee.update');

// The payment gateway fee (D54): its rate, and who covers it on top-ups.
Route::put('settings/payments/gateway-fee', [PaymentGatewayFeeController::class, 'update'])
    ->name('gateways.fee.update');

// The return charge rate (D55): a share of the original delivery charge.
Route::put('settings/payments/return-charge', [ReturnChargeRateController::class, 'update'])
    ->name('gateways.return-charge.update');

// How many delivery attempts an order gets (D56).
Route::put('settings/payments/delivery-attempts', [DeliveryAttemptLimitController::class, 'update'])
    ->name('gateways.delivery-attempts.update');
Route::put('settings/payments/stuck-orders', [StuckOrderThresholdController::class, 'update'])
    ->name('gateways.stuck-orders.update');

// The partner storefront payment hub: its default gateway and its switch (D41).
Route::put('settings/payments/storefront-hub', [StorefrontPaymentHubController::class, 'update'])
    ->name('gateways.storefront-hub.update');

// The rates that let a Taka payment go through an international gateway
// (D4, amended). Behind the same permission as the credentials.
Route::get('settings/payments/exchange-rates', [PaymentGatewayController::class, 'exchangeRates'])
    ->name('gateways.exchange-rates');
Route::put('settings/payments/exchange-rates', [PaymentGatewayController::class, 'updateExchangeRates'])
    ->name('gateways.exchange-rates.update');

/*
 * Payments and their gateway trail (§42, P1-54).
 *
 * Read-only, and behind `payment.view`. The screen somebody opens when
 * the money and the records disagree — including the payments that
 * arrived after their checkout closed and are waiting on a person.
 */
Route::get('payments', [PaymentLogController::class, 'index'])
    ->name('payments.index');
Route::get('payments/{payment}', [PaymentLogController::class, 'show'])
    ->name('payments.show');

/*
 * What the Platform fee brought in, was given back and is still to come (D140).
 *
 * Read-only, and behind `report.view`, as the dashboard's revenue is.
 */
Route::get('platform-fees', [PlatformFeeReportController::class, 'index'])
    ->name('platform-fees.index');
