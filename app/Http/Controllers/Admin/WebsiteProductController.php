<?php

namespace App\Http\Controllers\Admin;

use App\Concerns\ResolvesWebsiteForStaff;
use App\Domain\Catalog\Enums\SalesChannel;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Catalog\PurchasedProducts;
use App\Domain\Website\Models\WebsiteProduct;
use App\Http\Controllers\Erp\WebsiteProductController as PartnerWebsiteProductController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The products a partner's storefront sells, chosen and priced by platform
 * staff on their behalf.
 *
 * The partner's controller, unchanged — selection is still never authorship, a
 * price is still held to the bounds an administrator set, and the publish limit
 * still counts — plus one thing the partner has no need of here: a way to find a
 * product to add. A partner picks from the catalogue's own pages; staff have no
 * such page for someone else's shop, so the products page has a panel.
 * It offers only what the partner could have chosen themselves
 * ({@see ProductEligibility} and {@see PurchasedProducts}), so
 * staff cannot sell a partner something the partner is not entitled to.
 */
class WebsiteProductController extends PartnerWebsiteProductController
{
    use ResolvesWebsiteForStaff;

    /** How many products the panel lists at a time. */
    protected const PER_PAGE = 20;

    /**
     * The products the partner could choose, for the panel: those not on this
     * storefront yet first, then by name, narrowed by name or BPC.
     *
     * `added` names what the panel has added since it opened. Those keep the
     * place they had, or every one added would move the list up and the next
     * page would miss a product.
     */
    public function available(Request $request, string $website): JsonResponse
    {
        $record = $this->websiteFor($request, $website);

        $term = mb_substr(trim($request->string('q')->toString()), 0, 100);
        $page = max(1, $request->integer('page', 1));
        $added = array_values(array_filter($request->array('added'), is_string(...)));

        $selected = WebsiteProduct::query()
            ->where('website_id', $record->id)
            ->pluck('product_id')
            ->all();

        $media = app(ProductMediaStore::class);

        // What the partner may sell: eligible in the channel, and — unless the
        // account sells straight from the catalogue — bought. The same two
        // questions the add step asks, so every product here can be added.
        $products = app(PurchasedProducts::class)->onlySellable(
            $this->eligibility->query($record->businessAccount, SalesChannel::Dropshipping),
            $record->businessAccount,
        )
            ->when($term !== '', fn ($query) => $query->where(fn ($match) => $match
                ->whereLike('name', '%'.addcslashes($term, '%_\\').'%')
                ->orWhereLike('sku', '%'.addcslashes($term, '%_\\').'%')))
            ->with(['media' => fn ($query) => $query->where('type', ProductMedia::TYPE_IMAGE)->orderBy('position')])
            ->orderByRaw(
                'exists (select 1 from website_products where website_products.product_id = products.id and website_products.website_id = ?)'
                    .($added === [] ? '' : ' and products.public_id not in ('.implode(', ', array_fill(0, count($added), '?')).')'),
                [$record->id, ...$added],
            )
            ->orderBy('name')
            ->orderBy('id')
            ->offset(($page - 1) * self::PER_PAGE)
            ->limit(self::PER_PAGE + 1)
            ->get();

        return response()->json([
            'data' => $products->take(self::PER_PAGE)->map(function (Product $product) use ($media, $selected) {
                $image = $product->media->first();

                return [
                    'id' => $product->public_id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'image' => $image === null ? null : $media->url($image->path),
                    'selected' => in_array($product->id, $selected, true),
                ];
            })->values(),
            'has_more' => $products->count() > self::PER_PAGE,
        ]);
    }
}
