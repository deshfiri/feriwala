<?php

use App\Http\Controllers\Admin\SourcingGroupController;
use Illuminate\Support\Facades\Route;

/*
 * Product sourcing groups (legacy).
 * Loaded by routes/web.php, inside the admin group.
 */

/*
 * Product Sourcing Groups: legacy. Same Product links
 * (`catalog/products/{product}/links`) now decide which Products can
 * fulfil one another's orders; groups are kept as history only and
 * no longer affect allocation. Staff-only, behind `sourcing_group.*`.
 */
Route::get('sourcing-groups', [SourcingGroupController::class, 'index'])
    ->name('sourcing-groups.index');
Route::post('sourcing-groups', [SourcingGroupController::class, 'store'])
    ->name('sourcing-groups.store');
Route::get('sourcing-groups/{group}', [SourcingGroupController::class, 'show'])
    ->name('sourcing-groups.show');
Route::patch('sourcing-groups/{group}', [SourcingGroupController::class, 'update'])
    ->name('sourcing-groups.update');
Route::post('sourcing-groups/{group}/toggle', [SourcingGroupController::class, 'toggle'])
    ->name('sourcing-groups.toggle');
Route::post('sourcing-groups/{group}/products', [SourcingGroupController::class, 'addProduct'])
    ->name('sourcing-groups.products.store');
Route::delete('sourcing-groups/{group}/products/{product}', [SourcingGroupController::class, 'removeProduct'])
    ->name('sourcing-groups.products.destroy');
Route::post('sourcing-groups/{group}/mappings', [SourcingGroupController::class, 'mapVariant'])
    ->name('sourcing-groups.mappings.store');
Route::delete('sourcing-groups/{group}/mappings/{mapping}', [SourcingGroupController::class, 'unmapVariant'])
    ->name('sourcing-groups.mappings.destroy');
