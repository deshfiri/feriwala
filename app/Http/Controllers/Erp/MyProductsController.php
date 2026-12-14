<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\AddressStatus;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Queries\MyProductsOverview;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Http\Controllers\Controller;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Support\Money\Currency;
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
        protected PaymentGatewayManager $gateways,
    ) {}

    public function index(Request $request): Response
    {
        $account = $this->businessAccountFor($request);
        $search = trim($request->string('search')->toString());

        return Inertia::render('catalog/my-products', [
            'products' => $this->overview->page($account, $search),
            'filters' => ['search' => $search],
            // Send my stock to me (2026-12-15): where it can go and how it can be paid.
            'send' => [
                'addresses' => SharedAddress::query()
                    ->where('owner_type', AddressOwnerType::BusinessAccount->value)
                    ->where('owner_id', $account->id)
                    ->where('status', AddressStatus::Active->value)
                    ->orderByDesc('is_default')
                    ->orderBy('id')
                    ->get()
                    ->map(fn (SharedAddress $address) => [
                        'id' => $address->public_id,
                        'label' => $address->contact_name.' · '.$address->detailed_address.(($place = $address->location_snapshot['district']['en'] ?? null) ? ', '.$place : ''),
                        'is_default' => $address->is_default,
                        // An address saved before areas cannot be priced; it says so when chosen.
                        'has_area' => $address->area_id !== null,
                    ])
                    ->values()
                    ->all(),
                'payment_methods' => [
                    ...array_map(fn (string $name) => [
                        'name' => $name,
                        'label' => is_string($label = config("payment.gateways.{$name}.label")) && $label !== '' ? $label : $name,
                    ], $this->gateways->availableFor(Currency::base())),
                    ['name' => WalletPaymentMethod::NAME, 'label' => WalletPaymentMethod::label()],
                ],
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
