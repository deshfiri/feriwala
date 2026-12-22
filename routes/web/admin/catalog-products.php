<?php

use App\Http\Controllers\Admin\ProductAttributeController;
use App\Http\Controllers\Admin\ProductBrowseController;
use App\Http\Controllers\Admin\ProductChannelController;
use App\Http\Controllers\Admin\ProductContentController;
use App\Http\Controllers\Admin\ProductEligibilityController;
use App\Http\Controllers\Admin\ProductMediaController;
use App\Http\Controllers\Admin\ProductMerchandisingController;
use App\Http\Controllers\Admin\ProductPriceTierController;
use App\Http\Controllers\Admin\ProductStatusController;
use App\Http\Controllers\Admin\ProductSupplierController;
use App\Http\Controllers\Admin\ProductVariantController;
use Illuminate\Support\Facades\Route;

/*
 * What belongs to one product: vendors, variations, status, prices, media and updates.
 * Loaded by routes/web.php, inside the admin group.
 */

// Every Product, page by page, for the right-hand Product pickers.
Route::get('catalog/product-browse', [ProductBrowseController::class, 'index'])
    ->name('catalog.product-browse');

/*
 * Product suppliers: which Suppliers actually have which Product. Seen
 * with `product_supplier.view`, assigned with `.create`, removed with
 * `.edit`. Carries no price.
 */
Route::get('product-vendors/vendors', [ProductSupplierController::class, 'browse'])
    ->name('product-suppliers.suppliers');
Route::post('product-vendors', [ProductSupplierController::class, 'store'])
    ->name('product-suppliers.store');
Route::patch('product-vendors/{offer}/price', [ProductSupplierController::class, 'updatePrice'])
    ->name('product-suppliers.price.update');

/*
 * Variations, always addressed through their product (§11.1, §12), and
 * the shared attributes they are built from.
 */
Route::post('catalog/products/{product}/variants', [ProductVariantController::class, 'store'])
    ->name('catalog.products.variants.store');
Route::post('catalog/products/{product}/variants/generate', [ProductVariantController::class, 'generate'])
    ->name('catalog.products.variants.generate');
Route::patch('catalog/products/{product}/variants/{variant}', [ProductVariantController::class, 'update'])
    ->name('catalog.products.variants.update');
Route::delete('catalog/products/{product}/variants/{variant}', [ProductVariantController::class, 'destroy'])
    ->name('catalog.products.variants.destroy');

/*
 * The lifecycle (§11.2). One endpoint whose permission depends on the
 * move: publishing, archiving and taking off sale are separate
 * privileges, checked by the controller and again by the action.
 */
Route::patch('catalog/products/{product}/status', [ProductStatusController::class, 'update'])
    ->name('catalog.products.status.update');

// What a product recommends, and whether it is featured (§11.1).
Route::put('catalog/products/{product}/related', [ProductMerchandisingController::class, 'related'])
    ->name('catalog.products.related.update');
Route::patch('catalog/products/{product}/featured', [ProductMerchandisingController::class, 'featured'])
    ->name('catalog.products.featured.update');

// Partner Selling and wholesale, one channel per request (§11.1).
Route::patch('catalog/products/{product}/channels/{channel}', [ProductChannelController::class, 'update'])
    ->whereIn('channel', ['partner_selling', 'wholesale'])
    ->name('catalog.products.channels.update');

// Which packages and accounts may see a product, as one decision (§11.1, §12).
Route::put('catalog/products/{product}/eligibility', [ProductEligibilityController::class, 'update'])
    ->name('catalog.products.eligibility.update');

// Quantity pricing, replaced as a whole table per scope (§11.1).
Route::put('catalog/products/{product}/price-tiers', [ProductPriceTierController::class, 'update'])
    ->name('catalog.products.price-tiers.update');

// Images and videos, addressed through their product (§11.1).
Route::post('catalog/products/{product}/media', [ProductMediaController::class, 'store'])
    ->middleware('direct-uploads:50,30,files,file')
    ->name('catalog.products.media.store');
Route::post('catalog/products/{product}/media/reorder', [ProductMediaController::class, 'reorder'])
    ->name('catalog.products.media.reorder');
Route::patch('catalog/products/{product}/media/{media}', [ProductMediaController::class, 'update'])
    ->name('catalog.products.media.update');
Route::delete('catalog/products/{product}/media/{media}', [ProductMediaController::class, 'destroy'])
    ->name('catalog.products.media.destroy');

// Updates an administrator publishes against a product, for every partner to read.
Route::post('catalog/products/{product}/content', [ProductContentController::class, 'store'])
    ->middleware('direct-uploads:10,1,image,file')
    ->name('catalog.products.content.store');
Route::delete('catalog/products/{product}/content/{content}', [ProductContentController::class, 'destroy'])
    ->name('catalog.products.content.destroy');

Route::get('catalog/attributes', [ProductAttributeController::class, 'index'])
    ->name('catalog.attributes.index');
Route::post('catalog/attributes', [ProductAttributeController::class, 'store'])
    ->name('catalog.attributes.store');
Route::patch('catalog/attributes/{attribute}', [ProductAttributeController::class, 'update'])
    ->name('catalog.attributes.update');
Route::delete('catalog/attributes/{attribute}', [ProductAttributeController::class, 'destroy'])
    ->name('catalog.attributes.destroy');
Route::post('catalog/attributes/{attribute}/values', [ProductAttributeController::class, 'storeValue'])
    ->name('catalog.attributes.values.store');
Route::patch('catalog/attribute-values/{value}', [ProductAttributeController::class, 'updateValue'])
    ->name('catalog.attribute-values.update');
Route::delete('catalog/attribute-values/{value}', [ProductAttributeController::class, 'destroyValue'])
    ->name('catalog.attribute-values.destroy');
