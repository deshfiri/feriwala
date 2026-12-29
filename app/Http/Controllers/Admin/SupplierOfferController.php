<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Supplier\Actions\ActivateSupplierOffer;
use App\Domain\Supplier\Actions\DecideOfferAvailabilityRequest;
use App\Domain\Supplier\Actions\SetPreferredSupplierOffer;
use App\Domain\Supplier\Actions\SetSupplierOfferRates;
use App\Domain\Supplier\Actions\SuspendSupplierOffer;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Rules\DecimalAmountRule;
use App\Support\Search\Search;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Staff management of Supplier offers, rates, and the preferred offer (D25,
 * P13-13, P13-14). Everything here is `supplier_pricing.*`.
 */
class SupplierOfferController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', SupplierOffer::class);

        $offers = SupplierOffer::query()
            ->with(['supplier:id,public_id,business_name', 'product:id,public_id,name', 'variant:id,public_id,sku', 'stock'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('supplier'), fn ($q) => $q->whereHas('supplier', fn ($s) => $s->where('public_id', $request->string('supplier')->toString())))
            ->tap(fn ($query) => Search::in($query, $request->string('search')->toString(), [
                Search::code('supplier_offers.reference'),
                Search::product('supplier_offers.product_id'),
                Search::related('supplier_offers.product_variant_id', ProductVariant::query()->select('product_variants.id'), [Search::code('product_variants.sku')]),
                Search::vendor('supplier_offers.supplier_id'),
            ]))
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (SupplierOffer $offer) => $this->row($offer));

        return Inertia::render('admin/supplier-offers/index', ['offers' => $offers]);
    }

    public function show(SupplierOffer $offer): Response
    {
        Gate::authorize('view', $offer);

        $offer->load(['supplier', 'product', 'variant', 'stock', 'priceHistory.changedBy']);

        return Inertia::render('admin/supplier-offers/show', [
            'warehouses' => Inertia::optional(fn () => Warehouse::query()->where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get(['public_id', 'name'])->map(fn (Warehouse $warehouse) => ['id' => $warehouse->public_id, 'name' => $warehouse->name])->all()),
            'offer' => [
                ...$this->row($offer),
                'can_edit' => Gate::allows('edit', $offer),
                // Banij ordering stock from this vendor for its own warehouse (D131).
                'can_order_stock' => request()->user()?->can(PermissionCatalogue::name(PermissionModule::SupplierStock, PermissionAction::Edit)) === true,
                'rate_history' => $offer->priceHistory->map(fn ($change) => [
                    'supplier_rate' => $change->supplier_rate->jsonSerialize(),
                    'platform_rate' => $change->platform_rate->jsonSerialize(),
                    'effective_from' => $change->effective_from->toIso8601String(),
                    'changed_by' => $change->changedBy?->name,
                    'reason' => $change->reason,
                ])->all(),
            ],
        ]);
    }

    /**
     * Approve or refuse a vendor's request to make a product available again.
     */
    public function decideAvailability(Request $request, SupplierOffer $offer, DecideOfferAvailabilityRequest $decide): RedirectResponse
    {
        Gate::authorize('edit', $offer);

        $validated = $request->validate([
            'decision' => ['required', 'in:approve,refuse'],
            'reason' => ['nullable', 'string', 'max:1000', 'required_if:decision,refuse'],
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $decide->handle($offer, $user, $validated['decision'] === 'approve', $validated['reason'] ?? null);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __($validated['decision'] === 'approve' ? 'supplier.admin.offers.availability.approved' : 'supplier.admin.offers.availability.refused')]);

        return back();
    }

    public function setRates(Request $request, SupplierOffer $offer, SetSupplierOfferRates $action): RedirectResponse
    {
        Gate::authorize('edit', $offer);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $validated = $request->validate([
            // Decimal Taka (§36.1) — a rate is typed the same way any other
            // human-facing money field is, never as minor units.
            'supplier_rate' => ['required', new DecimalAmountRule],
            'platform_rate' => ['required', new DecimalAmountRule],
            'supplier_currency_code' => ['nullable', 'string', 'size:3'],
            'platform_currency_code' => ['nullable', 'string', 'size:3'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $supplierCurrency = Currency::from($validated['supplier_currency_code'] ?? $offer->currency_code);
            $platformCurrency = Currency::from($validated['platform_currency_code'] ?? $offer->currency_code);

            $action->handle(
                $offer,
                $reviewer->id,
                DecimalAmount::parse($validated['supplier_rate'], $supplierCurrency),
                DecimalAmount::parse($validated['platform_rate'], $platformCurrency),
                $validated['reason'],
            );
        } catch (InvalidArgumentException|\ValueError $e) {
            throw ValidationException::withMessages(['platform_rate' => $e->getMessage()]);
        }

        return back()->with('success', 'Rates updated.');
    }

    public function activate(Request $request, SupplierOffer $offer, ActivateSupplierOffer $action): RedirectResponse
    {
        Gate::authorize('edit', $offer);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:1000']])['reason'] ?? null;

        try {
            $action->handle($offer, $reviewer->id, $reason);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }

        return back()->with('success', 'Offer activated.');
    }

    public function suspend(Request $request, SupplierOffer $offer, SuspendSupplierOffer $action): RedirectResponse
    {
        Gate::authorize('edit', $offer);

        /** @var User $reviewer */
        $reviewer = $request->user();

        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:1000']])['reason'] ?? null;

        try {
            $action->handle($offer, $reviewer->id, $reason);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['reason' => $e->getMessage()]);
        }

        return back()->with('success', 'Offer suspended.');
    }

    public function makePreferred(Request $request, SupplierOffer $offer, SetPreferredSupplierOffer $action): RedirectResponse
    {
        Gate::authorize('edit', $offer);

        /** @var User $reviewer */
        $reviewer = $request->user();

        try {
            $action->handle($offer, $reviewer->id);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['offer' => $e->getMessage()]);
        }

        return back()->with('success', 'Preferred offer set.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(SupplierOffer $offer): array
    {
        return [
            'id' => $offer->public_id,
            'reference' => $offer->reference,
            'supplier' => $offer->supplier->business_name,
            'product_name' => $offer->product->name,
            'variant_sku' => $offer->variant?->sku,
            'status' => $offer->status->value,
            'is_preferred' => $offer->is_preferred,
            'is_available' => $offer->is_available,
            // The vendor asked Banij to make it available again (owner, 2026-12-26).
            'availability_requested_at' => $offer->availability_requested_at?->toIso8601String(),
            'availability_request_note' => $offer->availability_request_note,
            'wholesale_enabled' => $offer->wholesale_enabled,
            'partner_selling_enabled' => $offer->partner_selling_enabled,
            'supplier_rate' => $offer->supplier_rate->jsonSerialize(),
            'platform_rate' => $offer->platform_rate->jsonSerialize(),
            'platform_margin' => $offer->platformMargin()->jsonSerialize(),
            'available_quantity' => $offer->stock->quantity ?? 0,
        ];
    }
}
