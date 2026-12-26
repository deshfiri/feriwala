<?php

use App\Http\Controllers\Api\Mobile\V1\Supplier\Support\SupportTicketController;
use Illuminate\Support\Facades\Route;

/*
 * A vendor's support tickets with Banij (D137), the same shapes as the partner
 * app's `support/tickets`. Open to any vendor that can sign in, approved or
 * not, so not inside `mobile.operational`. Each limit names itself, so vendor 7
 * never shares one with user 7.
 */
Route::prefix('support/tickets')->name('support.tickets.')->group(function () {
    Route::get('/', [SupportTicketController::class, 'index'])->name('index');
    Route::get('create', [SupportTicketController::class, 'create'])->name('create');
    Route::post('/', [SupportTicketController::class, 'store'])->middleware('throttle:10,1,mobile-supplier-support-open')->name('store');
    Route::get('{ticket}', [SupportTicketController::class, 'show'])->name('show');
    Route::post('{ticket}/replies', [SupportTicketController::class, 'reply'])->middleware('throttle:20,1,mobile-supplier-support-reply')->name('replies.store');
    Route::post('{ticket}/close', [SupportTicketController::class, 'close'])->name('close');
    Route::post('{ticket}/reopen', [SupportTicketController::class, 'reopen'])->name('reopen');
    Route::post('{ticket}/rating', [SupportTicketController::class, 'rate'])->name('rating.store');
    Route::get('{ticket}/attachments/{attachment}', [SupportTicketController::class, 'attachment'])->name('attachments.show');
});
