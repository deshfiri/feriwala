<?php

use App\Http\Controllers\Erp\LearningCenterController;
use Illuminate\Support\Facades\Route;

/*
 * The Learning Center.
 * Loaded by routes/web.php, inside the partner group.
 */

/*
 * The Learning Center (decided 2026-12-14): every published learning
 * video, to every member of every business account alike. The player
 * reports playback and progress to `learning.progress`.
 */
Route::get('learning', [LearningCenterController::class, 'index'])->name('learning.index');
Route::get('learning/more', [LearningCenterController::class, 'more'])->name('learning.more');
Route::get('learning/{video}', [LearningCenterController::class, 'show'])->name('learning.show');
// A private R2 video: a freshly signed link, for the signed-in Partner's player.
Route::get('learning/{video}/stream', [LearningCenterController::class, 'stream'])
    ->middleware('throttle:60,1')
    ->name('learning.stream');
Route::post('learning/{video}/progress', [LearningCenterController::class, 'progress'])
    ->middleware('throttle:120,1')
    ->name('learning.progress');
