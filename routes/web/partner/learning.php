<?php

use App\Http\Controllers\Erp\LearningCenterController;
use Illuminate\Support\Facades\Route;

/*
 * The Learning Center.
 * Loaded by routes/web.php, inside the partner group.
 */

/*
 * The Learning Center (decided 2026-12-14): every published learning
 * video meant for partners or for everyone (D112), to every member of every
 * business account alike. The player reports playback and progress to
 * `learning.progress`.
 */
Route::get('learning', [LearningCenterController::class, 'index'])->name('learning.index');
Route::get('learning/more', [LearningCenterController::class, 'more'])->name('learning.more');
Route::get('learning/{video}', [LearningCenterController::class, 'show'])->name('learning.show');
// A private R2 video, a few megabytes at a time: the player asks for the next part by itself.
Route::get('learning/{video}/stream', [LearningCenterController::class, 'stream'])
    ->middleware('throttle:300,1,learning-stream')
    ->name('learning.stream');
Route::post('learning/{video}/progress', [LearningCenterController::class, 'progress'])
    ->middleware('throttle:120,1')
    ->name('learning.progress');
