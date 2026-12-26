<?php

use App\Http\Controllers\Api\Mobile\V1\Supplier\Payables\PayableController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\PurchaseInvoices\PurchaseInvoiceController;
use Illuminate\Support\Facades\Route;

// What Banij owes the Supplier, per allocated order line (D25, P13-22). Read-only.
Route::middleware('mobile.operational')->group(function () {
    Route::get('payables', [PayableController::class, 'index'])->name('payables.index');
    Route::get('payables/{payable}', [PayableController::class, 'show'])->name('payables.show');

    // A purchase invoice for every payment Banij made for goods (D131 release 4).
    Route::get('purchase-invoices', [PurchaseInvoiceController::class, 'index'])->name('purchase-invoices.index');
    Route::get('purchase-invoices/{invoice}', [PurchaseInvoiceController::class, 'show'])->name('purchase-invoices.show');
    Route::get('purchase-invoices/{invoice}/pdf', [PurchaseInvoiceController::class, 'download'])->name('purchase-invoices.pdf');
});
