<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\AddressStatus;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Queries\MyProductsOverview;
use App\Domain\Wholesale\Actions\UseSavedAddressForCheckout;
use App\Domain\Wholesale\Queries\PaymentMethodChoices;
use App\Http\Controllers\Controller;
use App\Support\Money\Currency;
use App\Support\Money\Money;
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
        protected PaymentMethodChoices $paymentChoices,
        protected UseSavedAddressForCheckout $addresses,
    ) {}

    public function index(Request $request): Response
    {
        $account = $this->businessAccountFor($request);
        $search = trim($request->string('search')->toString());
        $stock = $request->string('stock')->toString();
        $stock = array_key_exists($stock, MyProductsOverview::STOCK) ? $stock : null;
        $sort = $request->string('sort')->toString();
        $sort = in_array($sort, MyProductsOverview::SORTS, true) ? $sort : 'recent';

        return Inertia::render('catalog/my-products', [
            'products' => $this->overview->page($account, $search, MyProductsOverview::PER_PAGE, $stock, $sort),
            'filters' => ['search' => $search, 'stock' => $stock, 'sort' => $sort],
            // Send my stock to me (2026-12-15): where it can go and how it can be paid.
            'send' => [
                'addresses' => SharedAddress::query()
                    ->where('owner_type', AddressOwnerType::BusinessAccount->value)
                    ->where('owner_id', $account->id)
                    ->where('status', AddressStatus::Active->value)
                    ->orderByDesc('is_default')
                    ->orderBy('id')
                    ->get()
                    ->map($this->addresses->cardFor(...))
                    ->values()
                    ->all(),
                // With the wallet's balance, before there is a charge to pay from it.
                'payment_methods' => $this->paymentChoices->for($account, Money::zero(Currency::base())),
            ],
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
