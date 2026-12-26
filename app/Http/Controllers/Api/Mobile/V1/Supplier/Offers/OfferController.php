<?php

namespace App\Http\Controllers\Api\Mobile\V1\Supplier\Offers;

use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Supplier\Actions\ChangeOwnSupplierRate;
use App\Domain\Supplier\Actions\SetOwnOfferAvailability;
use App\Domain\Supplier\Actions\SetOwnSupplierStock;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\ResolvesSupplier;
use App\Http\Resources\Mobile\Supplier\Offers\SupplierOfferDetailResource;
use App\Http\Resources\Mobile\Supplier\Offers\SupplierOfferResource;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Rules\DecimalAmountRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * A Supplier's own products, "My Products" (D25, P13-13). Read-only.
 *
 * Every offer is reached through the signed-in Supplier's own `offers()`
 * relation, so another Supplier's offer is a `404`. The platform's rates are
 * never shown: the Supplier sees only its own base price.
 */
class OfferController extends MobileController
{
    use ResolvesSupplier;

    public function __construct(protected ProductMediaStore $media) {}

    /**
     * Offers
     *
     * Every offer the supplier holds, most recently updated first, 15 to a page,
     * with its own rate, supply mode and available quantity.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $offers = $this->supplierFor($request)->offers()
            ->with(['product:id,public_id,name,slug,sku', 'variant.values', 'stock'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        $this->attachImages($offers->getCollection());

        return SupplierOfferResource::collection($offers);
    }

    /**
     * Offer detail
     *
     * One offer with the history of the supplier's own rate. `404` for another
     * supplier's offer.
     */
    public function show(Request $request, string $offer): SupplierOfferDetailResource
    {
        $model = $this->supplierFor($request)->offers()
            ->with(['product', 'variant.values', 'stock', 'priceHistory'])
            ->where('public_id', $offer)
            ->firstOrFail();

        $this->attachImages(collect([$model]));

        return new SupplierOfferDetailResource($model);
    }

    /**
     * Set own supply price
     *
     * The vendor's own price per unit, in force at once (D131). Banij's prices
     * are not touched; an order already allocated keeps the price it had.
     * `422` for a price that is not above zero.
     */
    public function rate(Request $request, string $offer, ChangeOwnSupplierRate $change): SupplierOfferDetailResource
    {
        $supplier = $this->supplierFor($request);
        $model = $supplier->offers()->where('public_id', $offer)->firstOrFail();

        $validated = $request->validate([
            'rate' => ['required', new DecimalAmountRule],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $change->handle($supplier, $model, DecimalAmount::parse($validated['rate'], Currency::from($model->currency_code)), $validated['note'] ?? null);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['rate' => $refused->getMessage()]);
        }

        return $this->show($request, $offer);
    }

    /**
     * Set availability
     *
     * `available: false` marks it unavailable at once: it takes no new order
     * or stock. `available: true` on an unavailable offer asks Banij to make it
     * available again; staff approve or refuse, and `availability_requested_at`
     * is set until they do (owner, 2026-12-26).
     */
    public function availability(Request $request, string $offer, SetOwnOfferAvailability $set): SupplierOfferDetailResource
    {
        $supplier = $this->supplierFor($request);
        $model = $supplier->offers()->where('public_id', $offer)->firstOrFail();

        $validated = $request->validate([
            'available' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $set->handle($supplier, $model, (bool) $validated['available'], $validated['note'] ?? null);

        return $this->show($request, $offer);
    }

    /**
     * Set own stock
     *
     * The stock the vendor physically holds, in force at once (D131). Units
     * already held for Banij's orders stay held; `422` for a count below them.
     * Replaces the older `stock-updates` request, which staff decided.
     */
    public function stock(Request $request, string $offer, SetOwnSupplierStock $set): SupplierOfferDetailResource
    {
        $supplier = $this->supplierFor($request);
        $model = $supplier->offers()->where('public_id', $offer)->firstOrFail();

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $set->handle($supplier, $model, (int) $validated['quantity'], $validated['note'] ?? null);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['quantity' => $refused->getMessage()]);
        }

        return $this->show($request, $offer);
    }

    /**
     * Sets each offer's `cover_image` (its product's first image) from one query.
     *
     * @param  Collection<int, SupplierOffer>  $offers
     */
    protected function attachImages(Collection $offers): void
    {
        $images = ProductMedia::query()
            ->whereIn('product_id', $offers->pluck('product_id')->unique()->all())
            ->where('type', ProductMedia::TYPE_IMAGE)
            ->where('position', 1)
            ->get()
            ->mapWithKeys(fn (ProductMedia $item) => [$item->product_id => [
                'url' => $this->media->url($item->path),
                'alt' => $item->alt_text,
            ]]);

        foreach ($offers as $offer) {
            $offer->setAttribute('cover_image', $images[$offer->product_id] ?? null);
        }
    }
}
