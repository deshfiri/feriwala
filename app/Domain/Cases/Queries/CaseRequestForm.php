<?php

namespace App\Domain\Cases\Queries;

use App\Domain\Order\Enums\ExchangePaymentMethod;
use App\Domain\Order\Exceptions\WebsiteOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\StorefrontProductOptions;
use App\Domain\Order\WebsiteCheckoutRules;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;

/**
 * What the return and exchange request form needs, the same for a Partner
 * asking on their own order and for staff opening a case on a Partner's
 * behalf (D35): the products a replacement can be, and the lines asked for.
 */
class CaseRequestForm
{
    /** How many products are offered before anything is searched for. */
    private const int CHOICES = 100;

    public function __construct(
        protected StorefrontProductOptions $products,
    ) {}

    /**
     * How an exchange's customer may pay what they owe (D35, amended 2027-01-16):
     * online only while one of Banij's gateways can take the payment, so an
     * exchange is never asked to wait for a link that cannot be made.
     *
     * @return list<ExchangePaymentMethod>
     */
    public function paymentMethods(Order $order): array
    {
        try {
            app(WebsiteCheckoutRules::class)->gatewayFor(null, Currency::from($order->currency_code));
            $online = true;
        } catch (WebsiteOrderRefused) {
            $online = false;
        }

        return $online ? ExchangePaymentMethod::cases() : [ExchangePaymentMethod::Cod];
    }

    /**
     * The products a store sells, for choosing a replacement that is not the
     * same one; for an order the partner took by hand, those they may sell (D144),
     * what the store publishes first.
     *
     * @return list<array{sku: string, label: string}>
     */
    public function replacementChoices(Website $website, Order $order): array
    {
        if ($order->placed_manually) {
            return array_map(
                fn (array $option) => ['sku' => $option['sku'], 'label' => $option['label']],
                $this->products->searchCatalogue($website, '', self::CHOICES),
            );
        }

        return array_values(WebsiteProduct::query()
            ->where('website_id', $website->id)
            ->where('status', WebsiteProductStatus::Published->value)
            ->whereHas('product')
            ->with('product:id,name,sku')
            ->limit(self::CHOICES)
            ->get()
            ->map(fn (WebsiteProduct $selection) => ['sku' => $selection->product->sku, 'label' => $selection->product->name])
            ->sortBy('label')
            ->values()
            ->all());
    }

    /**
     * Quantities by SKU, with nothing asked for dropped.
     *
     * @param  array<string, mixed>  $lines
     * @return array<string, int>
     */
    public function quantities(array $lines): array
    {
        $quantities = [];

        foreach ($lines as $sku => $quantity) {
            if ((int) $quantity > 0) {
                $quantities[(string) $sku] = (int) $quantity;
            }
        }

        return $quantities;
    }

    /**
     * The chosen replacements, with the empty choices dropped.
     *
     * @param  array<array-key, mixed>|null  $replacements
     * @return array<string, string>
     */
    public function replacements(?array $replacements): array
    {
        return array_filter($replacements ?? [], fn ($sku) => is_string($sku) && $sku !== '');
    }
}
