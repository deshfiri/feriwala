<?php

use App\Http\Controllers\Admin\BackupController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
 * Backups (D97): the nightly copy of the database in a bucket of its own.
 * Loaded by routes/web.php, inside the admin group.
 *
 * Where copies go, and whether they are made, sit behind a confirmed password:
 * whoever can point them at another bucket can walk away with the database.
 */
Route::get('backups', [BackupController::class, 'index'])->name('backups.index');
Route::patch('backups', [BackupController::class, 'update'])
    ->middleware([RequirePassword::class, 'throttle:10,1'])
    ->name('backups.update');
Route::put('backups/enabled', [BackupController::class, 'toggle'])
    ->middleware(RequirePassword::class)
    ->name('backups.toggle');
Route::post('backups', [BackupController::class, 'store'])
    ->middleware('throttle:6,1')
    ->name('backups.store');
