<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Queries\MyProductsOverview;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My Products: the Partner's own stock, kept at Banij Warehouse (D34, amended
 * 2026-12-14, My Products release C).
 *
 * What the account owns of each product and where every unit stands, with a
 * history of each product's movements. Only the account's own stock; no
 * warehouse is ever named.
 */
class MyProductsController extends Controller
{
    use ResolvesBusinessAccount;

    public function __construct(
        protected MyProductsOverview $overview,
    ) {}

    public function index(Request $request): Response
    {
        $account = $this->businessAccountFor($request);
        $search = trim($request->string('search')->toString());

        return Inertia::render('catalog/my-products', [
            'products' => $this->overview->page($account, $search),
            'filters' => ['search' => $search],
        ]);
    }

    /**
     * One product's movements, newest first. A product the account never owned
     * is not found, rather than an empty history that confirms it exists.
     */
    public function history(Request $request, string $product): JsonResponse
    {
        $account = $this->businessAccountFor($request);

        $record = Product::withTrashed()->where('slug', $product)->first();

        abort_if($record === null || ! PartnerStockItem::query()->where('business_account_id', $account->id)->where('product_id', $record->id)->exists(), 404);

        return new JsonResponse($this->overview->history($account, $record));
    }
}
