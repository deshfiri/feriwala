<?php

namespace App\Http\Controllers\Supplier;

use App\Domain\Supplier\Actions\SetOwnSupplierStock;
use App\Domain\Supplier\Enums\StockUpdateStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierStockUpdate;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The Supplier's own stock, from its side (D25, P13-15; D131).
 *
 * Since D131 the vendor's count takes effect at once through
 * {@see SetOwnSupplierStock}; requests of the old kind still pending are closed
 * as superseded. Every offer is reached through the authenticated Supplier's
 * own `offers()` relation, so one Supplier can never touch another's stock.
 */
class StockController extends Controller
{
    /**
     * Offers shown at a time (2026-12-18: every offer was its own card with
     * its own form, in one column without end).
     */
    private const OFFERS_PER_PAGE = 10;

    public function index(Request $request): Response
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $offers = $supplier->offers()
            ->with(['product:id,public_id,name', 'variant:id,public_id', 'stock', 'stockUpdates' => fn ($q) => $q->limit(5)])
            ->orderBy('id')
            ->paginate(self::OFFERS_PER_PAGE)
            ->withQueryString()
            ->through(fn (SupplierOffer $offer) => [
                'id' => $offer->public_id,
                'product_name' => $offer->product->name,
                'variant' => $offer->variant?->public_id,
                'available_quantity' => $offer->stock->quantity ?? 0,
                // Held for Banij's orders: reserved, and committed to an order.
                'reserved_quantity' => ($offer->stock->reserved_quantity ?? 0) + ($offer->stock->processing_quantity ?? 0),
                'is_available' => $offer->is_available,
                // Handed over to Banij (D131).
                'supplied_quantity' => $offer->stock->sold_quantity ?? 0,
                'pending_update' => $offer->stockUpdates->firstWhere('status', StockUpdateStatus::Pending) !== null,
                'recent_updates' => $offer->stockUpdates->map(fn (SupplierStockUpdate $update) => [
                    'id' => $update->public_id,
                    'requested_quantity' => $update->requested_quantity,
                    'status' => $update->status->value,
                    'status_label' => $update->status->label(),
                    'decision_note' => $update->decision_note,
                    'created_at' => $update->created_at?->toIso8601String(),
                ])->all(),
            ]);

        return Inertia::render('supplier/stock/index', ['offers' => $offers]);
    }

    /**
     * The vendor's own stock count, in force at once (D131): what it holds;
     * units already held for Banij's orders stay held.
     */
    public function store(Request $request, string $offer, SetOwnSupplierStock $set): RedirectResponse
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $model = $supplier->offers()->where('public_id', $offer)->firstOrFail();

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $set->handle($supplier, $model, $validated['quantity'], $validated['note'] ?? null);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['quantity' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('supplier.stock.saved')]);

        return back();
    }
}
