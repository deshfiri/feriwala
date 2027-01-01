<?php

use App\Http\Controllers\Erp\InvoiceController;
use App\Http\Controllers\Erp\PackageChangeController;
use App\Http\Controllers\Erp\ReceiptController;
use App\Http\Controllers\Erp\RenewalController;
use App\Http\Controllers\Erp\StaffController;
use App\Http\Controllers\Erp\SubscriptionController;
use App\Http\Controllers\Settings\BillingAddressController;
use App\Http\Controllers\Settings\BusinessDetailsController;
use App\Http\Controllers\Settings\BusinessLogoController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Routing\RedirectController;
use Illuminate\Support\Facades\Route;

/*
 * The business gate applies here too. Profile and security are two of the seven
 * §5.4 areas and pass its allow-list; staff management does not, and would
 * otherwise be reachable by an account that has not paid for the package whose
 * staff limit governs it.
 */
Route::middleware(['auth', 'business.activated'])->group(function () {
    /*
     * `Route::redirect()` answers every HTTP verb, which now includes QUERY, and
     * Wayfinder's generated TypeScript has no such method — so `tsc` failed on
     * the generated RedirectController. A settings index only ever needs to be
     * opened, so this is the same framework redirect on GET and HEAD alone.
     */
    Route::match(['GET', 'HEAD'], 'settings', RedirectController::class)
        ->defaults('destination', '/settings/profile')
        ->defaults('status', 302)
        ->name('profile.index');

    /*
     * The account's own subscription (§8.2).
     *
     * In the first group, which is not gated on `verified`, and named
     * `subscription.` so the §5.4 allow-list can carry it: "what did I choose
     * and what will it cost" is a question an applicant asks *before* paying,
     * and a screen that appears only after the money clears answers it too
     * late.
     */
    Route::get('settings/subscription', [SubscriptionController::class, 'show'])
        ->name('subscription.show');

    /*
     * Renewing a term (§8.2, §8.4).
     *
     * Named under `subscription.` so it passes the §5.4 allow-list: §8.4 keeps
     * "limited access to Payment and renewal modules" open after a term has run
     * out, and a renewal page that closes at expiry closes exactly when it is
     * needed. Self-scoped — the account comes from the membership, so there is
     * no subscription identifier in either URL.
     */
    // Invoices and receipts live under Finance now (D68); the old Settings
    // addresses keep working for anything that still links to them.
    Route::get('settings/invoices', fn () => redirect('/invoices', 301))->name('subscription.invoices.moved');
    Route::get('settings/invoices/{rest}', fn (string $rest) => redirect('/invoices/'.$rest, 301))->where('rest', '.*')->name('subscription.invoices.moved-item');
    Route::get('settings/receipts', fn () => redirect('/receipts', 301))->name('subscription.receipts.moved');
    Route::get('settings/receipts/{rest}', fn (string $rest) => redirect('/receipts/'.$rest, 301))->where('rest', '.*')->name('subscription.receipts.moved-item');

    /*
     * Invoices and package payment history (§8.2).
     *
     * Named under `subscription.` so the §5.4 allow-list carries them: an
     * account still deciding whether to pay, or one whose term has lapsed,
     * needs to be able to read what it was billed.
     */
    Route::get('invoices', [InvoiceController::class, 'index'])
        ->name('subscription.invoices.index');
    Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])
        ->name('subscription.invoices.show');
    Route::get('invoices/{invoice}/pdf', [InvoiceController::class, 'download'])
        ->name('subscription.invoices.pdf');
    Route::get('invoices/{invoice}/print', [InvoiceController::class, 'print'])
        ->name('subscription.invoices.print');

    /*
     * Receipts (§26.4). An invoice says what was owed; a receipt says what was
     * actually taken, when, and through which provider. Named under the same
     * prefix for the same reason: an account needs to be able to produce proof
     * of what it has paid whatever state it is in.
     */
    Route::get('receipts', [ReceiptController::class, 'index'])
        ->name('subscription.receipts.index');
    Route::get('receipts/{payment}', [ReceiptController::class, 'show'])
        ->name('subscription.receipts.show');
    Route::get('receipts/{payment}/pdf', [ReceiptController::class, 'download'])
        ->name('subscription.receipts.pdf');
    Route::get('receipts/{payment}/print', [ReceiptController::class, 'print'])
        ->name('subscription.receipts.print');

    /*
     * Cancelling a term (§8.2). In the same group as renewal, because an
     * account whose package has lapsed may want to end it rather than renew,
     * and both are reached from the same screen.
     */
    Route::post('settings/subscription/cancel', [SubscriptionController::class, 'cancel'])
        ->name('subscription.cancel');

    Route::get('settings/subscription/renew', [RenewalController::class, 'show'])
        ->name('subscription.renew.show');
    Route::post('settings/subscription/renew', [RenewalController::class, 'pay'])
        ->name('subscription.renew.pay');
    // A coupon code for the renewal (D124): kept, never spent until payment.
    Route::post('settings/subscription/renew/coupon', [RenewalController::class, 'applyCoupon'])
        ->middleware('throttle:coupon-codes')
        ->name('subscription.renew.coupon');

    /*
     * Moving to another package (§8.3). Same group and the same reasoning: an
     * account whose term is running out may need to move plan as much as renew,
     * and both are payment paths §8.4 keeps open.
     */
    Route::get('settings/subscription/change', [PackageChangeController::class, 'index'])
        ->name('subscription.change.index');
    Route::post('settings/subscription/change', [PackageChangeController::class, 'store'])
        ->name('subscription.change.store');
    // The checkout for one move up, the same page as buying a package (D136).
    Route::get('settings/subscription/change/{package:slug}/checkout', [PackageChangeController::class, 'checkout'])
        ->name('subscription.change.checkout');
    // A coupon code for an upgrade (D124): kept, never spent until payment.
    Route::post('settings/subscription/change/coupon', [PackageChangeController::class, 'applyCoupon'])
        ->middleware('throttle:coupon-codes')
        ->name('subscription.change.coupon');

    /*
     * The billing address every online payment is made with, on any gateway.
     * Named under `subscription.` so the §5.4 allow-list carries it: a new
     * Partner pays for their package before activation, and may want to see
     * or correct the address they pay with.
     */
    Route::get('settings/billing-address', [BillingAddressController::class, 'edit'])
        ->name('subscription.billing-address.edit');
    Route::put('settings/billing-address', [BillingAddressController::class, 'update'])
        ->name('subscription.billing-address.update');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('settings/profile/photo', [ProfileController::class, 'updatePhoto'])->middleware(['throttle:10,1', 'direct-uploads:5,1,photo'])->name('profile.photo.update');
    Route::delete('settings/profile/photo', [ProfileController::class, 'destroyPhoto'])->name('profile.photo.destroy');
    Route::patch('settings/profile/business', [BusinessDetailsController::class, 'update'])->name('profile.business.update');
    Route::post('settings/profile/business-logo', [BusinessLogoController::class, 'update'])->middleware(['throttle:10,1', 'direct-uploads:5,1,logo'])->name('profile.business-logo.update');
    Route::delete('settings/profile/business-logo', [BusinessLogoController::class, 'destroy'])->name('profile.business-logo.destroy');

    // Nobody deletes or erases their own account, and there is no request to
    // do so either: an account is only ever deactivated, by authorised staff
    // (config/accounts.php). There is deliberately no DELETE settings/profile.
});

Route::middleware(['auth', 'verified', 'business.activated'])->group(function () {
    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    /*
     * Ending sessions elsewhere (§6).
     *
     * Behind password confirmation, like the screen they are reached from:
     * someone who walks up to an unattended laptop must not be able to sign the
     * owner out of everywhere else and keep the one session they are sitting at.
     */
    Route::delete('settings/security/sessions', [SecurityController::class, 'destroyOtherSessions'])
        ->middleware(RequirePassword::class)
        ->name('security.sessions.purge');

    Route::delete('settings/security/sessions/{session}', [SecurityController::class, 'destroySession'])
        ->middleware(RequirePassword::class)
        ->name('security.sessions.destroy');

    /*
     * Appearance left Settings (owner, 2026-12-27): light, dark and system
     * are in the top bar on every page. The old address still opens, on the
     * profile, so a bookmark or an old link does not end on an error.
     */
    Route::get('settings/appearance', fn () => redirect()->route('profile.edit'))->name('appearance.edit');

    /*
     * Staff (§8.1, D1).
     *
     * No account segment. Every route here resolves the account from the
     * signed-in person's membership, so there is no identifier to swap for
     * somebody else's — and no switcher, because there is nothing to switch
     * between. Staff are addressed by their own public id and looked up inside
     * the caller's account.
     */
    /*
     * Staff is a package facility (§8.1), so it carries the entitlement gate as
     * well as the policies. The policies answer "may *this person* manage
     * staff"; the gate answers "did this account buy staff at all" — different
     * questions, and hiding the nav entry answers neither to somebody who types
     * the URL (P1-11).
     */
    Route::middleware('entitled:staff_limit,staff')->group(function () {
        Route::get('settings/staff', [StaffController::class, 'index'])->name('staff.index');
        Route::post('settings/staff/invitations', [StaffController::class, 'invite'])
            ->middleware('restricted:team_management')
            ->name('staff.invitations.store');
        Route::delete('settings/staff/invitations/{invitation}', [StaffController::class, 'revokeInvitation'])
            ->middleware('restricted:team_management')
            ->name('staff.invitations.destroy');
        Route::patch('settings/staff/{staff}', [StaffController::class, 'updateRole'])
            ->middleware('restricted:team_management')
            ->name('staff.update');
        Route::delete('settings/staff/{staff}', [StaffController::class, 'remove'])
            ->middleware('restricted:team_management')
            ->name('staff.destroy');
    });
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
