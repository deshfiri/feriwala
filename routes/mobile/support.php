<?php

use App\Http\Controllers\Api\Mobile\V1\Support\SupportTicketController;
use Illuminate\Support\Facades\Route;

/*
 * A Partner's support tickets with Banij, as the web `support.*` screens offer
 * them. Open before activation (§5.4), so outside `mobile.activated`: a partner
 * still onboarding is exactly who needs help. Scoped to the signed-in account
 * and needs `support:manage`; another account's ticket or file is a 404.
 */
Route::prefix('support/tickets')->name('support.tickets.')->group(function () {
    Route::get('/', [SupportTicketController::class, 'index'])->name('index');
    Route::get('create', [SupportTicketController::class, 'create'])->name('create');
    Route::post('/', [SupportTicketController::class, 'store'])->middleware('throttle:10,1')->name('store');
    Route::get('{ticket}', [SupportTicketController::class, 'show'])->name('show');
    Route::post('{ticket}/replies', [SupportTicketController::class, 'reply'])->middleware('throttle:20,1')->name('replies.store');
    Route::post('{ticket}/close', [SupportTicketController::class, 'close'])->name('close');
    Route::post('{ticket}/reopen', [SupportTicketController::class, 'reopen'])->name('reopen');
    Route::post('{ticket}/rating', [SupportTicketController::class, 'rate'])->name('rating.store');
    Route::get('{ticket}/attachments/{attachment}', [SupportTicketController::class, 'attachment'])->name('attachments.show');
});
