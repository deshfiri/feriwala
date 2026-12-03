<?php

use App\Http\Controllers\SystemController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

/*
| Routes that must work whatever the shop's status and without a session: they
| belong to the ERP, the monitor and the person installing the store. They are
| loaded without the "web" middleware group.
*/

Route::get('/health', [SystemController::class, 'health'])->name('health');
Route::get('/migrate', [SystemController::class, 'migrate'])->name('migrate');
// Where the ERP sends webhooks: /webhooks/banij-api. The two earlier addresses
// keep working for stores connected before.
Route::post('/webhooks/banij-api', WebhookController::class)->name('webhooks.banij');
Route::post('/webhook/banij-api', WebhookController::class)->name('webhooks.banij-previous');
Route::post('/webhooks/feriwala', WebhookController::class)->name('webhooks.feriwala');
