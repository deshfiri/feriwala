<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Billing\Exceptions\DeliveryChargeRefused;
use App\Domain\Cases\Queries\CaseLinks;
use App\Domain\Cases\Queries\PartnerCasePayload;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Courier\Queries\ShipmentLabelPanel;
use App\Domain\Courier\Queries\StoreOrderCourierPanel;
use App\Domain\Damage\Queries\DamageReportEligibility;
use App\Domain\Inventory\Queries\PartnerStockAvailability;
use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Location\Queries\AddressDirectory;
use App\Domain\Location\Queries\DeliveryLocationSnapshot;
use App\Domain\Order\Actions\AmendOrder;
use App\Domain\Order\Actions\CancelStoreOrder;
use App\Domain\Order\Actions\ConfirmCodOrder;
use App\Domain\Order\Actions\PlaceOrderOnBehalf;
use App\Domain\Order\Actions\ReviseOrderDetails;
use App\Domain\Order\Actions\SendCodConfirmationCode;
use App\Domain\Order\Actions\SendOrderPaymentLink;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Data\OrderDetailsRevision;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\StoreOrderStep;
use App\Domain\Order\Exceptions\ConfirmationCodesExhausted;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\CreatableStorefronts;
use App\Domain\Order\Queries\OrderCustomerDetails;
use App\Domain\Order\Queries\PartnerOrderEditor;
use App\Domain\Order\Queries\ReturnEligibility;
use App\Domain\Order\Queries\StorefrontProfitSummary;
use App\Domain\Order\Queries\StoreOrderIndex;
use App\Domain\Order\Queries\StoreOrderTimeline;
use App\Domain\Order\WebsiteCheckoutRules;
use App\Domain\Risk\Queries\CustomerSuccessRates;
use App\Domain\Risk\RiskSettings;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Http\Controllers\Concerns\RevisesOrderDetailsForAccount;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\PlaceStoreOrderRequest;
use App\Models\User;
use App\Support\Errors\ErrorKind;
use App\Support\Errors\RestrictedAccess;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use App\Support\Money\Rules\DecimalAmountRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * A Partner's Store Orders: every order from their own storefronts, in one list.
 *
 * Read-only apart from cancelling an order that is still Pending. A Partner
 * never advances a status — confirming, packing and dispatching are the
 * platform's actions — and never reaches another Partner's order: every query
 * here starts from their own account.
 */
class StoreOrderController extends Controller
{
    use ResolvesBusinessAccount;
    use RevisesOrderDetailsForAccount;

    public function __construct(
        protected StoreOrderIndex $index,
        protected StoreOrderTimeline $timeline,
        protected CancelStoreOrder $cancel,
        protected PartnerCasePayload $cases,
        protected ReturnEligibility $eligibility,
        protected CaseLinks $links,
        protected DamageReportEligibility $damageEligibility,
        protected StoreOrderCourierPanel $courier,
        protected PlaceOrderOnBehalf $place,
        protected ConfirmCodOrder $codConfirmation,
        protected SendCodConfirmationCode $codes,
        protected CreatableStorefronts $creatable,
        protected DeliveryLocationSnapshot $places,
        protected AddressDirectory $directory,
    ) {}

    public function index(Request $request, CustomerSuccessRates $successRates, RiskSettings $risk): Response
    {
        $account = $this->businessAccountFor($request);

        $orders = $this->index->query($request, $account->id)
            ->paginate(StoreOrderIndex::PER_PAGE)
            ->withQueryString();

        // The customer's courier record, like the admin list, while staff let Partners see it (D47).
        $rates = $risk->on('partner_history') ? $successRates->for($orders->getCollection()) : [];

        $orders->through(fn (Order $order) => [
            ...$this->index->row($order, forStaff: false),
            'success_rate' => $rates[$order->id] ?? null,
        ]);

        return Inertia::render('store-orders/index', [
            'orders' => $orders,
            'filters' => $request->only(['storefront', 'step', 'payment', 'from', 'to', 'search']),
            // The stages (D50): the same words every list and the tracking page use.
            'steps' => array_map(fn (OrderStage $stage) => ['value' => $stage->value, 'label' => $stage->label()], [...OrderStage::steps(), ...OrderStage::exceptions()]),
            'storefronts' => Website::query()->where('business_account_id', $account->id)->orderBy('name')->get(['public_id', 'name'])
                ->map(fn (Website $website) => ['value' => $website->public_id, 'label' => $website->name])
                ->all(),
            // Only the storefronts this person may run can take an order for a customer.
            'creatable_storefronts' => $request->user() instanceof User ? $this->creatable->for($request->user(), $account->id) : [],
            'create_urls' => $this->creatable->urls(),
        ]);
    }

    public function show(Request $request, string $order): Response
    {
        $record = $this->own($request, $order);
        $record->load(['items', 'payment', 'website:id,public_id,name']);

        $timeline = $this->timeline->forPartner($record);
        $profit = app(StorefrontProfitSummary::class)->forOrder($record);

        return Inertia::render('store-orders/show', [
            'order' => $this->index->row($record, forStaff: false) + [
                'customer_phone' => $record->customer['mobile'] ?? null,
                // Who the order is for and where it goes, read once for every screen.
                'customer_details' => OrderCustomerDetails::of($record),
                'shipping_address' => $record->shipping_address,
                'cancellation_reason' => $record->cancellation_reason,
                'items' => $record->items->map(fn ($item) => [
                    'sku' => $item->sku,
                    'name' => $item->product_name,
                    'variant' => $item->variant_label,
                    'quantity' => $item->quantity,
                    'line_total' => $item->line_total->jsonSerialize(),
                ])->all(),
            ],
            'urls' => [
                'back' => route('store-orders.index'),
                'cancel' => route('store-orders.cancel', $record->public_id),
                'advance' => null,
                'request_case' => route('cases.create', $record->public_id),
                'report_damage' => route('damages.create', $record->public_id),
                'confirm' => route('store-orders.confirm', $record->public_id),
                'resend_code' => route('store-orders.resend-code', $record->public_id),
                'payment_link' => route('store-orders.payment-link', $record->public_id),
                // The settlement statement, once the order is delivered and settled.
                'settlement' => ($profit['delivered_at'] ?? null) !== null ? route('store-orders.settlement', $record->public_id) : null,
                'repeat' => route('store-orders.create', ['repeat' => $record->public_id]),
            ],
            // How the customer pays, and for an online order its link (D68).
            'payment' => $this->paymentPanel($request, $record),
            // The Partner reads the whole timeline; they get no next-action button.
            'timeline' => ['next_action' => null] + $timeline,
            // Customer-safe: the courier, its reference and Banij's own status.
            'courier' => $this->courier->forPartner($record),
            // Each parcel's printable label, through the Partner's own print page.
            'shipping_labels' => app(ShipmentLabelPanel::class)->forPartner($record),
            // Every return and exchange asked for on this order (D35).
            'cases' => $this->cases->forOrder($record),
            'exchange_origin' => $this->links->exchangeOriginForPartner($record),
            // The Partner's profit on this order: how much, and when it is credited.
            'profit' => $profit,
            // "Edit order": the customer's details and address, before processing.
            'editor' => app(PartnerOrderEditor::class)->for($record, $this->mayManageOrderStore($request, $record)),
            'can' => [
                'advance' => false,
                'cancel' => StoreOrderStep::for($record->status) === StoreOrderStep::Pending && ! $timeline['cancelled'],
                'request_case' => $this->mayRequestCase($request, $record),
                'report_damage' => $this->mayReportDamage($request, $record),
                'confirm_with_code' => $record->status === OrderStatus::CustomerVerificationPending && $this->mayManageOrderStore($request, $record),
                // Start a new order from this one's customer and products.
                'repeat' => $record->source === OrderSource::Website && $this->mayManageOrderStore($request, $record),
            ],
        ]);
    }

    /**
     * How the order is paid. An online order says whether it still waits, until
     * when, and whether its link can be shared or sent again.
     *
     * @return array<string, mixed>
     */
    protected function paymentPanel(Request $request, Order $order): array
    {
        $payment = $order->payment;

        if ($payment === null || $order->isCashOnDelivery()) {
            return ['method' => 'cod'];
        }

        $links = app(SendOrderPaymentLink::class);
        $awaiting = $links->canSend($order);
        $email = $order->customer['email'] ?? null;

        return [
            'method' => 'online',
            'status' => $payment->status->value,
            'amount' => $payment->amount->jsonSerialize(),
            'expires_at' => $payment->expires_at?->toIso8601String(),
            'awaiting' => $awaiting,
            'can_share' => $awaiting && $this->mayManageOrderStore($request, $order),
            'has_email' => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
            'sends_left' => max(0, SendOrderPaymentLink::MAX_SENDS - $links->sendsUsed($order)),
        ];
    }

    /**
     * The business corrects who its own order is for, where it goes, or the
     * note — before the order reaches processing, and only by someone who runs
     * the store it came through. Never the items or what it costs. Applied as
     * one recorded revision with a reason, exactly as Banij staff's are.
     */
    /**
     * What changing the products would do, worked out by the server (D68):
     * the new lines, totals and profit, nothing saved.
     */
    public function previewLines(Request $request, string $order, AmendOrder $amend): JsonResponse
    {
        $record = $this->own($request, $order);
        $this->assertMayManage($request, $record);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return new JsonResponse(['data' => $amend->previewForAccount($actor, $record, $this->linesAmendment($request, preview: true))]);
    }

    /**
     * Change the products of a cash-on-delivery order before processing (D68):
     * add, remove or change quantities, at the storefront's own prices, as one
     * recorded revision with a reason.
     */
    public function amendLines(Request $request, string $order, AmendOrder $amend): RedirectResponse
    {
        $record = $this->own($request, $order);
        $this->assertMayManage($request, $record);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        try {
            $revision = $amend->handleForAccount($actor, $record, $this->linesAmendment($request, preview: false));
        } catch (OrderRevisionRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.revision.applied', ['number' => $revision->revision_number])]);

        return back();
    }

    /**
     * The products the order should have afterwards, as the Partner chose them:
     * existing lines by their identifier, new ones by SKU, quantities only.
     */
    protected function linesAmendment(Request $request, bool $preview): OrderAmendment
    {
        $validated = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.id' => ['nullable', 'string', 'max:64'],
            'lines.*.sku' => ['nullable', 'required_without:lines.*.id', 'string', 'max:120'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:9999'],
            'reason' => $preview ? ['nullable', 'string', 'max:1000'] : ['required', 'string', 'min:'.ReviseOrderDetails::MINIMUM_REASON, 'max:1000'],
            'base_revision' => ['required', 'integer', 'min:0'],
            'idempotency_key' => $preview ? ['nullable', 'string', 'max:64'] : ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
        ]);

        return new OrderAmendment(
            details: new OrderDetailsRevision(
                customer: [],
                shippingAddress: [],
                billingAddress: [],
                customerNote: null,
                noteGiven: false,
                reason: (string) ($validated['reason'] ?? 'Preview of a product change.'),
                internalNote: null,
                baseRevision: (int) $validated['base_revision'],
                idempotencyKey: 'account-lines-'.($validated['idempotency_key'] ?? Str::uuid()->toString()),
            ),
            lines: array_values(array_map(fn (array $line) => [
                'id' => isset($line['id']) && $line['id'] !== '' ? (string) $line['id'] : null,
                'sku' => isset($line['sku']) && $line['sku'] !== '' ? (string) $line['sku'] : null,
                'quantity' => (int) $line['quantity'],
                'unit_price' => null,
            ], $validated['lines'])),
            discount: null,
            delivery: null,
        );
    }

    public function revise(Request $request, string $order, ReviseOrderDetails $revise): RedirectResponse
    {
        $record = $this->own($request, $order);
        $this->assertMayManage($request, $record);

        return $this->reviseDetailsForAccount($request, $record, $revise);
    }

    /**
     * The storefront's products a customer can be sold, for the "new order" form's picker.
     */
    public function products(Request $request): JsonResponse
    {
        $website = $this->managedWebsite($request, (string) $request->query('storefront'));
        $search = trim((string) $request->query('search', ''));
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';

        $selections = WebsiteProduct::query()
            ->where('website_id', $website->id)
            ->published()
            ->whereHas('product', fn ($query) => $query->when(
                $search !== '',
                fn ($products) => $products->where(fn ($match) => $match->where('name', 'ilike', $like)->orWhere('sku', 'ilike', $like)),
            ))
            ->with([
                'product.variants' => fn ($variants) => $variants->where('is_active', true)->with('values'),
                'product.media' => fn ($media) => $media->where('type', ProductMedia::TYPE_IMAGE)->orderBy('position'),
            ])
            ->latest('id')
            ->limit(40)
            ->get();

        $options = [];
        $images = app(ProductMediaStore::class);
        // The product's own photo, or its variation's when it has one.
        $photo = function (Product $product, ?int $variantId) use ($images): ?string {
            $media = ($variantId === null ? null : $product->media->firstWhere('product_variant_id', $variantId))
                ?? $product->media->first();

            return $media instanceof ProductMedia ? $images->url($media->path, $media->disk) : null;
        };

        foreach ($selections as $selection) {
            $price = $selection->sellingPrice();
            $product = $selection->product;

            if ($price === null) {
                continue;
            }

            if ($product->variants->isEmpty()) {
                $options[] = ['sku' => $product->sku, 'label' => $product->name, 'price' => $price->jsonSerialize(), 'image' => $photo($product, null)];

                continue;
            }

            foreach ($product->variants as $variant) {
                $options[] = [
                    'sku' => $variant->sku,
                    'label' => $product->name.' — '.$variant->values->pluck('value')->implode(' / '),
                    'price' => $price->jsonSerialize(),
                    'image' => $photo($product, $variant->id),
                ];
            }
        }

        // What is left to sell, as the storefront's own inventory answers it.
        $stock = app(PartnerStockAvailability::class)->forSkus(array_column($options, 'sku'), $website->businessAccount);

        $options = array_map(fn (array $option) => $option + [
            'stock' => isset($stock[$option['sku']]) ? (int) $stock[$option['sku']]['quantity'] : null,
        ], $options);

        return new JsonResponse(['data' => $options]);
    }

    /**
     * What an order would cost, priced by the ERP — the form shows it and never works it out.
     */
    public function quote(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'storefront' => ['required', 'string', 'max:40'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.sku' => ['required', 'string', 'max:64'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'discount' => ['nullable', new DecimalAmountRule],
            // The place picked so far: the delivery charge is priced from it
            // (D37, D46) once one is chosen.
            'area_id' => ['nullable', 'string', 'max:80'],
            'division_id' => ['nullable', 'integer'],
            'district_id' => ['nullable', 'integer'],
            // Online adds the gateway fee when the customer pays it (D54, D68).
            'payment_method' => ['nullable', Rule::in(WebsiteCheckoutRules::METHODS)],
            // One of the storefront's own coupons, instead of a hand discount.
            'coupon_code' => ['nullable', 'string', 'max:64'],
        ]);

        $website = $this->managedWebsite($request, $validated['storefront']);
        $place = ($validated['area_id'] ?? null) !== null
            ? $this->pickedArea($validated['area_id'])
            : $this->pickedDistrict($validated['division_id'] ?? null, $validated['district_id'] ?? null);

        try {
            $quote = $this->place->quote($website, $validated['items'], $this->discountFrom($website, $validated['discount'] ?? null), $place, $validated['payment_method'] ?? 'cod', $validated['coupon_code'] ?? null);
        } catch (WebsiteOrderRefused $refused) {
            if ($refused->errorCode === 'coupon_not_applicable') {
                throw ValidationException::withMessages(['coupon_code' => $this->couponRefusal($refused)]);
            }

            throw ValidationException::withMessages([
                match ($refused->errorCode) {
                    'discount_too_large' => 'discount',
                    DeliveryChargeRefused::ADDRESS_UNRESOLVED => isset($validated['area_id']) ? 'area_id' : 'district_id',
                    default => 'items',
                } => $refused->getMessage(),
            ]);
        }

        return new JsonResponse(['data' => [
            'lines' => array_map(fn ($line) => [
                'sku' => $line->sku,
                'name' => $line->product->name,
                'quantity' => $line->quantity,
                'unit_price' => $line->unitPrice->jsonSerialize(),
                'line_total' => $line->total()->jsonSerialize(),
            ], $quote->lines),
            'subtotal' => $quote->subtotal->jsonSerialize(),
            'discount' => $quote->discount->jsonSerialize(),
            // The coupon that gave the discount, when one did.
            'coupon' => $quote->coupon?->code,
            // Until a district is picked there is no delivery charge and no
            // total to show (D37): the form asks for the place instead.
            'delivery' => $quote->isDeliveryPriced() ? $quote->delivery->jsonSerialize() : null,
            'delivery_area' => $quote->deliverySummary()['area'],
            'delivery_free' => $quote->deliveryCharge?->isFree() ?? false,
            // What a heavy order adds, when it adds anything (D46).
            'delivery_weight' => $quote->deliverySummary()['weight'],
            'tax' => $quote->tax->addedTotal()->jsonSerialize(),
            // The online payment fee, only when the customer pays it (D54).
            'payment_fee' => $quote->paymentFee !== null && $quote->paymentFeePayer === 'customer' ? $quote->paymentFee->jsonSerialize() : null,
            'total' => $quote->isDeliveryPriced() ? $quote->total->jsonSerialize() : null,
        ]]);
    }

    /**
     * The area a form has picked from the address list, or refused.
     */
    protected function pickedArea(string $key): AddressArea
    {
        return $this->directory->find($key)
            ?? throw ValidationException::withMessages(['area_id' => __('store_orders.create.bad_location')]);
    }

    /**
     * The district a half-filled form has picked, checked against the
     * directory (and against its division, when one is picked). Null while none
     * is; refused when the pair does not belong together.
     */
    protected function pickedDistrict(?int $divisionId, ?int $districtId): ?BdLocation
    {
        if ($districtId === null) {
            return null;
        }

        $district = BdLocation::query()
            ->ofType(BdLocationType::District)
            ->where('id', $districtId)
            ->where('is_active', true)
            ->when($divisionId !== null, fn ($query) => $query->where('parent_id', $divisionId))
            ->first();

        if ($district === null) {
            throw ValidationException::withMessages(['district_id' => __('store_orders.create.bad_location')]);
        }

        return $district;
    }

    /**
     * Take an order for one of the Partner's own customers: cash on delivery,
     * or online from a payment link sent to the customer (D68).
     */
    public function store(PlaceStoreOrderRequest $request, SendOrderPaymentLink $links): RedirectResponse
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        $validated = $request->validated();
        $website = $this->managedWebsite($request, $validated['storefront']);

        $area = ($validated['area_id'] ?? null) !== null ? $this->pickedArea($validated['area_id']) : null;

        $shipping = $area !== null
            ? $this->places->forArea($area, $validated['line1'], $validated['postcode'] ?? null)
            : $this->places->for(
                (int) $validated['division_id'],
                (int) $validated['district_id'],
                (int) $validated['upazila_id'],
                isset($validated['union_id']) ? (int) $validated['union_id'] : null,
                $validated['line1'],
                $validated['postcode'] ?? null,
            );

        if ($shipping === null) {
            throw ValidationException::withMessages(['district_id' => __('store_orders.create.bad_location')]);
        }

        try {
            [$order] = $this->place->handle(
                $website,
                $actor,
                [
                    'name' => $validated['customer_name'],
                    'mobile' => $validated['customer_phone'],
                    'email' => $validated['customer_email'] ?? null,
                ],
                $shipping,
                $validated['items'],
                $validated['token'],
                $validated['note'] ?? null,
                $this->discountFrom($website, $validated['discount'] ?? null),
                // Where the order goes prices the delivery (D37, D46): the area,
                // or the older chain's upazila.
                $area ?? BdLocation::query()->find((int) $shipping['upazila_id']),
                isset($validated['expected_total']) ? DecimalAmount::parse($validated['expected_total']) : null,
                $validated['payment_method'] ?? 'cod',
                isset($validated['payment_window_minutes']) ? (int) $validated['payment_window_minutes'] : null,
                $validated['coupon_code'] ?? null,
            );
        } catch (WebsiteOrderRefused $refused) {
            if ($refused->errorCode === 'coupon_not_applicable') {
                throw ValidationException::withMessages(['coupon_code' => $this->couponRefusal($refused)]);
            }

            // A Conditional account whose wallet cannot cover the wholesale price
            // and delivery: the partner is told how much, with Add Balance.
            if ($refused->isInsufficientPartnerBalance()) {
                throw RestrictedAccess::because(
                    ErrorKind::InsufficientBalance,
                    __('wallet.order_refused.partner', [
                        'required' => $refused->internal['required']['formatted'] ?? '',
                        'available' => $refused->internal['available']['formatted'] ?? '',
                    ]),
                    status: 422,
                );
            }

            throw ValidationException::withMessages([
                match ($refused->errorCode) {
                    'invalid_mobile_number' => 'customer_phone',
                    'discount_too_large' => 'discount',
                    'price_mismatch' => 'expected_total',
                    'payment_method_unavailable', 'cod_not_available', 'cod_limit_exceeded', 'payer_address_incomplete' => 'payment_method',
                    DeliveryChargeRefused::ADDRESS_UNRESOLVED => $area !== null ? 'area_id' : 'district_id',
                    default => 'items',
                } => $refused->errorCode === 'price_mismatch' ? __('store_orders.create.total_changed') : $refused->getMessage(),
            ]);
        }

        if (($validated['payment_method'] ?? 'cod') === 'online') {
            Inertia::flash('toast', $this->sendFirstLink($links, $order, $actor, (bool) ($validated['send_sms'] ?? false), (bool) ($validated['send_email'] ?? false)));
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('store_orders.create.placed')]);
        }

        return to_route('store-orders.show', $order->public_id);
    }

    /**
     * Why a coupon did not apply, in the Partner's words.
     */
    protected function couponRefusal(WebsiteOrderRefused $refused): string
    {
        $reason = (string) ($refused->details['reason'] ?? 'unknown');
        $key = 'store_orders.create.coupon_refused.'.$reason;
        $line = __($key, ['amount' => $refused->details['minimum']['formatted'] ?? '']);

        return is_string($line) && $line !== $key ? $line : (string) __('store_orders.create.coupon_refused.unknown');
    }

    /**
     * The customer's first payment link, as the Partner asked for it. Never
     * fails an order already placed: what could not be sent is said, and the
     * order page has the link to copy and send again.
     *
     * @return array{type: string, message: string}
     */
    protected function sendFirstLink(SendOrderPaymentLink $links, Order $order, User $actor, bool $bySms, bool $byEmail): array
    {
        if (! $bySms && ! $byEmail) {
            return ['type' => 'success', 'message' => __('store_orders.paying.placed_share')];
        }

        try {
            $sent = $links->handle($order, $bySms, $byEmail, $actor)['sent'];
        } catch (Throwable $failure) {
            report($failure);

            return ['type' => 'warning', 'message' => __('store_orders.paying.placed_not_sent')];
        }

        return ['type' => 'success', 'message' => __('store_orders.paying.placed_sent.'.implode('_', $sent))];
    }

    /**
     * The customer reads the Partner the code they were sent, and the Partner
     * enters it to confirm their cash-on-delivery order.
     */
    public function confirm(Request $request, string $order): RedirectResponse
    {
        $record = $this->own($request, $order);
        $this->assertMayManage($request, $record);

        $validated = $request->validate(['code' => ['required', 'string', 'max:16']]);

        try {
            $this->codConfirmation->handle($record, trim($validated['code']));
        } catch (WebsiteOrderRefused $refused) {
            throw ValidationException::withMessages(['code' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('store_orders.create.confirmed')]);

        return back();
    }

    /**
     * Send the customer another confirmation code.
     */
    public function resendCode(Request $request, string $order): RedirectResponse
    {
        $record = $this->own($request, $order);
        $this->assertMayManage($request, $record);

        abort_if($record->status !== OrderStatus::CustomerVerificationPending, 409);

        try {
            $this->codes->handle($record);
        } catch (ResendTooSoon $tooSoon) {
            throw ValidationException::withMessages(['code' => __('store_orders.create.resend_wait', ['seconds' => $tooSoon->secondsRemaining])]);
        } catch (ConfirmationCodesExhausted) {
            throw ValidationException::withMessages(['code' => __('store_orders.create.resend_exhausted')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('store_orders.create.code_sent')]);

        return back();
    }

    public function cancel(Request $request, string $order): RedirectResponse
    {
        $record = $this->own($request, $order);
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        try {
            $this->cancel->handle($record, $actor, $validated['reason'], asPartner: true);
        } catch (StoreOrderRefused $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('store_orders.cancelled')]);

        return back();
    }

    /**
     * Whether this person may ask for a return or an exchange on this order: it
     * can still come back, and they may manage the store it came through.
     */
    protected function mayRequestCase(Request $request, Order $order): bool
    {
        $user = $request->user();
        $website = $order->website_id === null ? null : Website::query()->find($order->website_id);

        return $user instanceof User
            && $website !== null
            && $this->eligibility->for($order)['eligible']
            && Gate::forUser($user)->allows('manage', $website);
    }

    /**
     * Whether this person may report a damaged item on this order: something on it
     * can still be reported, and they manage the store it came through.
     */
    protected function mayReportDamage(Request $request, Order $order): bool
    {
        $user = $request->user();
        $website = $order->website_id === null ? null : Website::query()->find($order->website_id);

        return $user instanceof User
            && $website !== null
            && $this->damageEligibility->for($order)['eligible']
            && Gate::forUser($user)->allows('manage', $website);
    }

    /**
     * One of this Partner's own storefronts they may run, or a 404 / 403.
     */
    protected function managedWebsite(Request $request, string $publicId): Website
    {
        $account = $this->businessAccountFor($request);

        /** @var Website|null $website */
        $website = Website::query()
            ->where('business_account_id', $account->id)
            ->where('public_id', $publicId)
            ->first();

        abort_if($website === null, 404);

        $user = $request->user();

        abort_unless($user instanceof User && Gate::forUser($user)->allows('manage', $website), 403);

        return $website;
    }

    /**
     * The seller's discount as money in the storefront's currency, or null when none was entered.
     */
    protected function discountFrom(Website $website, mixed $entered): ?Money
    {
        if (! is_string($entered) || trim($entered) === '') {
            return null;
        }

        return DecimalAmount::parse(trim($entered), Currency::tryFrom($website->currency_code) ?? Currency::BDT);
    }

    /**
     * Whoever may run the storefront an order came through may confirm it.
     */
    protected function assertMayManage(Request $request, Order $order): void
    {
        abort_unless($this->mayManageOrderStore($request, $order), 403);
    }

    protected function mayManageOrderStore(Request $request, Order $order): bool
    {
        $user = $request->user();
        $website = $order->website_id === null ? null : Website::query()->find($order->website_id);

        return $user instanceof User && $website !== null && Gate::forUser($user)->allows('manage', $website);
    }

    /**
     * The order, if it is a Store Order of this Partner's account — a 404 otherwise.
     * A replacement order an exchange sent is one of them: it was sent from the same store.
     */
    protected function own(Request $request, string $publicId): Order
    {
        $account = $this->businessAccountFor($request);

        /** @var Order|null $order */
        $order = Order::query()
            ->where('public_id', $publicId)
            ->whereIn('source', [OrderSource::Website->value, OrderSource::Exchange->value])
            ->where('business_account_id', $account->id)
            ->first();

        abort_if($order === null, 404);

        return $order;
    }
}
