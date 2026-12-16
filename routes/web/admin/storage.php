<?php

use App\Http\Controllers\Admin\StorageSettingsController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
 * File storage.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * Settings -> Storage: Cloudflare R2 (beta-critical batch, Commit 3).
 * Saving credentials and switching R2 on both sit behind a freshly
 * confirmed password, same as sending a refund -- holding an R2
 * secret is standing access, not a one-time transaction.
 */
Route::get('storage-settings', [StorageSettingsController::class, 'index'])
    ->name('storage-settings.index');
Route::patch('storage-settings', [StorageSettingsController::class, 'update'])
    ->middleware(RequirePassword::class)
    ->name('storage-settings.update');
Route::put('storage-settings/enabled', [StorageSettingsController::class, 'enable'])
    ->middleware(RequirePassword::class)
    ->name('storage-settings.enable');
Route::post('storage-settings/test-connection', [StorageSettingsController::class, 'testConnection'])
    ->name('storage-settings.test-connection');
// Whether browsers can send files straight to the bucket (D73), asked again
// after its rule was added in Cloudflare.
Route::post('storage-settings/direct-uploads', [StorageSettingsController::class, 'checkDirectUploads'])
    ->middleware('throttle:10,1')
    ->name('storage-settings.direct-uploads');
