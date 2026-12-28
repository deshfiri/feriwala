<?php

namespace App\Domain\Order\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\AddressStatus;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Billing\Actions\RecordPaymentFromQuote;
use App\Domain\Billing\Data\QuoteLine;
use App\Domain\Billing\DeliveryWeightSettings;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Exceptions\DeliveryChargeRefused;
use App\Domain\Billing\OrderDeliveryCharges;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductAttributeValue;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\ReservationWindows;
use App\Domain\Inventory\StockReservations;
use App\Domain\Kyc\KycRestrictions;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Enums\WholesalePaymentModel;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Tax\Data\TaxBreakdown;
use App\Domain\Tax\Enums\TaxScope;
use App\Domain\Tax\TaxEngine;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wholesale\Actions\UseSavedAddressForCheckout;
use App\Domain\Wholesale\Data\WholesalePaymentQuote;
use App\Integrations\Payment\Gateways\GatewayCredentials;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Models\User;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * "Send my stock to me" (My Products release C2; Project Owner, 2026-12-14:
 * "when product is stored in the Banij warehouse … he can just pay the
 * delivery charge along with any kind of charges applicable").
 *
 * A wholesale order that ships units of the Partner's own stock at Banij
 * Warehouse to one of their saved addresses, through the regular wholesale
 * payment, fulfilment and courier steps:
 *
 *   - the units are held from their own stock at once, so a storefront cannot
 *     sell them meanwhile; any quantity up to what is available;
 *   - the lines cost nothing — the units are already theirs — and the order is
 *     paid for its delivery charge only: the normal charge for the address's
 *     area and the parcel's weight, with its tax, worked out here and never
 *     taken from the browser; online or from the wallet;
 *   - the order is marked `ships_partner_stock`, locked, so every later step
 *     knows these are the Partner's own units: committed at dispatch, out of
 *     their stock when delivered, back when a parcel comes back.
 *
 * Idempotent on the caller's key: the same request again is answered with the
 * order it placed.
 */
class PlacePartnerStockDelivery
{
    /** Kept back from the hold's expiry, as for every wholesale order. */
    private const SETTLEMENT_MARGIN_SECONDS = 60;

    public function __construct(
        protected DatabaseManager $database,
        protected StockReservations $reservations,
        protected ReservationWindows $windows,
        protected RecordPaymentFromQuote $payments,
        protected PaymentGatewayManager $gateways,
        protected KycRestrictions $kycRestrictions,
        protected OrderDeliveryCharges $deliveryCharges,
        protected DeliveryWeightSettings $weights,
        protected TaxEngine $tax,
        protected UseSavedAddressForCheckout $addresses,
    ) {}

    /**
     * What sending these units to that address costs, as the order would be
     * charged.
     *
     * @param  list<array{product: string, variant: string|null, quantity: int}>  $lines
     * @return array{lines: list<array{product: Product, variant: ProductVariant|null, item: PartnerStockItem, quantity: int}>, address: SharedAddress, delivery: Money, tax: Money, tax_included: Money, total: Money, quote: WholesalePaymentQuote}
     *
     * @throws OrderRefused
     */
    public function quote(BusinessAccount $account, array $lines, string $addressPublicId): array
    {
        $resolved = $this->resolveLines($account, $lines);
        $address = $this->address($account, $addressPublicId);
        $currency = Currency::base();

        if ($address->area === null) {
            throw new OrderRefused(__('my_products.send.refused.address_area'), 'address');
        }

        try {
            $delivery = $this->deliveryCharges->forLocation($address->area, $currency, CarbonImmutable::now(), $this->weightOf($resolved))->amount;
        } catch (DeliveryChargeRefused) {
            throw new OrderRefused(__('my_products.send.refused.no_delivery_charge'), 'address');
        }

        if (! $delivery->isPositive()) {
            throw OrderRefused::nothingToPay();
        }

        $deliveryTax = $this->tax->charge(
            amount: $delivery,
            account: $account,
            scope: TaxScope::Fee,
            scopeValue: FeeType::WholesaleDelivery->value,
        );
        $breakdown = TaxBreakdown::of([$deliveryTax], $currency);

        $quoteLines = [new QuoteLine(AllocationType::DeliveryCharge, $delivery, __('my_products.send.payment_line'))];

        if ($breakdown->addedTotal()->isPositive()) {
            $quoteLines[] = new QuoteLine(AllocationType::Tax, $breakdown->addedTotal());
        }

        $paymentQuote = new WholesalePaymentQuote($quoteLines, $currency, $breakdown);

        return [
            'lines' => $resolved,
            'address' => $address,
            'delivery' => $delivery,
            'tax' => $breakdown->addedTotal(),
            'tax_included' => $breakdown->includedTotal(),
            'total' => $paymentQuote->total(),
            'quote' => $paymentQuote,
        ];
    }

    /**
     * @param  list<array{product: string, variant: string|null, quantity: int}>  $lines
     *
     * @throws OrderRefused
     */
    public function handle(User $user, BusinessAccount $account, array $lines, string $addressPublicId, string $paymentMethod, string $requestKey): Order
    {
        if ($this->kycRestrictions->blocksNewOrders($account)) {
            throw OrderRefused::kycReverificationOutstanding($this->kycRestrictions->refusalReason($account));
        }

        $key = 'partner-stock-delivery:'.$account->id.':'.$requestKey;

        if (($existing = $this->placed($key)) !== null) {
            return $existing;
        }

        try {
            return $this->database->transaction(fn () => $this->place($user, $account, $lines, $addressPublicId, $paymentMethod, $key));
        } catch (UniqueConstraintViolationException $exception) {
            // The same request raced in and won: its order is the answer.
            return $this->placed($key) ?? throw $exception;
        }
    }

    /**
     * The order this request already placed, if it did — read afresh each time.
     *
     * @phpstan-impure
     */
    protected function placed(string $key): ?Order
    {
        return Order::query()->where('idempotency_key', $key)->first();
    }

    /**
     * @param  list<array{product: string, variant: string|null, quantity: int}>  $lines
     *
     * @throws OrderRefused
     */
    protected function place(User $user, BusinessAccount $account, array $lines, string $addressPublicId, string $paymentMethod, string $key): Order
    {
        $priced = $this->quote($account, $lines, $addressPublicId);
        $total = $priced['total'];
        $payWithWallet = WalletPaymentMethod::is($paymentMethod);

        if (! $payWithWallet && ! in_array($paymentMethod, $this->gateways->availableFor($total->currency), true)) {
            throw OrderRefused::paymentMethodUnavailable();
        }

        if ($payWithWallet && ! WalletPaymentMethod::canCover($account, $total)) {
            throw OrderRefused::walletInsufficient();
        }

        $payment = $this->payments->handle(
            account: $account,
            quote: $priced['quote'],
            purpose: PaymentPurpose::WholesaleOrder,
            idempotencyKey: 'partner-stock-delivery-payment:'.Str::after($key, 'partner-stock-delivery:'),
        );

        $snapshot = [...$this->addresses->fieldsFor($priced['address']), 'country' => 'BD'];
        $zero = Money::zero($total->currency);

        $order = Order::create([
            'source' => OrderSource::ErpWholesale,
            'status' => OrderStatus::PaymentPending,
            'business_account_id' => $account->id,
            'account_type' => $account->account_type,
            'wholesale_payment_model' => WholesalePaymentModel::Full,
            'wholesale_destination' => WholesaleDestination::Address,
            'ships_partner_stock' => true,
            'placed_by' => $user->id,
            'payment_id' => $payment->id,
            'idempotency_key' => $key,
            'customer' => [
                'business_name' => $account->name,
                'contact_name' => $user->name,
                'email' => $user->email,
                'mobile' => $user->mobile,
            ],
            'billing_address' => $snapshot,
            'shipping_address' => $snapshot,
            'currency_code' => $total->currency->value,
            'subtotal' => $zero,
            'discount' => $zero,
            'delivery' => $priced['delivery'],
            'tax' => $priced['tax'],
            'tax_included' => $priced['tax_included'],
            'cod_fee' => $zero,
            // Nothing is bought here, so there is no Platform fee on it (D140).
            'platform_fee' => $zero,
            'total' => $total,
            'placed_at' => CarbonImmutable::now(),
        ]);

        $payment->payable()->associate($order);

        $reservations = [];

        foreach ($priced['lines'] as $position => $line) {
            try {
                // Held from the Partner's own units at once, never from Banij's.
                $reservation = $this->reservations->reserveFromPartner(
                    $account,
                    $line['product'],
                    $line['variant'],
                    $line['quantity'],
                    ReservationKind::OnlinePayment,
                    $order->reference.'-L'.($position + 1),
                );
            } catch (InventoryRefused) {
                throw new OrderRefused(__('my_products.send.refused.not_enough', ['code' => $line['variant']->sku ?? $line['product']->sku]), 'lines');
            } catch (LockTimeout) {
                throw new OrderRefused(__('orders.refused.busy'), 'lines');
            }

            $reservations[] = $reservation;

            $order->items()->create([
                'line_number' => $position + 1,
                'product_id' => $line['product']->id,
                'product_variant_id' => $line['variant']?->id,
                'sku' => $line['variant']->sku ?? $line['product']->sku,
                'product_name' => Str::limit($line['product']->name, 157),
                'variant_label' => $line['variant']?->values
                    ->sortBy(fn (ProductAttributeValue $value) => $value->attribute->sort_order)
                    ->pluck('value')
                    ->implode(' / '),
                'quantity' => $line['quantity'],
                'currency_code' => $total->currency->value,
                // The Partner's own units: nothing to pay for them again.
                'unit_price' => $zero,
                'line_subtotal' => $zero,
                'discount' => $zero,
                'tax' => $zero,
                'tax_included' => $zero,
                'line_total' => $zero,
                'stock_reservation_id' => $reservation->id,
            ]);
        }

        $payment->forceFill([
            'gateway' => $paymentMethod,
            'gateway_mode' => $payWithWallet
                ? null
                : ($this->gateways->driver($paymentMethod)->isSandbox() ? GatewayCredentials::SANDBOX : GatewayCredentials::LIVE),
            'expires_at' => $this->paymentDeadline($reservations),
        ])->save();

        $order->recordPlacement(
            new StatusChange(actorId: $user->id, reason: 'Asked to send their own stock from My Products.', publicNote: 'orders.notes.sent_from_my_products'),
            OrderStatusChangeSource::Checkout,
        );

        return $order->load(['items', 'payment']);
    }

    /**
     * The lines asked for, against the Partner's own stock rows: each product
     * once per variation, a whole positive quantity, no more than is available
     * now (the hold re-checks under its lock).
     *
     * @param  list<array{product: string, variant: string|null, quantity: int}>  $lines
     * @return list<array{product: Product, variant: ProductVariant|null, item: PartnerStockItem, quantity: int}>
     *
     * @throws OrderRefused
     */
    protected function resolveLines(BusinessAccount $account, array $lines): array
    {
        $resolved = [];
        $seen = [];

        foreach ($lines as $line) {
            if ($line['quantity'] < 1) {
                continue;
            }

            $product = Product::withTrashed()->where('slug', $line['product'])->first();
            $variant = $product !== null && $line['variant'] !== null
                ? ProductVariant::query()->where('product_id', $product->id)->where('sku', $line['variant'])->first()
                : null;

            $item = $product === null || ($line['variant'] !== null && $variant === null)
                ? null
                : PartnerStockItem::query()
                    ->where('business_account_id', $account->id)
                    ->where('product_id', $product->id)
                    ->where('product_variant_id', $variant?->id)
                    ->first();

            if ($product === null || $item === null) {
                throw new OrderRefused(__('my_products.send.refused.not_yours'), 'lines');
            }

            $code = $variant->sku ?? $product->sku;

            if (isset($seen[$code])) {
                throw new OrderRefused(__('my_products.send.refused.duplicate', ['code' => $code]), 'lines');
            }

            if ($line['quantity'] > $item->available) {
                throw new OrderRefused(__('my_products.send.refused.not_enough', ['code' => $code]), 'lines');
            }

            $seen[$code] = true;
            $resolved[] = ['product' => $product, 'variant' => $variant, 'item' => $item, 'quantity' => $line['quantity']];
        }

        if ($resolved === []) {
            throw new OrderRefused(__('my_products.send.refused.nothing'), 'lines');
        }

        return $resolved;
    }

    /**
     * One of the account's own active saved addresses.
     *
     * @throws OrderRefused
     */
    protected function address(BusinessAccount $account, string $publicId): SharedAddress
    {
        /** @var SharedAddress|null $address */
        $address = SharedAddress::query()
            ->where('public_id', $publicId)
            ->where('owner_type', AddressOwnerType::BusinessAccount->value)
            ->where('owner_id', $account->id)
            ->where('status', AddressStatus::Active->value)
            ->with('area')
            ->first();

        return $address ?? throw new OrderRefused(__('my_products.send.refused.address'), 'address');
    }

    /**
     * What the parcel weighs: each unit's own weight, or the default.
     *
     * @param  list<array{product: Product, variant: ProductVariant|null, item: PartnerStockItem, quantity: int}>  $lines
     */
    protected function weightOf(array $lines): int
    {
        $grams = 0;

        foreach ($lines as $line) {
            $each = ($line['variant'] ?? $line['product'])->logistics()->unitWeightGrams() ?? $this->weights->defaultItemGrams();
            $grams += $line['quantity'] * max(0, $each);
        }

        return $grams;
    }

    /**
     * The payment must settle before the earliest hold lapses.
     *
     * @param  list<StockReservation>  $reservations
     */
    protected function paymentDeadline(array $reservations): CarbonImmutable
    {
        $first = null;

        foreach ($reservations as $reservation) {
            if ($first === null || $reservation->expires_at->lessThan($first)) {
                $first = $reservation->expires_at;
            }
        }

        $first ??= $this->windows->expiryFor(ReservationKind::OnlinePayment);

        return $first->subSeconds(self::SETTLEMENT_MARGIN_SECONDS);
    }
}
