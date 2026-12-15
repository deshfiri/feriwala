<?php

use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\AuditRetentionSettingsController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\ErrorReportController;
use App\Http\Controllers\Admin\SettingsController;
use App\Support\Security\SignInPortal;
use Illuminate\Support\Facades\Route;

/*
 * The staff overview, the settings hub, the activity log and error reports.
 * Loaded by routes/web.php, inside the admin group.
 */

// The address people type; a guest signs in first.
Route::get('/', fn () => redirect()->route('admin.dashboard'))->name('home');

// For messages to staff about their sign-in ({@see SignInPortal::securityRoute()}).
Route::get('security', fn () => redirect()->route('security.edit'))->name('security');

// The platform staff overview (§33.3-equivalent for the Admin portal).
// Every card is gated on the same permission the screen it links to
// already requires, so it never shows a figure its viewer could not
// otherwise reach.
Route::get('dashboard', AdminDashboardController::class)->middleware('platform-staff')->name('dashboard');

/*
 * A single, permission-filtered index of every real settings screen
 * (commit-order item 4) -- a navigational wrapper, not a new settings
 * surface of its own: every link already has its own route and
 * permission gate, exactly as the dashboard's cards do above.
 */
Route::get('settings', SettingsController::class)->middleware('platform-staff')->name('settings');

// Who did what (§36.2). Read-only; `audit.view_audit_logs`.
Route::get('activity-log', [ActivityLogController::class, 'index'])->name('activity-log.index');

// Technical errors by the reference their pop-up showed. Read-only; `audit.view_audit_logs`.
Route::get('error-reports', [ErrorReportController::class, 'index'])->name('error-reports.index');

// Clearing it (D29): `audit.delete`, a password and a reason, and the
// purge is recorded permanently.
Route::post('activity-log/purge', [ActivityLogController::class, 'purge'])->name('activity-log.purge');

// How long it is kept — `audit.view_audit_logs` to see,
// `audit.manage_settings` to change.
Route::get('activity-log-retention', [AuditRetentionSettingsController::class, 'index'])
    ->name('activity-log-retention.index');
Route::put('activity-log-retention', [AuditRetentionSettingsController::class, 'update'])
    ->name('activity-log-retention.update');
