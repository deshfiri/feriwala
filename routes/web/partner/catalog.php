<?php

use App\Http\Controllers\Erp\AllocatedStockController;
use App\Http\Controllers\Erp\CatalogController as BusinessCatalogController;
use App\Http\Controllers\Erp\ContentLibraryController as PartnerContentLibraryController;
use App\Http\Controllers\Erp\MyProductsController;
use App\Http\Controllers\Erp\MyProductWebsiteController;
use App\Http\Controllers\Erp\WholesaleOrderController;
use Illuminate\Support\Facades\Route;

/*
 * The product catalogue, My Products and allocated stock.
 * Loaded by routes/web.php, inside the partner group.
 */

/*
 * The central catalogue for a business account (§10, §12, §13).
 *
 * Read-only, and one route set per channel. Partner Selling and wholesale
 * are separate acts on the same products, each with its own eligibility
 * query — a product switched on only for wholesale cannot be opened on
 * the Partner Selling route by typing its address. Nothing here writes.
 */
// The one Products workspace: every product the account may use, once,
// with its wholesale and Partner Selling terms. The two channel screens
// below stay as the product detail routes and for direct links.
Route::get('catalog', [BusinessCatalogController::class, 'products'])
    ->name('catalog.index');
// What the account has bought, with reordering. Products does not offer it again.
// My Products: the Partner's own stock at Banij Warehouse (2026-12-14), kept
// to sell from a website, so only with Partner Selling (D136).
Route::get('my-products', [MyProductsController::class, 'index'])
    ->middleware('entitled:partner_selling_enabled,my_products')
    ->name('catalog.mine');
Route::get('my-products/{product}/history', [MyProductsController::class, 'history'])
    ->middleware('entitled:partner_selling_enabled,my_products')
    ->name('catalog.mine.history');
// Send my stock to me (2026-12-15): the quote, then holding, placing and paying.
Route::post('my-products/send/quote', [WholesaleOrderController::class, 'sendQuote'])
    ->middleware('restricted:my_products')
    ->name('catalog.mine.send.quote');
Route::post('my-products/send', [WholesaleOrderController::class, 'send'])
    ->middleware('restricted:my_products')
    ->name('catalog.mine.send');
// Put a bought product on one of the Partner's storefronts, or take it off.
Route::put('my-products/{product}/websites/{website}', [MyProductWebsiteController::class, 'update'])
    ->middleware('restricted:my_products')
    ->name('catalog.mine.websites.update');
Route::get('catalog/{product}', [BusinessCatalogController::class, 'product'])
    ->name('catalog.show')
    ->where('product', '(?!wholesale$|partner-selling$)[^/]+');
Route::get('catalog/wholesale', [BusinessCatalogController::class, 'wholesale'])
    ->name('catalog.wholesale.index');
Route::get('catalog/wholesale/{product}', [BusinessCatalogController::class, 'showWholesale'])
    ->name('catalog.wholesale.show');
// Only with Partner Selling in the package (D136); otherwise the way to a bigger one.
Route::get('catalog/partner-selling', [BusinessCatalogController::class, 'partnerSelling'])
    ->middleware('entitled:partner_selling_enabled,partner_selling')
    ->name('catalog.partner-selling.index');
Route::get('catalog/partner-selling/{product}', [BusinessCatalogController::class, 'showPartnerSelling'])
    ->middleware('entitled:partner_selling_enabled,partner_selling')
    ->name('catalog.partner-selling.show');

/*
 * Central stock set aside for this account (§19, P3-30). Read-only and
 * self-scoped through the membership: no account identifier in the URL.
 */
Route::get('allocated-stock', [AllocatedStockController::class, 'index'])
    ->name('allocated-stock.index');

/*
 * The Partner's Content Library (D90, D92): the Products that have content, each
 * on a page of its own, and saving it, one item or a ZIP. Limits of its own, so many
 * downloads in a row never use up the ones other screens share.
 */
// Only with the Content Library in the package (D136).
Route::prefix('content-library')->name('content-library.')->middleware('entitled:content_library,content_library')->group(function () {
    Route::get('/', [PartnerContentLibraryController::class, 'index'])->middleware('restricted:content_library,content-library/index')->name('index');
    Route::post('read-all', [PartnerContentLibraryController::class, 'readAll'])->middleware('restricted:content_library')->name('read-all');

    Route::get('items/{item}', [PartnerContentLibraryController::class, 'item'])->middleware('restricted:content_library')->name('items.show');
    Route::post('items/{item}/seen', [PartnerContentLibraryController::class, 'seen'])->middleware('restricted:content_library')->name('items.seen');
    Route::get('items/{item}/download', [PartnerContentLibraryController::class, 'download'])
        ->middleware('throttle:120,1,content-downloads')
        ->middleware('restricted:content_library')
        ->name('items.download');

    Route::get('archives/{archive}', [PartnerContentLibraryController::class, 'archiveState'])->middleware('restricted:content_library')->name('archives.show');
    Route::get('archives/{archive}/download', [PartnerContentLibraryController::class, 'archiveDownload'])
        ->middleware('throttle:60,1,content-downloads')
        ->middleware('restricted:content_library')
        ->name('archives.download');

    Route::get('products/{product}/items', [PartnerContentLibraryController::class, 'items'])->middleware('restricted:content_library')->name('products.items');
    Route::post('products/{product}/archives', [PartnerContentLibraryController::class, 'archive'])
        ->middleware('throttle:20,1,content-archives')
        ->middleware('restricted:content_library')
        ->name('products.archives.store');

    // One Product's content, release by release; last, because any word fits here.
    Route::get('{product}', [PartnerContentLibraryController::class, 'show'])->middleware('restricted:content_library,content-library/show')->name('show');
});
