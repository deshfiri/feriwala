<?php

namespace App\Domain\Order;

use App\Domain\Billing\StorefrontPaymentHub;
use App\Domain\Kyc\KycRestrictions;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Models\Website;
use App\Domain\Website\WebsiteAddresses;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * The rules a storefront checkout is held to, stated once (contract §6.1, D30, P2).
 *
 * Order placement ({@see Actions\PlaceWebsiteOrder}) and the advisory checkout
 * quote both ask here, so a quote can never promise what placement would
 * refuse, nor refuse what placement would take. Product, price and quantity
 * rules live in {@see Queries\PriceWebsiteOrder}, which both also share.
 *
 * Nothing here writes. Every refusal is the same {@see WebsiteOrderRefused}
 * placement has always raised, with the same code.
 */
class WebsiteCheckoutRules
{
    /** The payment methods a storefront may ask for. */
    public const METHODS = ['online', 'cod'];

    public function __construct(
        protected CodTerms $cod,
        protected KycRestrictions $kycRestrictions,
        protected PaymentGatewayManager $gateways,
        protected WebsiteAddresses $addresses,
        protected StorefrontPaymentHub $hub,
    ) {}

    /**
     * The website takes orders at all: it is live, and its owner is not barred
     * from new orders.
     *
     * A KYC hold answers exactly as a paused shop does. This is reached by a
     * partner's website and ultimately its customer, and neither is entitled to
     * learn that the merchant is under verification.
     *
     * @throws WebsiteOrderRefused
     */
    public function assertAcceptingOrders(Website $website, bool $fromStorefront = true): void
    {
        if (! $website->status->isLive()) {
            throw WebsiteOrderRefused::notAcceptingOrders();
        }

        if ($this->kycRestrictions->blocksNewOrders($website->businessAccount)) {
            throw WebsiteOrderRefused::notAcceptingOrders();
        }

        /*
         * Staff stopped the storefront taking new orders (D137): the shop
         * stays open to browse, and says what a paused shop says. An order the
         * partner places by hand is Manual Order Creation's to stop, not this.
         */
        if ($fromStorefront && app(FeatureRestrictions::class)->restricts($website->businessAccount, RestrictedFeature::StorefrontAccess)) {
            throw WebsiteOrderRefused::notAcceptingOrders();
        }
    }

    /**
     * What a storefront may say about payment, and what it may not (D12).
     *
     * A method the ERP offers; cash on delivery only where this website takes
     * it; never a claim that the order is already paid; and a return address
     * on this website only.
     *
     * @throws WebsiteOrderRefused
     */
    public function assertPaymentRequest(Website $website, string $method, ?string $claimedStatus = null, ?string $returnUrl = null): void
    {
        if (! in_array($method, self::METHODS, true)) {
            throw WebsiteOrderRefused::paymentMethodUnavailable($method);
        }

        if ($method === 'cod' && ! $this->cod->enabledFor($website)) {
            throw WebsiteOrderRefused::codNotAvailable();
        }

        // Switched off for this shop: refused before anything is held (D41).
        // Whether a gateway can take it is answered where the gateway is chosen,
        // after the products are checked, as it always was.
        if ($method === 'online' && ! $this->hub->onlineEnabledFor($website)) {
            throw WebsiteOrderRefused::paymentMethodUnavailable($method);
        }

        if ($claimedStatus !== null && $claimedStatus !== 'pending') {
            throw WebsiteOrderRefused::paymentUnverified();
        }

        if ($returnUrl !== null && ! $this->addresses->allows($website, $returnUrl)) {
            throw WebsiteOrderRefused::returnUrlNotAllowed();
        }
    }

    public function codEnabled(Website $website): bool
    {
        return $this->cod->enabledFor($website);
    }

    /**
     * The most this website takes on delivery, or null for no limit.
     */
    public function codMaximum(Website $website, Currency $currency): ?Money
    {
        return $this->cod->maximumFor($website, $currency);
    }

    /**
     * Whether an order of `$total` may be paid on delivery here.
     */
    public function codAllows(Website $website, Money $total): bool
    {
        if (! $this->codEnabled($website)) {
            return false;
        }

        $maximum = $this->codMaximum($website, $total->currency);

        return $maximum === null || ! $total->greaterThan($maximum);
    }

    /**
     * @throws WebsiteOrderRefused
     */
    public function assertWithinCodLimit(Website $website, Money $total): void
    {
        $maximum = $this->codMaximum($website, $total->currency);

        if ($maximum !== null && $total->greaterThan($maximum)) {
            throw WebsiteOrderRefused::codLimitExceeded($maximum);
        }
    }

    /**
     * The payment methods this website offers for `$currency`: online when a
     * gateway can take it, cash on delivery when the website allows it.
     *
     * @return list<string>
     */
    public function paymentMethods(Website $website, Currency $currency): array
    {
        return array_values(array_filter([
            $this->onlineOffered($website, $currency) ? 'online' : null,
            $this->codEnabled($website) ? 'cod' : null,
        ]));
    }

    /**
     * Whether this website's customers can pay online in `$currency`: the
     * shop has not switched it off, and a payment can be taken — through the
     * payment hub, only by its default gateway (no failover, D41); otherwise
     * by any gateway switched on, as before.
     */
    public function onlineOffered(Website $website, Currency $currency): bool
    {
        return $this->hub->onlineEnabledFor($website) && $this->canTakeOnline($currency);
    }

    /** Whether Banij can take an online payment in `$currency` at all right now. */
    public function canTakeOnline(Currency $currency): bool
    {
        return $this->hub->enabled()
            ? $this->hub->defaultGateway($currency) !== null
            : $this->gateways->availableFor($currency) !== [];
    }

    /**
     * The gateways switched on in the ERP that can take `$currency`, for a
     * customer to choose between.
     *
     * @return list<array{name: string, label: string}>
     */
    public function gatewayChoices(Currency $currency): array
    {
        // Through the hub the customer chooses "Online payment" only (D41).
        if ($this->hub->enabled()) {
            return [];
        }

        return array_values(array_map(fn (string $name): array => [
            'name' => $name,
            'label' => (string) config("payment.gateways.{$name}.label", $name),
        ], $this->gateways->availableFor($currency)));
    }

    /**
     * The gateway an online order is paid through: the one asked for, if it is
     * switched on, and otherwise the first that is.
     *
     * @throws WebsiteOrderRefused
     */
    public function gatewayFor(?string $requested, Currency $currency): string
    {
        // Through the hub it is always the default — a gateway a storefront
        // still names is not refused, just not used (D41) — and none when the
        // default cannot take it: never another gateway in its place.
        if ($this->hub->enabled()) {
            return $this->hub->defaultGateway($currency)
                ?? throw WebsiteOrderRefused::paymentMethodUnavailable('online');
        }

        $available = $this->gateways->availableFor($currency);

        if ($requested !== null) {
            if (! in_array($requested, $available, true)) {
                throw WebsiteOrderRefused::paymentMethodUnavailable($requested);
            }

            return $requested;
        }

        return $available[0] ?? throw WebsiteOrderRefused::paymentMethodUnavailable('online');
    }
}
