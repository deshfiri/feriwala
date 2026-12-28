<?php

namespace App\Http\Controllers\Erp;

use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\UnfinishedOrderStatus;
use App\Domain\Order\ManualSalesChannel;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\UnfinishedOrder;
use App\Domain\Order\PartnerPaymentWindows;
use App\Domain\Order\Queries\CreatableStorefronts;
use App\Domain\Order\Queries\OrderAddressPlace;
use App\Domain\Order\WebsiteCheckoutRules;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Http\Controllers\Concerns\ResolvesOrderStorefront;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Localization\InternationalMobile;
use App\Support\Money\Currency;
use App\Support\Search\Search;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Where a Partner takes an order for their own customer (D68), in a popup over
 * their orders, or on a page of its own at the address itself (D141): the
 * storefront, the customer (typed, or an earlier customer of that store), the
 * address, the products, and how the customer pays — on delivery, or online
 * from a link sent to them, within a time the Partner chooses.
 *
 * It only gathers. Every price is the ERP's quote, and the order is placed by
 * {@see StoreOrderController::store()} through the storefront's own intake.
 */
class NewStoreOrderController extends Controller
{
    use ResolvesOrderStorefront;

    /** Earlier customers offered for one search. */
    public const CUSTOMER_MATCHES = 8;

    public function __construct(
        protected CreatableStorefronts $creatable,
        protected WebsiteCheckoutRules $checkout,
        protected OrderAddressPlace $places,
        protected ManualSalesChannel $channel,
    ) {}

    /**
     * What the form starts from: as JSON to the popup, which draws it over the
     * page it was opened on, and as a page to anyone opening the address itself.
     */
    public function create(Request $request): Response|JsonResponse
    {
        $account = $this->businessAccountFor($request);
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $storefronts = $this->creatable->for($user, $account->id);
        $websites = Website::query()
            ->where('business_account_id', $account->id)
            ->whereIn('public_id', array_column($storefronts, 'value'))
            ->get()
            ->keyBy('public_id');

        $form = [
            // Each storefront with how its customers may pay, as checkout answers it.
            'storefronts' => array_map(function (array $option) use ($websites, $account) {
                // Without a storefront, the business itself (D144).
                $website = $websites->get($option['value']) ?? $this->channel->for($account);
                $currency = Currency::tryFrom($website->currency_code) ?? Currency::BDT;

                return $option + [
                    'payment_methods' => $this->checkout->paymentMethods($website, $currency),
                    'cod_maximum' => $this->checkout->codMaximum($website, $currency)?->jsonSerialize(),
                ];
            }, $storefronts),
            'payment_windows' => PartnerPaymentWindows::options(),
            'default_payment_window' => PartnerPaymentWindows::DEFAULT,
            // Only a Bangladeshi mobile may place an order here (D141).
            'dialling_codes' => array_slice(app(InternationalMobile::class)->options(), 0, 1),
            // "Repeat order", or an order a shopper left unfinished (D99), as the form's starting point.
            'prefill' => $this->repeatOf($request, $account->id, array_column($storefronts, 'value'))
                ?? $this->unfinished($request, $account->id, array_column($storefronts, 'value')),
            'urls' => [
                ...$this->creatable->urls(),
                'customers' => route('store-orders.customers'),
                'back' => route('store-orders.index'),
            ],
        ];

        // One address, two answers: neither may be kept in the other's place.
        return $request->wantsJson() && ! $request->inertia()
            ? new JsonResponse($form, headers: ['Cache-Control' => 'no-store, private'])
            : Inertia::render('store-orders/create', $form);
    }

    /**
     * Earlier customers of one storefront matching a name or mobile number,
     * newest order first, each with the address of their latest order.
     */
    public function customers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'storefront' => ['required', 'string', 'max:40'],
            'search' => ['nullable', 'string', 'max:80'],
        ]);

        $website = $this->managedWebsite($request, $validated['storefront']);
        $search = trim((string) ($validated['search'] ?? ''));

        if (mb_strlen($search) < 2) {
            return new JsonResponse(['data' => []]);
        }

        $customers = WebsiteCustomer::query()
            ->where('website_id', $website->id)
            ->tap(fn ($query) => Search::in($query, $search, [
                Search::text('website_customers.name'),
                Search::phone('website_customers.mobile'),
            ]))
            ->orderByDesc('last_order_at')
            ->limit(self::CUSTOMER_MATCHES)
            ->get();

        return new JsonResponse(['data' => $customers->map(function (WebsiteCustomer $customer) use ($website) {
            /** @var Order|null $latest */
            $latest = Order::query()
                ->where('website_id', $website->id)
                ->where('website_customer_id', $customer->id)
                ->latest('placed_at')
                ->first(['id', 'shipping_address', 'placed_at']);

            return [
                'id' => $customer->public_id,
                'name' => $customer->name,
                'mobile' => $customer->mobile,
                'email' => $customer->email,
                'last_order_at' => $customer->last_order_at?->toIso8601String(),
                'address' => $latest === null ? null : $this->address($latest->shipping_address),
            ];
        })->all()]);
    }

    /**
     * An earlier order to start from, when `?repeat=` names one of this
     * account's storefront orders on a storefront this person may use.
     *
     * @param  list<string>  $storefronts
     * @return array<string, mixed>|null
     */
    protected function repeatOf(Request $request, int $accountId, array $storefronts): ?array
    {
        $publicId = $request->query('repeat');

        if (! is_string($publicId) || $publicId === '') {
            return null;
        }

        /** @var Order|null $order */
        $order = Order::query()
            ->where('public_id', $publicId)
            ->where('business_account_id', $accountId)
            ->where('source', OrderSource::Website->value)
            ->with(['items', 'website:id,public_id,is_manual_channel'])
            ->first();

        $storefront = $order === null ? null : $this->storefrontOf($order, $storefronts);

        if ($order === null || $storefront === null) {
            return null;
        }

        $customer = $order->customer;

        return [
            'from_reference' => $order->storefront_order_reference ?? $order->reference,
            'storefront' => $storefront,
            'customer_name' => (string) ($customer['name'] ?? ''),
            'customer_phone' => (string) ($customer['mobile'] ?? ''),
            'customer_email' => (string) ($customer['email'] ?? ''),
            'address' => $this->address($order->shipping_address),
            'items' => $order->items->map(fn (OrderItem $item) => [
                'sku' => $item->sku,
                'label' => $item->variant_label === null || $item->variant_label === ''
                    ? $item->product_name
                    : $item->product_name.' — '.$item->variant_label,
                'quantity' => $item->quantity,
            ])->values()->all(),
        ];
    }

    /**
     * Which of the storefronts offered now an earlier order goes on again: its
     * own. One taken under the business's name, before there was a storefront,
     * goes on the one there is (D144); with several, the first is only where
     * the form starts, and the person chooses.
     *
     * @param  list<string>  $storefronts
     */
    protected function storefrontOf(Order $order, array $storefronts): ?string
    {
        if ($order->website?->is_manual_channel === true) {
            return $storefronts[0] ?? null;
        }

        return in_array($order->website?->public_id, $storefronts, true) ? $order->website->public_id : null;
    }

    /**
     * What a shopper left at the checkout (D99), when `?unfinished=` names one of
     * a storefront this person may use. The order placed from it is found again
     * by the shopper's number.
     *
     * @param  list<string>  $storefronts
     * @return array<string, mixed>|null
     */
    protected function unfinished(Request $request, int $accountId, array $storefronts): ?array
    {
        $publicId = $request->query('unfinished');

        $left = ! is_string($publicId) || $publicId === '' ? null : UnfinishedOrder::query()
            ->where('public_id', $publicId)
            ->where('business_account_id', $accountId)
            ->whereIn('status', array_column(UnfinishedOrderStatus::open(), 'value'))
            ->with('website:id,public_id')
            ->first();

        if ($left === null || ! in_array($left->website->public_id, $storefronts, true)) {
            return null;
        }

        return [
            'from_reference' => null,
            'storefront' => $left->website->public_id,
            'customer_name' => (string) $left->name,
            'customer_phone' => $left->mobile,
            'customer_email' => (string) $left->email,
            'address' => $this->address($left->shipping_address),
            'items' => $left->items,
        ];
    }

    /**
     * A saved address as the form takes it: the place for the area picker, and
     * the house and road.
     *
     * @param  array<string, mixed>|null  $address
     * @return array{place: array<string, mixed>|null, line1: string, postcode: string}|null
     */
    protected function address(?array $address): ?array
    {
        if ($address === null) {
            return null;
        }

        $place = $this->places->of($address, byName: false);

        return [
            'place' => $place,
            'line1' => (string) ($address['line1'] ?? ''),
            'postcode' => (string) ($address['postcode'] ?? ''),
        ];
    }
}
