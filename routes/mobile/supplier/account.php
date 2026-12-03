<?php

use App\Http\Controllers\Api\Mobile\V1\Supplier\Account\DashboardController;
use Illuminate\Support\Facades\Route;

// The Supplier landing screen (D25, P13-1). Open in every status, like the web
// dashboard: a supplier still in review needs to see where it stands, and gets
// `snapshot: null` until operational. No `mobile.operational` gate here.
Route::get('dashboard', DashboardController::class)->name('dashboard');
