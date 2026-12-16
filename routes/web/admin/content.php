<?php

use App\Http\Controllers\Admin\ContentLibraryController;
use App\Http\Controllers\Admin\LearningAnalyticsController;
use App\Http\Controllers\Admin\LearningCategoryController;
use App\Http\Controllers\Admin\LearningVideoController;
use Illuminate\Support\Facades\Route;

/*
 * The Content Library and the Learning Center.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * The Content Library: content written once and released to chosen
 * Products. `content_library.view` to read, `.create` to release,
 * `.edit` to change, `.delete` to take down.
 */
Route::get('content-library', [ContentLibraryController::class, 'index'])
    ->name('content-library.index');
Route::get('content-library/create', [ContentLibraryController::class, 'create'])
    ->name('content-library.create');
Route::post('content-library', [ContentLibraryController::class, 'store'])
    ->name('content-library.store');
Route::post('content-library/uploads', [ContentLibraryController::class, 'upload'])
    ->middleware('direct-uploads:1024,1,file')
    ->name('content-library.uploads.store');
Route::get('content-library/products', [ContentLibraryController::class, 'products'])
    ->name('content-library.products');
Route::get('content-library/{item}/edit', [ContentLibraryController::class, 'edit'])
    ->name('content-library.edit');
Route::patch('content-library/{item}', [ContentLibraryController::class, 'update'])
    ->name('content-library.update');
Route::delete('content-library/{item}', [ContentLibraryController::class, 'destroy'])
    ->name('content-library.destroy');

/*
 * The Learning Center (decided 2026-12-14): learning videos for every
 * Partner. `learning_center.view` to read, `.create` and `.edit` for
 * videos and categories, `.publish` to publish, schedule, unpublish or
 * archive, `.delete` to delete.
 */
Route::get('learning-center/videos', [LearningVideoController::class, 'index'])->name('learning-center.videos.index');
Route::get('learning-center/videos/create', [LearningVideoController::class, 'create'])->name('learning-center.videos.create');
Route::get('learning-center/videos/metadata', [LearningVideoController::class, 'metadata'])->name('learning-center.videos.metadata');
Route::post('learning-center/videos', [LearningVideoController::class, 'store'])->middleware('direct-uploads:5,1,thumbnail')->name('learning-center.videos.store');
Route::get('learning-center/videos/{video}/file', [LearningVideoController::class, 'file'])->name('learning-center.videos.file');
Route::get('learning-center/videos/{video}/edit', [LearningVideoController::class, 'edit'])->name('learning-center.videos.edit');
Route::patch('learning-center/videos/{video}', [LearningVideoController::class, 'update'])->middleware('direct-uploads:5,1,thumbnail')->name('learning-center.videos.update');
Route::post('learning-center/videos/{video}/status', [LearningVideoController::class, 'status'])->name('learning-center.videos.status');
Route::delete('learning-center/videos/{video}', [LearningVideoController::class, 'destroy'])->name('learning-center.videos.destroy');
Route::get('learning-center/categories', [LearningCategoryController::class, 'index'])->name('learning-center.categories.index');
Route::post('learning-center/categories', [LearningCategoryController::class, 'store'])->name('learning-center.categories.store');
Route::patch('learning-center/categories/{category}', [LearningCategoryController::class, 'update'])->name('learning-center.categories.update');
Route::post('learning-center/categories/{category}/move', [LearningCategoryController::class, 'move'])->name('learning-center.categories.move');
Route::post('learning-center/categories/{category}/toggle', [LearningCategoryController::class, 'toggle'])->name('learning-center.categories.toggle');
Route::delete('learning-center/categories/{category}', [LearningCategoryController::class, 'destroy'])->name('learning-center.categories.destroy');
Route::get('learning-center/analytics', [LearningAnalyticsController::class, 'index'])->name('learning-center.analytics');
