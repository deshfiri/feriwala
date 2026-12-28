<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Order\Data\WebsiteCouponClaim;
use App\Domain\Order\Data\WebsiteOrderQuote;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\ManualSalesChannel;
use App\Domain\Order\Models\Order;
use App\Domain\Order\PartnerMargin;
use App\Domain\Order\Queries\PriceWebsiteOrder;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Models\Website;
use App\Models\User;
use App\Support\Localization\MobileNumber;
use App\Support\Money\Money;
use Illuminate\Support\Str;

/**
 * A Partner takes an order for one of their own customers — by phone, in a
 * shop, in a chat — and puts it on their storefront's books, or their business's
 * own when they have no storefront ({@see ManualSalesChannel}).
 *
 * It is the storefront's own intake, not a second one: the order is priced by
 * the ERP from its own selling prices ({@see PriceWebsiteOrder}), the
 * figures the Partner saw are the figures it is held to, and it goes through
 * {@see PlaceWebsiteOrder} — the same checks, the same stock hold, the same
 * payment record.
 *
 * Cash on delivery, or online (D68): the customer pays Banij's gateway (or
 * the Partner's own, where D36 allows it) from a payment link sent to their
 * phone and email — in their own browser, never at the Partner's screen —
 * within the time the Partner chose, or the order is cancelled and its stock
 * released ({@see ExpireUnpaidOrders}). Banij stays merchant of record.
 *
 * Nothing here chooses a price. The Partner names what and how many: any
 * product they are eligible to sell, whether or not a storefront publishes it,
 * and without a storefront the order is the business's own (D144). Taking such
 * an order never selects or publishes anything on a storefront.
 */
class PlaceOrderOnBehalf
{
    public function __construct(
        protected PlaceWebsiteOrder $orders,
        protected PriceWebsiteOrder $pricing,
        protected MobileNumber $mobiles,
        protected RecordAuditLog $audit,
        protected PartnerMargin $margin,
        protected ManualSalesChannel $channel,
    ) {}

    /**
     * What the order would cost, without taking it.
     *
     * @param  array<int, array{sku: string, quantity: int}>  $items
     *
     * @throws WebsiteOrderRefused
     */
    public function quote(Website $website, array $items, ?Money $discount = null, BdLocation|AddressArea|null $deliveryLocation = null, string $paymentMethod = 'cod', ?string $couponCode = null): WebsiteOrderQuote
    {
        // Online carries the gateway fee when the customer pays it (D54). A
        // storefront coupon prices exactly as at the shop's own checkout.
        return $this->priced($website, $this->normalised($items), $discount, $deliveryLocation, WebsiteCouponClaim::from($couponCode, $paymentMethod), $paymentMethod);
    }

    /**
     * Any product the Partner may sell, published on the storefront or not
     * (D144), and none of what Banij supplies under its wholesale price.
     *
     * @param  array<int, array{sku: string, quantity: int}>  $items
     *
     * @throws WebsiteOrderRefused
     */
    protected function priced(Website $website, array $items, ?Money $discount, BdLocation|AddressArea|null $deliveryLocation, ?WebsiteCouponClaim $coupon, string $paymentMethod): WebsiteOrderQuote
    {
        $quote = $this->pricing->quote($website, $items, null, $discount, $deliveryLocation, $coupon, $paymentMethod, wholeCatalogue: true);
        $below = $this->margin->lineBelowWholesale($website, $quote);

        return $below === null ? $quote : throw WebsiteOrderRefused::priceBelowWholesale($below->sku, $below->product->name);
    }

    /**
     * @param  array{name: string, mobile: string, email?: string|null}  $customer
     * @param  array<string, string|null>  $shippingAddress
     * @param  array<int, array{sku: string, quantity: int}>  $items
     * @param  BdLocation|AddressArea|null  $deliveryLocation  the address's area, or its district from a validated older chain (D37, D46)
     * @param  Money|null  $shownTotal  the total the Partner was shown; only compared, never used to price
     * @return array{0: Order, 1: bool} the order, and whether this call placed it
     *
     * @throws WebsiteOrderRefused
     */
    public function handle(
        Website $website,
        User $actor,
        array $customer,
        array $shippingAddress,
        array $items,
        string $idempotencyKey,
        ?string $note = null,
        ?Money $discount = null,
        BdLocation|AddressArea|null $deliveryLocation = null,
        ?Money $shownTotal = null,
        string $paymentMethod = 'cod',
        ?int $paymentWindowMinutes = null,
        ?string $couponCode = null,
    ): array {
        // Staff stopped this account placing orders by hand (D137).
        app(FeatureRestrictions::class)->ensureAllowed($website->businessAccount, RestrictedFeature::ManualOrderCreation);

        $mobile = $this->mobiles->normalise($customer['mobile']);

        if ($mobile === null) {
            throw WebsiteOrderRefused::invalidMobileNumber();
        }

        // Derived from the key, so the same form submitted twice is one order.
        $reference = 'PO-'.Str::upper(substr(hash('sha256', $idempotencyKey), 0, 10));

        // Sent again after its answer was lost: the order it placed, whatever
        // has become of the prices and the stock since (that order holds some).
        $placed = $website->exists ? $this->orders->existingFor($website, $reference) : null;

        if ($placed !== null && $placed->idempotency_key === WebsiteOrderSubmission::keyFor($website->id, $idempotencyKey)) {
            return [$placed, false];
        }

        $items = $this->normalised($items);
        $coupon = WebsiteCouponClaim::from($couponCode, $paymentMethod, $mobile);
        $quote = $this->priced($website, $items, $discount, $deliveryLocation, $coupon, $paymentMethod);

        // The total moved since the Partner looked (a rate, a price): they are
        // shown the new figures and place it again, never charged a figure
        // they did not see.
        if ($shownTotal !== null && $quote->isDeliveryPriced()
            && ($shownTotal->currency !== $quote->total->currency || ! $shownTotal->equals($quote->total))) {
            throw WebsiteOrderRefused::priceMismatch($quote->authoritative(), $shownTotal);
        }

        // No storefront: the order goes under the business's own name (D144).
        if ($website->is_manual_channel) {
            $website = $this->channel->open($website->businessAccount, $actor);
        }

        // The figures come from the ERP's own quote, so the claim the intake
        // checks is the price the Partner was shown a moment ago.
        $submission = new WebsiteOrderSubmission(
            reference: $reference,
            idempotencyKey: $idempotencyKey,
            customer: new WebsiteCustomerDetails(
                name: trim($customer['name']),
                mobile: $mobile,
                email: $customer['email'] ?? null,
                isGuest: true,
            ),
            shippingAddress: $shippingAddress,
            billingAddress: $shippingAddress,
            items: $items,
            claimedUnitPrices: array_map(fn ($line) => $line->unitPrice, $quote->lines),
            claimedTotals: [
                'subtotal' => $quote->subtotal,
                'discount' => $quote->discount,
                'shipping' => $quote->delivery,
                'tax' => $quote->tax->addedTotal(),
                'grand_total' => $quote->total,
            ],
            paymentMethod: $paymentMethod,
            customerNote: $note,
            // A coupon's discount is the coupon's, worked out again at intake; only
            // the Partner's own discount travels as the seller's.
            sellerDiscount: $coupon === null && $quote->discount->isPositive() ? $quote->discount : null,
            couponCode: $coupon?->code,
            deliveryLocation: $deliveryLocation,
            isManual: true,
            paymentWindowMinutes: $paymentMethod === 'cod' ? null : $paymentWindowMinutes,
        );

        [$order, $placed] = $this->orders->handle($website, $submission);

        if ($placed) {
            $this->audit->handle(new AuditEntry(
                action: 'order.placed_on_behalf',
                actorId: $actor->id,
                auditableType: Order::class,
                auditableId: $order->id,
                reason: $paymentMethod === 'cod'
                    ? 'Taken for a customer by the partner.'
                    : 'Taken for a customer by the partner, to be paid online from a payment link.',
                accountId: $website->business_account_id,
                module: 'order',
            ));
        }

        return [$order, $placed];
    }

    /**
     * One line per SKU, upper-cased, quantities as integers.
     *
     * @param  array<int, array{sku: string, quantity: int|string}>  $items
     * @return array<int, array{sku: string, quantity: int}>
     */
    protected function normalised(array $items): array
    {
        $merged = [];

        foreach ($items as $item) {
            $sku = mb_strtoupper(trim($item['sku']));

            $merged[$sku] = ($merged[$sku] ?? 0) + (int) $item['quantity'];
        }

        $lines = [];

        foreach ($merged as $sku => $quantity) {
            $lines[] = ['sku' => (string) $sku, 'quantity' => $quantity];
        }

        return $lines;
    }
}
