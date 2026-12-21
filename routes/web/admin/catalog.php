<?php

use App\Http\Controllers\Admin\BrandController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\ProductBulkController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\ProductTrashController;
use App\Http\Controllers\Admin\SearchWordController;
use Illuminate\Support\Facades\Route;

/*
 * Categories, brands and products.
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * The central product catalogue (§11, §12).
 *
 * Every one of these is a platform privilege. §12 is explicit that a
 * regular user cannot create a product, a category, a brand or a
 * variation, and a business account holds no platform permission at
 * all — so a partner reaching any of these meets a 403, not a screen
 * with its buttons hidden.
 */
Route::get('catalog/categories', [CategoryController::class, 'index'])
    ->name('catalog.categories.index');
Route::post('catalog/categories', [CategoryController::class, 'store'])
    ->middleware('direct-uploads:5,1,image')
    ->name('catalog.categories.store');
// A branch's whole order in one request (§11.3).
Route::post('catalog/categories/reorder', [CategoryController::class, 'reorder'])
    ->name('catalog.categories.reorder');
Route::patch('catalog/categories/{category}', [CategoryController::class, 'update'])
    ->middleware('direct-uploads:5,1,image')
    ->name('catalog.categories.update');
/*
 * Switching a range off takes it and its subcategories off every
 * partner storefront, so it is its own endpoint rather than a field
 * somebody flips while correcting a typo (§11.3).
 */
Route::patch('catalog/categories/{category}/active', [CategoryController::class, 'toggle'])
    ->name('catalog.categories.active');
Route::delete('catalog/categories/{category}', [CategoryController::class, 'destroy'])
    ->name('catalog.categories.destroy');
Route::delete('catalog/categories/{category}/purge', [CategoryController::class, 'purge'])
    ->name('catalog.categories.purge');

/*
 * Brands (§11.3). The same shape as categories without the tree. The
 * update route is PATCH, and the form reaches it as a POST carrying
 * `_method`, because a browser cannot send a file with PATCH.
 */
Route::get('catalog/brands', [BrandController::class, 'index'])
    ->name('catalog.brands.index');
Route::post('catalog/brands', [BrandController::class, 'store'])
    ->middleware('direct-uploads:5,1,logo')
    ->name('catalog.brands.store');
Route::patch('catalog/brands/{brand}', [BrandController::class, 'update'])
    ->middleware('direct-uploads:5,1,logo')
    ->name('catalog.brands.update');
Route::patch('catalog/brands/{brand}/active', [BrandController::class, 'toggle'])
    ->name('catalog.brands.active');
Route::patch('catalog/brands/{brand}/position', [BrandController::class, 'move'])
    ->name('catalog.brands.position');
Route::delete('catalog/brands/{brand}', [BrandController::class, 'destroy'])
    ->name('catalog.brands.destroy');

/*
 * Central products (§11.1, §12). The editor is a page of its own, and
 * every write behind it is a platform privilege a partner never holds.
 */
Route::get('catalog/products', [ProductController::class, 'index'])
    ->name('catalog.products.index');
Route::get('catalog/products/create', [ProductController::class, 'create'])
    ->name('catalog.products.create');
Route::post('catalog/products', [ProductController::class, 'store'])
    ->middleware('direct-uploads:50,30,media')
    ->name('catalog.products.store');

// One change to many products, each checked and reported on its own (§11.2).
Route::post('catalog/products/bulk', ProductBulkController::class)
    ->name('catalog.products.bulk');

// Server-side answer for the pricing form's live preview; writes nothing.
Route::post('catalog/products/price-preview', [ProductController::class, 'pricePreview'])
    ->name('catalog.products.price-preview');
Route::get('catalog/products/{product}/edit', [ProductController::class, 'edit'])
    ->name('catalog.products.edit');
Route::patch('catalog/products/{product}', [ProductController::class, 'update'])
    ->name('catalog.products.update');
Route::delete('catalog/products/{product}', [ProductController::class, 'destroy'])
    ->name('catalog.products.destroy');
Route::get('catalog/products/{product}/barcode', [ProductController::class, 'barcode'])
    ->name('catalog.products.barcode');
// A new draft copied from this one (D66).
Route::post('catalog/products/{product}/duplicate', [ProductController::class, 'duplicate'])
    ->name('catalog.products.duplicate');

/*
 * Trash (urgent product-management fix). Reversible until Permanent
 * Delete confirms nothing real ever used the product — see
 * ProductTrashController and ManageProducts::assertPermanentlyDeletable().
 */
Route::get('catalog/products/trash', [ProductTrashController::class, 'index'])
    ->name('catalog.products.trash.index');
Route::post('catalog/products/trash/{product}/restore', [ProductTrashController::class, 'restore'])
    ->name('catalog.products.trash.restore');
Route::delete('catalog/products/trash/{product}', [ProductTrashController::class, 'destroy'])
    ->name('catalog.products.trash.destroy');

// Super Admin only: erase a trashed Product that history refers to.
Route::get('catalog/products/trash/{product}/force-delete', [ProductTrashController::class, 'forceDeleteImpact'])
    ->name('catalog.products.trash.force-delete.impact');
Route::delete('catalog/products/trash/{product}/force-delete', [ProductTrashController::class, 'forceDestroy'])
    ->name('catalog.products.trash.force-delete');

/*
 * Words that mean the same to the product search (D97).
 */
Route::get('catalog/search-words', [SearchWordController::class, 'index'])->name('catalog.search-words.index');
Route::post('catalog/search-words', [SearchWordController::class, 'store'])->name('catalog.search-words.store');
Route::patch('catalog/search-words/{group}', [SearchWordController::class, 'update'])->name('catalog.search-words.update');
Route::delete('catalog/search-words/{group}', [SearchWordController::class, 'destroy'])->name('catalog.search-words.destroy');
