<?php

namespace App\Domain\Order\Data;

use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Risk\Data\ClientSignals;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Support\Money\Money;

/**
 * An order as a storefront submitted it, checked for shape and nothing more
 * (contract §6.1).
 *
 * Every figure in it is the storefront's **claim**: prices and totals are held
 * to the ERP's own calculation, and a payment status is never believed.
 */
readonly class WebsiteOrderSubmission
{
    /**
     * @param  array<string, string|null>  $shippingAddress
     * @param  array<string, string|null>  $billingAddress
     * @param  array<int, array{sku: string, quantity: int}>  $items
     * @param  array<int, Money>  $claimedUnitPrices  by line position
     * @param  array{subtotal: Money, discount: Money, shipping: Money, tax: Money, grand_total: Money}  $claimedTotals
     */
    public function __construct(
        public string $reference,
        public string $idempotencyKey,
        public WebsiteCustomerDetails $customer,
        public array $shippingAddress,
        public array $billingAddress,
        public array $items,
        public array $claimedUnitPrices,
        public array $claimedTotals,
        public string $paymentMethod,
        public ?string $gateway = null,
        public ?string $claimedPaymentStatus = null,
        public ?string $returnUrl = null,
        public ?string $couponCode = null,
        public ?string $customerNote = null,
        /** A discount the seller gives when taking the order for a customer; a storefront's own order has none. */
        public ?Money $sellerDiscount = null,
        /**
         * The address's structured location, already resolved from its canonical
         * id (never its text). The delivery charge is priced from its zone
         * (D37, D46); without one the order is refused.
         */
        public BdLocation|AddressArea|null $deliveryLocation = null,
        /** Where the order came from, as the storefront saw it (D47); never required. */
        public ?ClientSignals $client = null,
        /** Taken by the Partner for their customer, not by the customer on the storefront. */
        public bool $isManual = false,
        /**
         * How long the customer has to pay an online order the Partner took for
         * them (D68), in minutes, within the online reservation bounds; null
         * for the platform's own window. The customer pays from a link, not at
         * a checkout they are sitting at, so the Partner sets the time.
         */
        public ?int $paymentWindowMinutes = null,
    ) {}

    public function isCashOnDelivery(): bool
    {
        return $this->paymentMethod === 'cod';
    }

    /**
     * How long the stock is held: minutes for a payment, the confirmation
     * window for cash on delivery (contract §6.1.2).
     */
    public function reservationKind(): ReservationKind
    {
        return $this->isCashOnDelivery() ? ReservationKind::CashOnDelivery : ReservationKind::OnlinePayment;
    }

    /**
     * The order's own idempotency key: the storefront's, scoped to its website,
     * so two websites choosing the same key never meet.
     */
    public function orderKey(int $websiteId): string
    {
        return self::keyFor($websiteId, $this->idempotencyKey);
    }

    public static function keyFor(int $websiteId, string $idempotencyKey): string
    {
        return 'website-order:'.$websiteId.':'.$idempotencyKey;
    }
}
