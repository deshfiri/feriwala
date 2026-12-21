<?php

use App\Domain\ContentLibrary\ContentFiles;
use App\Http\Controllers\Admin\ContentItemController;
use App\Http\Controllers\Admin\ContentLibraryController;
use App\Http\Controllers\Admin\ContentReleaseController;
use App\Http\Controllers\Admin\ContentUploadController;
use App\Http\Controllers\Admin\LearningAnalyticsController;
use App\Http\Controllers\Admin\LearningCategoryController;
use App\Http\Controllers\Admin\LearningVideoController;
use Illuminate\Support\Facades\Route;

/*
 * The Content Library and the Learning Center.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * The Content Library (D92): each Product's videos, posters, pictures and words,
 * released together. `content_library.view` to read, `.create` to release, `.edit`
 * to change, `.delete` to delete. Uploads and downloads have limits of their own,
 * so a large batch never uses up the ones other screens share.
 */
Route::prefix('content-library')->name('content-library.')->group(function () {
    Route::get('/', [ContentLibraryController::class, 'index'])->name('index');
    Route::get('create', [ContentLibraryController::class, 'create'])->name('create');
    Route::post('/', [ContentLibraryController::class, 'store'])->name('store');
    Route::get('products', [ContentLibraryController::class, 'products'])->name('products');
    Route::get('products/{product}/items', [ContentLibraryController::class, 'items'])->name('products.items');
    Route::get('products/{product}/releases', [ContentLibraryController::class, 'releases'])->name('products.releases');
    Route::get('products/{product}/statistics', [ContentLibraryController::class, 'statistics'])->name('products.statistics');

    Route::middleware('throttle:600,1,content-uploads')->prefix('uploads')->name('uploads.')->group(function () {
        Route::post('/', [ContentUploadController::class, 'store'])
            ->middleware('direct-uploads:'.ContentFiles::onePieceMegabytes().',2,file,thumbnail')
            ->name('store');
        // A large file, in parts.
        Route::post('large', [ContentUploadController::class, 'begin'])->name('large.begin');
        Route::post('large/parts', [ContentUploadController::class, 'parts'])->name('large.parts');
        Route::post('large/finish', [ContentUploadController::class, 'finish'])
            ->middleware('direct-uploads:2,1,thumbnail')
            ->name('large.finish');
        Route::post('large/abandon', [ContentUploadController::class, 'abandon'])->name('large.abandon');
    });

    Route::post('releases', [ContentReleaseController::class, 'store'])->name('releases.store');
    Route::patch('releases/{release}', [ContentReleaseController::class, 'update'])->name('releases.update');
    Route::post('releases/{release}/publish', [ContentReleaseController::class, 'publish'])->name('releases.publish');
    Route::post('releases/{release}/unpublish', [ContentReleaseController::class, 'unpublish'])->name('releases.unpublish');
    Route::delete('releases/{release}', [ContentReleaseController::class, 'destroy'])->name('releases.destroy');

    Route::patch('items', [ContentItemController::class, 'many'])->name('items.many');
    Route::get('items/{item}', [ContentItemController::class, 'show'])->name('items.show');
    Route::patch('items/{item}', [ContentItemController::class, 'update'])->name('items.update');
    Route::get('items/{item}/download', [ContentItemController::class, 'download'])
        ->middleware('throttle:240,1,content-downloads')
        ->name('items.download');

    // What was written in the form; last, because any word fits here.
    Route::get('{item}/edit', [ContentLibraryController::class, 'edit'])->name('edit');
    Route::patch('{item}', [ContentLibraryController::class, 'update'])->name('update');
});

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
