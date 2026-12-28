<?php

namespace App\Domain\Order\Actions;

use App\Domain\Account\AccountTypeRules;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\PreparePaymentAttempt;
use App\Domain\Billing\Actions\RecordPaymentFromQuote;
use App\Domain\Billing\Actions\RecordPaymentLog;
use App\Domain\Billing\Actions\ResolvePayerAddress;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Exceptions\DeliveryChargeRefused;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentLog;
use App\Domain\Catalog\Models\ProductAttributeValue;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\PartnerLotWarehouseScope;
use App\Domain\Inventory\Queries\PartnerStockAvailability;
use App\Domain\Inventory\Queries\PartnerStockSingleWarehouse;
use App\Domain\Inventory\ReservationWindows;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Data\WebsiteCouponClaim;
use App\Domain\Order\Data\WebsiteOrderLine;
use App\Domain\Order\Data\WebsiteOrderPaymentQuote;
use App\Domain\Order\Data\WebsiteOrderQuote;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\PartnerMargin;
use App\Domain\Order\Queries\PriceWebsiteOrder;
use App\Domain\Order\WebsiteCheckoutRules;
use App\Domain\Package\Entitlements;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Risk\Actions\ProtectWebsiteOrder;
use App\Domain\Website\Actions\RecordWebsiteCustomer;
use App\Domain\Website\CheckoutVerification;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Domain\Website\Queries\ResolveWebsitePriceRule;
use App\Notifications\Account\OrderRefusedForWalletBalance;
use App\Support\Concurrency\DistributedLock;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Take an order a customer placed on a partner website (contract §6.1, §6.1.2,
 * §17.1, §17.3, P5-21, P5-23, D12).
 *
 * **Nothing the storefront sends is trusted but what it bought.** The ERP prices
 * the order itself and refuses a claim that differs by a single poisha; a
 * payment the storefront calls paid is refused outright, because Banij is
 * merchant of record and opens the payment itself (D12).
 *
 * Under a lock on the storefront's own reference, in one transaction:
 *
 *   1. the website's customer is found or recorded by their mobile number;
 *   2. one payment is recorded for the order, with a component per line, the
 *      delivery charge and the tax — and no invoice until it settles;
 *   3. the order is written with `source = website`, `payment_pending`, the
 *      customer and both addresses as they were, and every line snapshotted at
 *      the price it sold for;
 *   4. every line's stock is reserved for the website's owner, in product order,
 *      so two orders never take the same stock in opposite orders.
 *
 * Any refusal rolls back all of it. **The same order is never taken twice**: the
 * storefront's idempotency key and its own order reference are both unique in
 * the database, so a retry — or two requests at once — returns the order the
 * first one placed rather than a second one.
 */
class PlaceWebsiteOrder
{
    /**
     * How long before its stock is released the payment window closes: the same
     * margin a wholesale order leaves settlement (P4-9).
     */
    public const SETTLEMENT_MARGIN_SECONDS = PlaceWholesaleOrder::SETTLEMENT_MARGIN_SECONDS;

    public function __construct(
        protected PriceWebsiteOrder $pricing,
        protected WebsiteCheckoutRules $rules,
        protected SendCodConfirmationCode $confirmations,
        protected RecordWebsiteCustomer $customers,
        protected RecordPaymentFromQuote $payments,
        protected PartnerStockAvailability $stock,
        protected StockReservations $reservations,
        protected CheckoutVerification $verification,
        protected ConfirmCodOrder $codConfirmation,
        protected DatabaseManager $database,
        protected DistributedLock $lock,
        protected ReservationWindows $windows,
        protected WholesalePriceResolver $wholesalePrices,
        protected AccountTypeRules $accountTypes,
        protected ResolveWebsitePriceRule $priceRules,
        protected Entitlements $entitlements,
        protected ChooseWebsiteOrderGateway $gatewayChoice,
        protected RecordPaymentLog $paymentLogs,
        protected PartnerStockSingleWarehouse $singleWarehouse,
        protected PartnerLotWarehouseScope $lotScope,
        protected ProtectWebsiteOrder $protection,
        protected ResolvePayerAddress $payerAddress,
        protected FinishUnfinishedOrder $unfinished,
        protected FeatureRestrictions $restrictions,
        protected PartnerMargin $margin,
    ) {}

    /**
     * @return array{0: Order, 1: bool} the order, and whether this call placed it
     *
     * @throws WebsiteOrderRefused
     */
    public function handle(Website $website, WebsiteOrderSubmission $submission): array
    {
        /*
         * The checkout rules every storefront path shares — the advisory quote
         * asks the same ones (P2): the website takes orders (an outstanding KYC
         * re-verification answers exactly as a paused shop does, §7.4), and
         * what it may say about payment (D12). A coupon is checked when the
         * order is priced (D44).
         */
        $this->rules->assertAcceptingOrders($website, ! $submission->isManual);
        $this->rules->assertPaymentRequest(
            $website,
            $submission->paymentMethod,
            $submission->claimedPaymentStatus,
            $submission->returnUrl,
        );
        $this->assertCustomerAllowed($submission);

        try {
            return $this->lock->run(
                key: 'website-order:'.$website->id.':'.mb_strtolower($submission->reference),
                callback: fn () => $this->place($website, $submission),
                ttlSeconds: 30,
                waitSeconds: 10,
            );
        } catch (LockTimeout) {
            throw WebsiteOrderRefused::busy();
        }
    }

    /**
     * What staff stopped for this customer's number, on every website (D137):
     * new orders, or cash on delivery. A coupon is refused where it is priced.
     *
     * @throws WebsiteOrderRefused
     */
    protected function assertCustomerAllowed(WebsiteOrderSubmission $submission): void
    {
        $mobile = $submission->customer->mobile;

        if ($this->restrictions->restrictsCustomer($mobile, RestrictedFeature::OrderPlacement)) {
            throw WebsiteOrderRefused::customerRestricted();
        }

        if ($submission->isCashOnDelivery() && $this->restrictions->restrictsCustomer($mobile, RestrictedFeature::CashOnDelivery)) {
            throw WebsiteOrderRefused::codRestricted();
        }
    }

    /**
     * The order this website already has under that storefront reference.
     */
    public function existingFor(Website $website, string $reference): ?Order
    {
        /** @var Order|null $order */
        $order = Order::query()
            ->where('website_id', $website->id)
            ->where('storefront_order_reference', $reference)
            ->first();

        return $order;
    }

    /**
     * @return array{0: Order, 1: bool}
     *
     * @throws WebsiteOrderRefused
     */
    protected function place(Website $website, WebsiteOrderSubmission $submission): array
    {
        $key = $submission->orderKey($website->id);
        $existing = $this->existingFor($website, $submission->reference);

        if ($existing !== null) {
            // The same request again — its own order. A different request
            // reusing the reference is the duplicate the contract names.
            return $existing->idempotency_key === $key
                ? [$existing, false]
                : throw WebsiteOrderRefused::duplicate($existing);
        }

        /** @var Order|null $byKey */
        $byKey = Order::query()->where('idempotency_key', $key)->first();

        if ($byKey !== null) {
            throw WebsiteOrderRefused::keyReused();
        }

        try {
            // Fraud protection's word before anything is written (D47). A retry
            // of an order already taken was answered above and is never refused.
            return $this->protection->around($website, $submission, fn () => [$this->take($website, $submission, $key), true]);
        } catch (UniqueConstraintViolationException $exception) {
            // A racing submission of the same order won. Its order is the answer.
            $existing = $this->existingFor($website, $submission->reference);

            if ($existing === null) {
                throw $exception;
            }

            return $existing->idempotency_key === $key
                ? [$existing, false]
                : throw WebsiteOrderRefused::duplicate($existing);
        }
    }

    /**
     * Write the order, look at how risky it is, and ask its customer to confirm it.
     *
     * @throws WebsiteOrderRefused
     */
    protected function take(Website $website, WebsiteOrderSubmission $submission, string $key): Order
    {
        // Priced again inside the transaction that writes the order: the
        // products, the quantity, the delivery address's district and the
        // delivery rate in force (D37) are the ones the order is written
        // with, and a claim that no longer matches them is refused with the
        // fresh figures, never placed at a different amount.
        try {
            $order = $this->database->transaction(function () use ($website, $submission, $key) {
                $quote = $this->authoritativeQuote($website, $submission);

                return $this->write($website, $submission, $quote, $key);
            });
        } catch (WebsiteOrderRefused $refused) {
            if ($refused->isInsufficientPartnerBalance()) {
                $this->tellPartnerAboutBalance($website, $refused);
            }

            throw $refused;
        }

        // Looked at before it can be confirmed, so a risky one waits for a person.
        $this->protection->assess($order, $submission);

        // The customer is asked to confirm only once the order is real —
        // and only where the shop (or the platform) asks for a code at all.
        if ($submission->isCashOnDelivery() && ! $this->verification->requiredFor($website)) {
            $order = $this->codConfirmation->withoutCode($order)->refresh()->load(['items', 'payment']);
        } else {
            $this->askForConfirmation($order, $submission);
        }

        // Never a reason for a placed order to fail (D99).
        rescue(fn () => $this->unfinished->handle($order));

        return $order;
    }

    /**
     * The order priced from the ERP's own data, held to the claim it came with.
     *
     * The submission's figures are only compared, never used: the delivery
     * charge in particular comes from the address's district (D37), and an order
     * with no resolvable delivery location is refused rather than priced
     * without delivery.
     *
     * @throws WebsiteOrderRefused
     */
    protected function authoritativeQuote(Website $website, WebsiteOrderSubmission $submission): WebsiteOrderQuote
    {
        $quote = $this->pricing->quote(
            $website,
            $submission->items,
            null,
            $submission->sellerDiscount,
            $submission->deliveryLocation,
            WebsiteCouponClaim::from($submission->couponCode, $submission->paymentMethod, $submission->customer->mobile, lock: true),
            // Online: the gateway fee's terms frozen on it, and in the total when the customer covers it (D54).
            $submission->paymentMethod,
            // Taken by the Partner: the whole catalogue, not only what the website publishes (D144).
            wholeCatalogue: $submission->isManual,
        );

        if (! $quote->isDeliveryPriced()) {
            throw WebsiteOrderRefused::fromDeliveryCharge(DeliveryChargeRefused::addressUnresolved());
        }

        if (! $quote->matches($submission->claimedUnitPrices, $submission->claimedTotals) || ! $quote->total->isPositive()) {
            throw WebsiteOrderRefused::priceMismatch($quote->authoritative(), $submission->claimedTotals['grand_total']);
        }

        return $quote;
    }

    /**
     * @throws WebsiteOrderRefused
     */
    protected function write(Website $website, WebsiteOrderSubmission $submission, WebsiteOrderQuote $quote, string $key): Order
    {
        $account = $website->businessAccount;
        $customer = $this->customers->findOrRecord($website, $submission->customer);

        // What this shop may take on delivery, against what this order comes to.
        if ($submission->isCashOnDelivery()) {
            $this->rules->assertWithinCodLimit($website, $quote->total);
        }

        $payment = $this->payments->handle(
            account: $account,
            quote: WebsiteOrderPaymentQuote::fromQuote($quote),
            purpose: PaymentPurpose::WebsiteOrder,
            idempotencyKey: 'website-payment:'.Str::after($key, 'website-order:'),
        );

        if (! $payment->amount->equals($quote->total)) {
            throw new LogicException('A website order payment must come to the order total.');
        }

        $order = $this->createOrder($website, $customer, $submission, $quote, $payment, $key);

        $payment->payable()->associate($order);

        // The order is the use: cancelling it gives the use back (D44).
        $quote->coupon?->uses()->create(['order_id' => $order->id, 'website_customer_id' => $customer->id]);

        // Banij's pricing rules: on every line of a Non-Conditional account, as
        // always, and on a Conditional account's lines filled from central stock
        // (Banij's goods), once placement knows which those are. What a
        // Conditional account bought, it prices freely.
        if ($account->isNonConditional()) {
            $this->assertPricedWithinRules($account, $quote);
        }

        $reservations = $this->reserve($order, $website, $quote, $submission->reservationKind());

        if (! $account->isNonConditional()) {
            $this->assertPricedWithinRules($account, $quote, $reservations);
        }

        // What Banij supplies never sells under its wholesale price on an order
        // the Partner takes: asked again now that the stock is held, whatever
        // the form was told while more of it was the Partner's own (D144).
        $below = $submission->isManual ? $this->margin->lineBelowWholesale($website, $quote, $reservations) : null;

        if ($below !== null) {
            throw WebsiteOrderRefused::priceBelowWholesale($below->sku, $below->product->name);
        }

        // The one difference between the account types: a Conditional account's
        // wallet must cover the wholesale price and delivery before a cash-on-
        // delivery order is taken. Refused here, inside the transaction, nothing
        // is kept. (An online order is checked once its gateway is known.)
        if ($submission->isCashOnDelivery()) {
            $this->accountTypes->assertCanTakeOrder($account, $quote, $reservations);
        }

        $this->writeLines($order, $quote, $reservations);

        /*
         * A cash-on-delivery payment names no gateway: the money is collected
         * on delivery and settled through §28, which is a later phase. It is
         * recorded all the same, so the order has the one payment every order
         * has and §28 has something to settle against.
         */
        if ($submission->isCashOnDelivery()) {
            $payment->forceFill(['expires_at' => $this->paymentDeadline($reservations, $submission->reservationKind())])->save();
        } else {
            /*
             * Whose gateway the customer pays, decided once, here, before any
             * gateway is contacted (D36). For a Partner's own gateway the
             * receivable snapshot has already been written by the time this
             * returns, so the payment is never stamped Partner-owned without it —
             * and whose gateway it is, with the exact configuration version, is
             * frozen on the payment now and never inferred later.
             */
            $choice = $this->gatewayChoice->handle($website, $order, $quote, $reservations, $submission->gateway);

            // Paid to Banij's gateway: Banij receives the whole amount, so no
            // wallet cover is asked. Paid to the partner's own: it is.
            $this->accountTypes->assertCanTakeOrder($account, $quote, $reservations, $choice->ownership);

            // A gateway that needs the payer's full postal address (EPS) gets the
            // customer's own or none: refused now, with what is missing, rather
            // than failing once the customer is sent to pay.
            if (PreparePaymentAttempt::needsPayerAddress($choice->gateway) && $this->payerAddress->handle(null, $order) === null) {
                throw WebsiteOrderRefused::payerAddressIncomplete($this->payerAddress->missing(null, $order));
            }

            $payment->forceFill([
                'gateway' => $choice->gateway,
                'gateway_mode' => $choice->mode,
                'gateway_ownership' => $choice->ownership,
                'funds_destination' => $choice->ownership->value,
                'website_id' => $website->id,
                'partner_gateway_configuration_version_id' => $choice->versionId,
                'expires_at' => $submission->paymentWindowMinutes === null
                    ? $this->paymentDeadline($reservations, $submission->reservationKind())
                    : $this->chosenPaymentDeadline($reservations, $submission->paymentWindowMinutes),
            ])->save();

            if ($choice->fallbackReason !== null) {
                // Why a Storefront that has its own gateway used Banij's. A
                // name from a fixed list and the provider's name: nothing else.
                $this->paymentLogs->handle(
                    gateway: $choice->gateway,
                    direction: PaymentLog::OUTBOUND,
                    event: 'partner_gateway_not_used',
                    payment: $payment,
                    outcome: $choice->fallbackReason->value,
                    context: ['reason' => $choice->fallbackReason->value, 'partner_provider' => $choice->partnerProvider],
                );
            }
        }

        $order->recordPlacement(
            new StatusChange(
                reason: 'Placed on '.$website->name.' ('.$submission->reference.').',
                publicNote: $submission->isCashOnDelivery()
                    ? 'orders.notes.cod_placed'
                    : 'orders.notes.placed_on_website',
            ),
            OrderStatusChangeSource::Storefront,
        );

        $this->customers->noteOrder($customer, $order->placed_at);

        // Read back what the database holds: the columns it fills in itself —
        // fulfilment, courier and delivery status — are part of the order the
        // caller is handed.
        return $order->refresh()->load(['items', 'payment']);
    }

    protected function createOrder(
        Website $website,
        WebsiteCustomer $customer,
        WebsiteOrderSubmission $submission,
        WebsiteOrderQuote $quote,
        Payment $payment,
        string $key,
    ): Order {
        $note = $submission->customerNote === null ? null : trim($submission->customerNote);

        return Order::create([
            'source' => OrderSource::Website,
            /*
             * A cash-on-delivery order waits for its customer to confirm it
             * with the code they are sent; an online one waits for the money
             * (§18.2, contract §6.1.2).
             */
            'status' => $submission->isCashOnDelivery()
                ? OrderStatus::CustomerVerificationPending
                : OrderStatus::PaymentPending,
            'business_account_id' => $website->business_account_id,
            // The account's type as it is now, frozen with the order: how a sale
            // settles is decided by what the account was when it was placed,
            // never by what it is when someone looks later.
            'account_type' => $website->businessAccount->account_type,
            'website_id' => $website->id,
            'website_customer_id' => $customer->id,
            'storefront_order_reference' => $submission->reference,
            'storefront_return_url' => $submission->returnUrl,
            'placed_manually' => $submission->isManual,
            'payment_id' => $payment->id,
            'idempotency_key' => $key,
            'customer' => $submission->customer->toSnapshot($customer->public_id),
            'billing_address' => $submission->billingAddress,
            'shipping_address' => $submission->shippingAddress,
            'currency_code' => $quote->currency->value,
            'subtotal' => $quote->subtotal,
            'discount' => $quote->discount,
            'coupon_code' => $quote->coupon?->code,
            'delivery' => $quote->delivery,
            // How the delivery charge was arrived at, frozen (D37): a later
            // change to a rate never reaches an order already placed.
            'delivery_area' => $quote->deliveryCharge?->area->value,
            'delivery_district_id' => $quote->deliveryCharge?->district->id,
            'delivery_fee_rule_id' => $quote->deliveryCharge?->rule->id,
            'delivery_breakdown' => $quote->deliveryCharge?->breakdown(),
            'delivery_tax' => $quote->deliveryTax->tax,
            'delivery_tax_mode' => $quote->deliveryTax->mode->value,
            'tax' => $quote->tax->addedTotal(),
            'tax_included' => $quote->tax->includedTotal(),
            'cod_fee' => Money::zero($quote->currency),
            // The payment gateway fee's terms, frozen now (D54): what the
            // customer paid for it (zero unless they cover it), its rate and
            // who covers it. Null on cash on delivery.
            'payment_fee' => $quote->paymentFee ?? Money::zero($quote->currency),
            'payment_fee_percent' => $quote->paymentFeePercent,
            'payment_fee_payer' => $quote->paymentFeePayer,
            'total' => $quote->total,
            'customer_note' => $note === '' ? null : $note,
            'placed_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * A Non-Conditional store's selling price must still be one the platform's
     * pricing rules allow: a price below the minimum, above the maximum or the
     * margin ceiling is refused here whatever it was when the product was
     * listed, because a partner's profit is measured from it.
     *
     * The platform's own suggested price is always acceptable.
     *
     * @throws WebsiteOrderRefused
     */
    /**
     * @param  array<int, StockReservation>|null  $centralOnly  when given, only lines these reservations filled from central stock are checked
     */
    protected function assertPricedWithinRules(BusinessAccount $account, WebsiteOrderQuote $quote, ?array $centralOnly = null): void
    {
        $package = $this->entitlements->activePackage($account)?->package;

        foreach ($quote->lines as $position => $line) {
            if ($centralOnly !== null && ($centralOnly[$position] ?? null)?->isPartnerSourced() !== false) {
                continue;
            }

            $terms = $this->priceRules->for($line->product, $package);

            if ($terms->suggested?->equals($line->unitPrice) === true) {
                continue;
            }

            if ($terms->refusalFor($line->unitPrice) !== null) {
                throw WebsiteOrderRefused::priceOutsideRules($line->sku);
            }

            // A discount may not take what the customer pays for the line under
            // the platform's minimum selling price for it.
            if ($line->discount->isPositive()
                && $terms->minimum !== null
                && $line->subtotal->minus($line->discount)->lessThan($terms->minimum->multipliedBy($line->quantity))) {
                throw WebsiteOrderRefused::priceOutsideRules($line->sku);
            }
        }
    }

    /**
     * The suggested selling price of a line, times its quantity, as the
     * platform keeps it from a Non-Conditional sale — null when the product has
     * none, in which case the line settles on its product cost as it always did.
     */
    protected function platformRetainedFor(Order $order, WebsiteOrderLine $line): ?Money
    {
        $package = $this->entitlements->activePackage($order->businessAccount)?->package;
        $suggested = $this->priceRules->for($line->product, $package)->suggested;

        return $suggested?->isPositive() === true ? $suggested->multipliedBy($line->quantity) : null;
    }

    /**
     * The platform's suggested selling price for one unit of a line, frozen with
     * it — null when the product has none (D35: what a damaged unit is worth at most).
     */
    protected function suggestedUnitPriceFor(Order $order, WebsiteOrderLine $line): ?Money
    {
        $package = $this->entitlements->activePackage($order->businessAccount)?->package;
        $suggested = $this->priceRules->for($line->product, $package)->suggested;

        return $suggested?->isPositive() === true ? $suggested : null;
    }

    /**
     * Hold every line's stock for the website's owner, in product order — from
     * the units that owner bought (D34). Supplier offers are never drawn on for a
     * storefront order, and a line the owner has too few of refuses the order:
     * stock always blocks here. The one exception is a Non-Conditional account,
     * which sells without having bought: a line it owns too few of is filled
     * from central stock instead.
     *
     * @return array<int, StockReservation> keyed by the line's position
     *
     * @throws WebsiteOrderRefused
     */
    protected function reserve(Order $order, Website $website, WebsiteOrderQuote $quote, ReservationKind $kind): array
    {
        $lines = $quote->lines;
        $positions = array_keys($lines);

        usort($positions, fn (int $a, int $b) => [
            $lines[$a]->product->id, $lines[$a]->variant->id ?? 0,
        ] <=> [
            $lines[$b]->product->id, $lines[$b]->variant->id ?? 0,
        ]);

        // One parcel leaves from one Banij warehouse: the one whose proven
        // Partner lots cover every line is chosen first, and the holds draw only
        // from it. None covers them all -- the order is still taken, and waits
        // for staff before any courier is booked.
        $warehouse = $this->singleWarehouse->for($website->businessAccount, array_map(fn (int $position) => [
            'product_id' => $lines[$position]->product->id,
            'product_variant_id' => $lines[$position]->variant?->id,
            'quantity' => $lines[$position]->quantity,
        ], $positions));

        return $this->lotScope->within($warehouse, fn () => $this->reserveLines($order, $website, $lines, $positions, $kind));
    }

    /**
     * @param  array<int, mixed>  $lines
     * @param  list<int>  $positions
     * @return array<int, StockReservation>
     *
     * @throws WebsiteOrderRefused
     */
    protected function reserveLines(Order $order, Website $website, array $lines, array $positions, ReservationKind $kind): array
    {
        $reservations = [];

        foreach ($positions as $position) {
            $line = $lines[$position];

            $reference = $order->reference.'-L'.($position + 1);

            try {
                try {
                    $reservations[$position] = $this->reservations->reserveFromPartner(
                        $website->businessAccount,
                        $line->product,
                        $line->variant,
                        $line->quantity,
                        $kind,
                        $reference,
                    );
                } catch (InventoryRefused) {
                    // Where the account's own units run out, the line is filled
                    // from central stock, and Banij recovers its cost from the
                    // sale's proceeds — for every account type.
                    $reservations[$position] = $this->reservations->reserve(
                        $line->product,
                        $line->variant,
                        $line->quantity,
                        $kind,
                        $reference,
                        $website->businessAccount,
                    );
                }
            } catch (InventoryRefused) {
                throw WebsiteOrderRefused::insufficientStock($line->sku, $line->quantity, $this->available($line, $website));
            } catch (LockTimeout) {
                throw WebsiteOrderRefused::busy();
            }
        }

        return $reservations;
    }

    /**
     * What is left of a SKU for this website's owner — availability only, as the
     * inventory endpoint reports it.
     */
    protected function available(WebsiteOrderLine $line, Website $website): int
    {
        $availability = $this->stock->forSkus([$line->sku], $website->businessAccount);

        return (int) ($availability[$line->sku]['quantity'] ?? 0);
    }

    /**
     * The shopper was told only that the shop cannot take the order; the
     * partner is told why, at most once an hour, so a sale lost to a low
     * wallet balance never goes unnoticed.
     */
    protected function tellPartnerAboutBalance(Website $website, WebsiteOrderRefused $refused): void
    {
        $account = $website->businessAccount;

        if (! Cache::add('conditional-balance-refusal:'.$account->id, true, now()->addHour())) {
            return;
        }

        $currency = Currency::from((string) ($refused->internal['required']['currency'] ?? 'BDT'));

        $account->owner?->notify(new OrderRefusedForWalletBalance(
            Money::fromDecimal((string) ($refused->internal['required']['amount'] ?? '0'), $currency),
            Money::fromDecimal((string) ($refused->internal['available']['amount'] ?? '0'), $currency),
        ));
    }

    /**
     * Snapshot every line as it sold: what, how many, at what price, its tax at
     * the rate in force, the website selection it came from, and the stock held.
     *
     * A Non-Conditional account's line filled from central stock also snapshots
     * what Banij is owed for it: the wholesale price that account would have
     * paid, at this quantity.
     *
     * @param  array<int, StockReservation>  $reservations
     * @return Collection<int, OrderItem>
     */
    protected function writeLines(Order $order, WebsiteOrderQuote $quote, array $reservations): Collection
    {
        $items = collect();

        foreach ($quote->lines as $position => $line) {
            $taxed = ! $line->tax->isZero();
            $fromCentral = ! $reservations[$position]->isPartnerSourced();

            $items->push($order->items()->create([
                'line_number' => $position + 1,
                'product_id' => $line->product->id,
                'product_variant_id' => $line->variant?->id,
                'website_product_id' => $line->selection?->id,
                'sku' => $line->sku,
                'product_name' => Str::limit($line->product->name, 157),
                'variant_label' => $line->variant?->values
                    ->sortBy(fn (ProductAttributeValue $value) => $value->attribute->sort_order)
                    ->pluck('value')
                    ->implode(' / '),
                'quantity' => $line->quantity,
                'currency_code' => $line->subtotal->currency->value,
                'unit_price' => $line->unitPrice,
                'line_subtotal' => $line->subtotal,
                'discount' => $line->discount,
                'tax' => $line->addedTax(),
                'tax_included' => $line->includedTax(),
                'line_total' => $line->total(),
                // The calculated wholesale price, frozen now (D40, wholesale-snapshot-v2):
                // what the Partner's profit is measured from, never the base cost.
                'calculated_wholesale_unit_price' => $fromCentral
                    ? $this->wholesalePrices->calculatedUnitPrice($line->product, $line->variant, $line->quantity)
                    : null,
                'product_cost' => $fromCentral
                    ? $this->wholesalePrices->calculatedUnitPrice($line->product, $line->variant, $line->quantity)->multipliedBy($line->quantity)
                    : null,

                // What the platform keeps, frozen now: the partner's profit is
                // measured from this and never from the product's base cost.
                'platform_retained_amount' => $fromCentral ? $this->platformRetainedFor($order, $line) : null,

                // What a damaged unit of this line is worth at most (D35): frozen
                // for every storefront line, whoever supplied it.
                'suggested_unit_price' => $this->suggestedUnitPriceFor($order, $line),
                'tax_code' => $taxed ? $line->tax->code : null,
                'tax_rate_basis_points' => $taxed ? $line->tax->rateBasisPoints : null,
                'tax_mode' => $taxed ? $line->tax->mode->value : null,
                'stock_reservation_id' => $reservations[$position]->id,
            ]));
        }

        return $items;
    }

    /**
     * The payment window: closed a margin before the first reservation runs out.
     *
     * With no stock held at all, the window is the reservation window for the
     * order's kind.
     *
     * @param  array<int, StockReservation>  $reservations
     */
    protected function paymentDeadline(array $reservations, ReservationKind $kind): CarbonImmutable
    {
        $first = null;

        foreach ($reservations as $reservation) {
            if ($first === null || $reservation->expires_at->lessThan($first)) {
                $first = $reservation->expires_at;
            }
        }

        $first ??= $this->windows->expiryFor($kind);

        return $first->subSeconds(self::SETTLEMENT_MARGIN_SECONDS);
    }

    /**
     * The payment window the Partner chose for an order they took (D68): the
     * stock is held at least that long, and the payment closes the same margin
     * before it. Never outside the online reservation bounds.
     *
     * @param  array<int, StockReservation>  $reservations
     *
     * @throws WebsiteOrderRefused when a hold ended before it could be lengthened
     */
    protected function chosenPaymentDeadline(array $reservations, int $minutes): CarbonImmutable
    {
        $minutes = max(ReservationWindows::MINIMUM_ONLINE_MINUTES, min(ReservationWindows::MAXIMUM_ONLINE_MINUTES, $minutes));
        $until = CarbonImmutable::now()->addMinutes($minutes);

        foreach ($reservations as $reservation) {
            if (! $this->reservations->extend($reservation, $until)) {
                throw WebsiteOrderRefused::busy();
            }
        }

        return $until->subSeconds(self::SETTLEMENT_MARGIN_SECONDS);
    }

    /**
     * Send a cash-on-delivery customer the code that confirms their order.
     *
     * Never allowed to fail an order that has been taken: the stock is held and
     * the window is open, and the storefront can ask for another code.
     */
    protected function askForConfirmation(Order $order, WebsiteOrderSubmission $submission): void
    {
        if (! $submission->isCashOnDelivery()) {
            return;
        }

        try {
            $this->confirmations->handle($order);
        } catch (Throwable) {
            // A provider having a bad afternoon is not a reason to lose an order.
        }
    }
}
