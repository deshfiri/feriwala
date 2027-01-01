<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Enums\AddressType;
use App\Domain\Account\Models\UserAddress;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\ClientAddressType;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Address\Queries\SharedAddressesForOwner;
use App\Domain\Billing\CouponFinder;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Catalog\Enums\SalesChannel;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductAttributeValue;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Order\Actions\PlaceWholesaleOrder;
use App\Domain\Order\Enums\IntendedResaleChannel;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wholesale\Actions\ApplyCheckoutCoupon;
use App\Domain\Wholesale\Actions\ConfirmCheckout;
use App\Domain\Wholesale\Actions\OpenCart;
use App\Domain\Wholesale\Actions\SaveCheckoutAddress;
use App\Domain\Wholesale\Actions\UseSavedAddressForCheckout;
use App\Domain\Wholesale\Data\CartLineQuote;
use App\Domain\Wholesale\Exceptions\CheckoutRefused;
use App\Domain\Wholesale\Models\Cart;
use App\Domain\Wholesale\Queries\PaymentMethodChoices;
use App\Domain\Wholesale\Queries\PriceCheckout;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Localization\InternationalMobile;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ERP wholesale checkout (§14).
 *
 * **Self-scoped through the signed-in person**, like the cart it checks out: there
 * is no cart or address identifier in any URL or form. **Nothing priced by the
 * browser is used** — the page shows what the server priced on this request, a
 * coupon is sent as a code, and an address as the address and nothing else.
 *
 * A cart that is not ready — a line with a problem, a price not yet accepted,
 * nothing in it — is sent back to the cart, where the reason is shown.
 */
class WholesaleCheckoutController extends Controller
{
    use ResolvesBusinessAccount;

    public function __construct(
        protected OpenCart $carts,
        protected PriceCheckout $checkout,
        protected ProductEligibility $eligibility,
        protected PaymentMethodChoices $paymentChoices,
    ) {}

    public function show(Request $request, PlaceWholesaleOrder $orders, SharedAddressesForOwner $addresses, UseSavedAddressForCheckout $useAddress): Response|RedirectResponse
    {
        $account = $this->businessAccountFor($request);

        if (! $this->eligibility->allowsChannel($account, SalesChannel::Wholesale)) {
            return redirect()->route('wholesale.cart.show');
        }

        $cart = $this->carts->find($this->person($request), $account);
        $quote = $this->checkout->quote($cart, $account);

        if ($cart === null || ! $quote->cart->isReadyForCheckout()) {
            Inertia::flash('toast', ['type' => 'warning', 'message' => __('wholesale.checkout.cart_not_ready')]);

            return redirect()->route('wholesale.cart.show');
        }

        $fingerprint = $quote->fingerprint();
        $pending = $orders->awaitingPaymentFor($cart);

        // The wallet is always on offer — greyed out, with its balance, when it
        // cannot cover this order — and counts as a standing choice only while it can.
        // Every order is paid in full, so the wallet is charged the whole total (D34).
        $choices = $this->paymentChoices->for($account, $quote->total);
        $standing = array_column(array_filter($choices, fn (array $choice) => $choice['sufficient']), 'name');
        // Short, but with something to spend: the wallet pays that and a gateway the rest (D138).
        $walletPart = WalletPaymentMethod::partOf($account, $quote->total);
        $book = $this->addressBook($account->id, $quote->addressInUse(), $addresses, $useAddress);

        // Each line's photo, read in one query for the whole cart.
        (new EloquentCollection(array_map(fn (CartLineQuote $line) => $line->item->product, $quote->cart->lines)))
            ->load(['media' => fn ($media) => $media->where('type', ProductMedia::TYPE_IMAGE)->orderBy('position')]);

        return Inertia::render('wholesale/checkout', [
            'checkout' => [
                'fingerprint' => $fingerprint,
                'payment_methods' => $choices,
                'confirmation' => $this->confirmation($cart, $fingerprint, $standing, $walletPart !== null),
                // Every figure worked out here; the page only shows them (D138).
                'wallet_part' => $walletPart === null ? null : [
                    'balance' => WalletPaymentMethod::spendable($account, $quote->total)?->jsonSerialize(),
                    'wallet' => $walletPart->jsonSerialize(),
                    'online' => $quote->total->minus($walletPart)->jsonSerialize(),
                ],
                'lines' => array_map(fn (CartLineQuote $line) => $this->line($line), $quote->cart->lines),
                'subtotal' => $quote->cart->subtotal->jsonSerialize(),
                // The coupon typed, or one Banij applied on its own (D124).
                'coupon' => $quote->coupon === null ? null : [
                    'entered' => $cart->coupon_code ?? $quote->coupon->coupon?->code,
                    ...$quote->coupon->toArray(),
                ],
                'given_coupons' => app(CouponFinder::class)->givenTo($account, CouponModule::Wholesale),
                'discount' => $quote->discount->jsonSerialize(),
                'delivery' => $quote->delivery->jsonSerialize(),
                // By the address's zone and the order's weight (D160).
                ...$quote->deliverySummary(),
                'delivery_discount' => $quote->deliveryDiscount?->jsonSerialize(),
                // Delivery before its coupon, to show the charge and the discount apart.
                'delivery_charge' => ($quote->deliveryDiscount === null ? $quote->delivery : $quote->delivery->plus($quote->deliveryDiscount))->jsonSerialize(),
                'tax' => $quote->tax->toArray(),
                'tax_added' => $quote->tax->addedTotal()->jsonSerialize(),
                'platform_fee' => $quote->platformFee->shown(),
                'total' => $quote->total->jsonSerialize(),
                'addresses' => [
                    'billing' => $quote->billingAddress?->toSnapshot(),
                    'shipping' => $quote->shippingAddress?->toSnapshot(),
                ],
                'address_book' => $book['rows'],
                'selected_address_id' => $book['selected'],
                // Adding an address without leaving checkout: the address book's own form.
                'new_address' => [
                    'can_create' => Gate::forUser($this->person($request))->allows('create', SharedAddress::class),
                    'types' => array_map(fn (ClientAddressType $type) => $type->value, ClientAddressType::cases()),
                    'dialling_codes' => app(InternationalMobile::class)->options(),
                ],
                'ready_to_confirm' => $quote->isReadyToConfirm(),
                // Store at Banij Warehouse or deliver: one place, never a warehouse name.
                'destination' => $quote->destination?->value,
                'destinations' => array_map(fn (WholesaleDestination $option) => [
                    'value' => $option->value,
                    'label' => $option->label(),
                    'hint' => __('wholesale.checkout.destination.'.$option->value.'.hint'),
                ], WholesaleDestination::availableFor($account)),
                // An order from this cart already waiting for payment (P4-9).
                'pending_order' => $pending === null ? null : [
                    'id' => $pending->public_id,
                    'reference' => $pending->reference,
                ],
                'resale_channels' => IntendedResaleChannel::values(),
            ],
        ]);
    }

    public function applyCoupon(Request $request, ApplyCheckoutCoupon $apply): RedirectResponse
    {
        $account = $this->businessAccountFor($request);

        abort_unless($this->eligibility->allowsChannel($account, SalesChannel::Wholesale), 403);

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:64'],
        ]);

        // An empty code takes the coupon off, as Remove does (D124).
        if (trim((string) ($validated['code'] ?? '')) === '') {
            return $this->removeCoupon($request);
        }

        try {
            $outcome = $apply->handle($this->person($request), $account, (string) $validated['code']);
        } catch (CheckoutRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        if (! $outcome->isAccepted) {
            throw ValidationException::withMessages(['code' => $outcome->message()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('wholesale.checkout.coupon_applied', ['code' => $outcome->coupon?->code])]);

        return back();
    }

    /**
     * Store at Banij Warehouse, or deliver to my address (D34, amended
     * 2026-12-14). The summary is priced for the choice, so a confirmation of
     * the earlier one no longer stands.
     */
    public function chooseDestination(Request $request): RedirectResponse
    {
        $account = $this->businessAccountFor($request);

        abort_unless($this->eligibility->allowsChannel($account, SalesChannel::Wholesale), 403);

        $validated = $request->validate([
            'destination' => ['required', Rule::in(WholesaleDestination::valuesFor($account))],
        ]);

        $cart = $this->carts->find($this->person($request), $account);

        if ($cart !== null) {
            Cart::query()->whereKey($cart->id)->update([
                'destination' => $validated['destination'],
                'payment_method' => null,
                'confirmed_at' => null,
                'confirmed_fingerprint' => null,
                'confirmed_total' => null,
            ]);
        }

        return back();
    }

    public function removeCoupon(Request $request): RedirectResponse
    {
        $account = $this->businessAccountFor($request);
        $cart = $this->carts->find($this->person($request), $account);

        if ($cart !== null) {
            // Remove means no coupon, automatic ones included, until one is typed (D124).
            Cart::query()->whereKey($cart->id)->update(['coupon_code' => null, 'coupon_off' => true]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('wholesale.checkout.coupon_removed')]);

        return back();
    }

    /**
     * Use one of the Partner's saved addresses for this checkout.
     *
     * The Addresses tab is the one place an address is kept; choosing one sets
     * both the billing and the delivery address.
     */
    public function useAddress(Request $request, UseSavedAddressForCheckout $use): RedirectResponse
    {
        $account = $this->businessAccountFor($request);

        abort_unless($this->eligibility->allowsChannel($account, SalesChannel::Wholesale), 403);

        $validated = $request->validate([
            'address' => ['required', 'string', 'max:64'],
        ]);

        try {
            $use->handle($this->person($request), $account, $validated['address']);
        } catch (CheckoutRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('wholesale.checkout.address.saved_both')]);

        return back();
    }

    /**
     * The Partner's active saved addresses, and which one this checkout holds.
     *
     * @return array{rows: list<array<string, mixed>>, selected: string|null}
     */
    protected function addressBook(int $accountId, ?UserAddress $current, SharedAddressesForOwner $addresses, UseSavedAddressForCheckout $use): array
    {
        $rows = [];
        $selected = null;

        foreach ($addresses->forOwner(AddressOwnerType::BusinessAccount, $accountId) as $address) {
            /** @var SharedAddress $address */
            if ($address->status->value !== 'active') {
                continue;
            }

            $fields = $use->fieldsFor($address);

            if ($current !== null
                && $current->line_1 === $fields['line_1']
                && $current->postcode === $fields['postcode']
                && $current->contact_name === $fields['contact_name']) {
                $selected = $address->public_id;
            }

            $rows[] = $use->cardFor($address);
        }

        return ['rows' => $rows, 'selected' => $selected];
    }

    /**
     * Save the billing or shipping address (P4-7).
     *
     * Each form has its own error bag, so a mistake in one never shows against the
     * other. Shipping can copy the billing address as it stands.
     */
    public function updateAddress(Request $request, string $type, SaveCheckoutAddress $save): RedirectResponse
    {
        $account = $this->businessAccountFor($request);

        abort_unless($this->eligibility->allowsChannel($account, SalesChannel::Wholesale), 403);

        $addressType = AddressType::from($type);
        $person = $this->person($request);

        if ($addressType === AddressType::Shipping && $request->boolean('same_as_billing')) {
            $billing = UserAddress::query()->currentFor($person->id, AddressType::Billing)->first();

            if ($billing === null) {
                throw ValidationException::withMessages([
                    'same_as_billing' => __('wholesale.checkout.address.billing_first'),
                ])->errorBag($addressType->value);
            }

            $fields = $billing->toSnapshot();
        } else {
            $fields = $request->validateWithBag($addressType->value, [
                'contact_name' => ['required', 'string', 'max:255'],
                'contact_mobile' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9][0-9 -]{5,18}$/'],
                'line_1' => ['required', 'string', 'max:255'],
                'line_2' => ['nullable', 'string', 'max:255'],
                'area' => ['nullable', 'string', 'max:255'],
                'city' => ['required', 'string', 'max:255'],
                // The billing address is the one every gateway is sent: complete.
                'district' => $addressType === AddressType::Billing ? ['required', 'string', 'max:255'] : ['nullable', 'string', 'max:255'],
                'postcode' => $addressType === AddressType::Billing ? ['required', 'string', 'regex:/^\d{4}$/'] : ['nullable', 'string', 'max:16'],
            ], [
                'contact_mobile.regex' => __('wholesale.checkout.address.mobile_invalid'),
            ]);
        }

        $save->handle($person, $addressType, $fields);

        Inertia::flash('toast', ['type' => 'success', 'message' => __("wholesale.checkout.address.saved_{$addressType->value}")]);

        return back();
    }

    /**
     * Confirm the order summary with a payment method (P4-8).
     *
     * Only the method and the fingerprint of the summary on the page are read; a
     * total, discount or tax sent alongside is ignored.
     */
    public function confirm(Request $request, ConfirmCheckout $confirm): RedirectResponse
    {
        $account = $this->businessAccountFor($request);

        abort_unless($this->eligibility->allowsChannel($account, SalesChannel::Wholesale), 403);

        $validated = $request->validate([
            'payment_method' => ['required', 'string', 'max:32'],
            'fingerprint' => ['required', 'string', 'size:64'],
            'pay_part_from_wallet' => ['sometimes', 'boolean'],
            'wallet_part' => ['nullable', 'string', 'max:32'],
        ]);

        try {
            $confirm->handle(
                $this->person($request),
                $account,
                $validated['payment_method'],
                $validated['fingerprint'],
                (bool) ($validated['pay_part_from_wallet'] ?? false),
                $validated['wallet_part'] ?? null,
            );
        } catch (CheckoutRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('wholesale.checkout.confirmation.confirmed_toast')]);

        return back();
    }

    public function withdrawConfirmation(Request $request, ConfirmCheckout $confirm): RedirectResponse
    {
        $account = $this->businessAccountFor($request);

        $confirm->withdraw($this->person($request), $account);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('wholesale.checkout.confirmation.withdrawn_toast')]);

        return back();
    }

    /**
     * The confirmation on the cart, and whether it still stands: the summary
     * priced now has the fingerprint it was given, and its payment method can
     * still take the payment.
     *
     * @param  array<int, string>  $methods
     * @return array<string, mixed>|null
     */
    protected function confirmation(Cart $cart, string $fingerprint, array $methods, bool $walletCanPayPart = false): ?array
    {
        if ($cart->confirmed_at === null
            || $cart->payment_method === null
            || $cart->confirmed_total === null) {
            return null;
        }

        $stands = $cart->confirmed_fingerprint !== null
            && hash_equals($cart->confirmed_fingerprint, $fingerprint)
            && in_array($cart->payment_method, $methods, true)
            && (! $cart->pay_part_from_wallet || $walletCanPayPart);

        return [
            'status' => $stands ? 'confirmed' : 'stale',
            'payment_method' => [
                'name' => $cart->payment_method,
                'label' => $this->gatewayLabel($cart->payment_method),
            ],
            'pay_part_from_wallet' => $cart->pay_part_from_wallet,
            'confirmed_at' => $cart->confirmed_at->toIso8601String(),
            'total' => $cart->confirmed_total->jsonSerialize(),
        ];
    }

    protected function gatewayLabel(string $name): string
    {
        if (WalletPaymentMethod::is($name)) {
            return WalletPaymentMethod::label();
        }

        $label = config("payment.gateways.{$name}.label");

        return is_string($label) && $label !== '' ? $label : $name;
    }

    /**
     * @return array<string, mixed>
     */
    protected function line(CartLineQuote $line): array
    {
        $item = $line->item;
        $variant = $item->variant;

        return [
            'id' => $item->public_id,
            'name' => $item->product->name,
            'sku' => $variant !== null ? $variant->sku : $item->product->sku,
            'variant' => $variant?->values
                ->sortBy(fn (ProductAttributeValue $value) => $value->attribute->sort_order)
                ->pluck('value')
                ->implode(' / '),
            'quantity' => $item->quantity,
            'image' => $this->photo($item->product, $variant?->id),
            'unit_price' => $line->unitPrice?->jsonSerialize(),
            'line_total' => $line->lineTotal?->jsonSerialize(),
        ];
    }

    /**
     * The variation's own photo, else the product's first.
     */
    protected function photo(Product $product, ?int $variantId): ?string
    {
        $media = ($variantId === null ? null : $product->media->firstWhere('product_variant_id', $variantId))
            ?? $product->media->first();

        return $media instanceof ProductMedia ? app(ProductMediaStore::class)->url($media->path, $media->disk) : null;
    }

    protected function person(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
