<?php

use App\Http\Controllers\Erp\ReferralController;
use Illuminate\Support\Facades\Route;

/*
 * The business's own referrals.
 * Loaded by routes/web.php, inside the partner group.
 */

/*
 * The business's own referrals (D24, P7-10, P7-18). Self-scoped
 * through the membership; no identifier in the URL.
 */
Route::get('referrals', [ReferralController::class, 'index'])->name('referrals.index');
