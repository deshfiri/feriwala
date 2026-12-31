<?php

use App\Http\Controllers\Admin\SupportSavedReplyController;
use App\Http\Controllers\Admin\SupportSettingsController;
use App\Http\Controllers\Admin\SupportSignatureController;
use App\Http\Controllers\Admin\SupportTicketController as AdminSupportTicketController;
use Illuminate\Support\Facades\Route;

/*
 * Partner support tickets.
 * Loaded by routes/web.php, inside the admin group.
 */

// Partner support tickets: the queue, one conversation, and its settings.
Route::get('support', [AdminSupportTicketController::class, 'index'])->name('support.index');
Route::get('support/settings', [SupportSettingsController::class, 'index'])->name('support.settings.index');
Route::post('support/settings/departments', [SupportSettingsController::class, 'storeDepartment'])->name('support.settings.departments.store');
Route::put('support/settings/departments/{department}', [SupportSettingsController::class, 'updateDepartment'])->name('support.settings.departments.update');
Route::put('support/settings/categories/{category}', [SupportSettingsController::class, 'updateCategory'])->name('support.settings.categories.update');
Route::put('support/settings/notifications', [SupportSettingsController::class, 'updateNotifications'])->name('support.settings.notifications.update');
Route::put('support/settings/assignment', [SupportSettingsController::class, 'updateAssignment'])->name('support.settings.assignment.update');
Route::put('support/settings/signature', [SupportSettingsController::class, 'updateCompanySignature'])->name('support.settings.signature.update');
Route::put('support/settings/agents/{agent}/signature', [SupportSettingsController::class, 'updateAgentSignature'])->name('support.settings.agents.signature.update');
// Saved replies: sent again from the reply box with "/".
Route::get('support/saved-replies', [SupportSavedReplyController::class, 'index'])->name('support.saved-replies.index');
Route::post('support/saved-replies', [SupportSavedReplyController::class, 'store'])->name('support.saved-replies.store');
Route::put('support/saved-replies/{reply}', [SupportSavedReplyController::class, 'update'])->name('support.saved-replies.update');
Route::delete('support/saved-replies/{reply}', [SupportSavedReplyController::class, 'destroy'])->name('support.saved-replies.destroy');
// An agent's own signature on the emails their replies send.
Route::get('support/signature', [SupportSignatureController::class, 'edit'])->name('support.signature.edit');
Route::put('support/signature', [SupportSignatureController::class, 'update'])->name('support.signature.update');
// One change to many tickets from the queue: status, agent or priority.
Route::post('support/bulk', [AdminSupportTicketController::class, 'bulk'])->name('support.bulk');
Route::get('support/{ticket}', [AdminSupportTicketController::class, 'show'])->name('support.show');
Route::post('support/{ticket}/replies', [AdminSupportTicketController::class, 'reply'])->middleware('direct-uploads:25,5,attachments')->name('support.replies.store');
Route::put('support/{ticket}/messages/{message}', [AdminSupportTicketController::class, 'editMessage'])->name('support.messages.update');
Route::put('support/{ticket}/status', [AdminSupportTicketController::class, 'status'])->name('support.status.update');
Route::put('support/{ticket}/assignment', [AdminSupportTicketController::class, 'assign'])->name('support.assignment.update');
Route::put('support/{ticket}/priority', [AdminSupportTicketController::class, 'priority'])->name('support.priority.update');
Route::get('support/{ticket}/attachments/{attachment}', [AdminSupportTicketController::class, 'attachment'])->name('support.attachments.show');
