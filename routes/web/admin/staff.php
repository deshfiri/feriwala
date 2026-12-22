<?php

use App\Http\Controllers\Admin\PermissionsController;
use App\Http\Controllers\Admin\PlatformStaffController;
use App\Http\Controllers\Admin\RolesController;
use App\Http\Controllers\Admin\StaffChangeRequestController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

/*
 * Roles, permissions and platform staff.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * The twenty-one fixed PlatformRole cases, read-only as before, plus
 * a custom, database-backed role's full lifecycle (Role and
 * Permission management). `roles/create` is registered ahead of
 * `roles/{role}` so the literal segment wins the match.
 */
Route::get('roles', [RolesController::class, 'index'])->name('roles.index');
Route::get('roles/create', [RolesController::class, 'create'])->name('roles.create');
Route::post('roles', [RolesController::class, 'store'])
    ->middleware(RequirePassword::class)
    ->name('roles.store');
Route::get('roles/{role}', [RolesController::class, 'show'])->name('roles.show');
Route::put('roles/{role}', [RolesController::class, 'update'])
    ->middleware(RequirePassword::class)
    ->name('roles.update');
// A Super Admin choosing a fixed role's permissions, or resetting them.
Route::put('roles/{role}/permissions', [RolesController::class, 'updatePermissions'])
    ->middleware(RequirePassword::class)
    ->name('roles.permissions.update');
Route::post('roles/{role}/permissions/reset', [RolesController::class, 'resetPermissions'])
    ->middleware(RequirePassword::class)
    ->name('roles.permissions.reset');
Route::post('roles/{role}/clone', [RolesController::class, 'clone'])
    ->middleware(RequirePassword::class)
    ->name('roles.clone');
Route::delete('roles/{role}', [RolesController::class, 'archive'])
    ->middleware(RequirePassword::class)
    ->name('roles.archive');

/*
 * The permission catalogue (Role and Permission management):
 * browsing every permission, System-bound and Custom/unbound alike,
 * and managing the custom ones. `{permission}` is a name, never a
 * database id (no IDs in public URLs).
 */
Route::get('permissions', [PermissionsController::class, 'index'])->name('permissions.index');
Route::post('permissions', [PermissionsController::class, 'store'])
    ->middleware(RequirePassword::class)
    ->name('permissions.store');
Route::put('permissions/{permission}', [PermissionsController::class, 'update'])
    ->middleware(RequirePassword::class)
    ->name('permissions.update');
Route::delete('permissions/{permission}', [PermissionsController::class, 'archive'])
    ->middleware(RequirePassword::class)
    ->name('permissions.archive');

/*
 * Platform staff: viewing, inviting, role assignment, and sign-in
 * status changes (Platform Staff management). Every write that
 * changes what a login may do or whether it may sign in at all sits
 * behind RequirePassword on top of its own action's guards --
 * privilege escalation and lockout are exactly the risks a
 * confirmed password exists for.
 */
Route::get('staff', [PlatformStaffController::class, 'index'])->name('staff.index');
Route::get('staff/create', [PlatformStaffController::class, 'create'])->name('staff.create');
Route::post('staff', [PlatformStaffController::class, 'store'])
    ->middleware(RequirePassword::class)
    ->name('staff.store');
Route::get('staff/{user}', [PlatformStaffController::class, 'show'])->name('staff.show');
Route::put('staff/{user}/roles', [PlatformStaffController::class, 'updateRoles'])
    ->middleware(RequirePassword::class)
    ->name('staff.roles.update');
Route::post('staff/{user}/resend-invite', [PlatformStaffController::class, 'resendInvite'])
    ->name('staff.resend-invite');
Route::post('staff/{user}/activate', [PlatformStaffController::class, 'activate'])
    ->middleware(RequirePassword::class)
    ->name('staff.activate');
Route::post('staff/{user}/suspend', [PlatformStaffController::class, 'suspend'])
    ->middleware(RequirePassword::class)
    ->name('staff.suspend');
Route::post('staff/{user}/deactivate', [PlatformStaffController::class, 'deactivate'])
    ->middleware(RequirePassword::class)
    ->name('staff.deactivate');

/*
 * A Super Admin managing the staff below them (D107): name, email and mobile,
 * a new password, and deleting them. Each behind a confirmed password.
 */
Route::put('staff/{user}/details', [PlatformStaffController::class, 'updateDetails'])
    ->middleware(RequirePassword::class)
    ->name('staff.details.update');
Route::put('staff/{user}/password', [PlatformStaffController::class, 'updatePassword'])
    ->middleware(RequirePassword::class)
    ->name('staff.password.update');
Route::delete('staff/{user}', [PlatformStaffController::class, 'destroy'])
    ->middleware(RequirePassword::class)
    ->name('staff.destroy');

/*
 * A change one Super Admin asked to make to another's login. Approving
 * makes it, so it needs a password confirmed in the last five minutes,
 * not merely this session.
 */
Route::post('staff-requests/{staffChangeRequest}/approve', [StaffChangeRequestController::class, 'approve'])
    ->middleware(RequirePassword::using(null, PlatformStaffController::APPROVAL_PASSWORD_SECONDS))
    ->name('staff.requests.approve');
Route::post('staff-requests/{staffChangeRequest}/reject', [StaffChangeRequestController::class, 'reject'])
    ->name('staff.requests.reject');
Route::post('staff-requests/{staffChangeRequest}/withdraw', [StaffChangeRequestController::class, 'withdraw'])
    ->name('staff.requests.withdraw');
