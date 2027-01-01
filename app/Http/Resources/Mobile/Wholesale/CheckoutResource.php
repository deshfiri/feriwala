<?php

namespace App\Http\Resources\Mobile\Wholesale;

use App\Domain\Billing\Enums\CouponMethod;
use App\Domain\Catalog\Models\ProductAttributeValue;
use App\Domain\Wholesale\Data\CartLineQuote;
use App\Domain\Wholesale\Data\CheckoutQuote;
use App\Http\Resources\Mobile\MoneyResource;
use App\Http\Resources\Mobile\PlatformFeeLineResource;
use App\Support\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The wholesale checkout as the server priced it on this request (§14, P4-6).
 *
 * Every figure here was worked out again just now; nothing a client sent is in
 * it. `fingerprint` names exactly this summary — confirming and placing the order
 * are held against it.
 *
 * @property CheckoutQuote $resource
 */
class CheckoutResource extends JsonResource
{
    /**
     * @param  array{fingerprint: string, payment_methods: list<array<string, mixed>>, confirmation: array{status: string, payment_method: array{name: string, label: string}, confirmed_at: string, total: Money, pay_part_from_wallet?: bool}|null, wallet_part?: array{balance: Money|null, wallet: Money, online: Money}|null, coupon_code: string|null, address_book: list<array<string, mixed>>, selected_address_id: string|null, pending_order: array{id: string, reference: string}|null, resale_channels: list<string>, destinations: list<string>}  $context
     */
    public function __construct(CheckoutQuote $resource, protected array $context)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $quote = $this->resource;
        $context = $this->context;
        $confirmation = $context['confirmation'];
        $delivery = $quote->deliverySummary();
        $weight = $delivery['delivery_weight'] === null ? null : $quote->deliveryCharge?->weight;

        return [
            /** Names this exact summary. Send it back to confirm and to place the order. */
            'fingerprint' => $context['fingerprint'],
            /** Gateways that can take this order, and the wallet (with its balance and whether it covers the total). */
            'payment_methods' => $context['payment_methods'],
            /** The confirmation held on the cart, or `null`. `status` is `confirmed`, or `stale` once anything changed. */
            'confirmation' => $confirmation === null ? null : [
                'status' => $confirmation['status'],
                'payment_method' => $confirmation['payment_method'],
                'confirmed_at' => $confirmation['confirmed_at'],
                'total' => new MoneyResource($confirmation['total']),
                /** Part from the wallet, the rest through `payment_method` (D138). */
                'pay_part_from_wallet' => $confirmation['pay_part_from_wallet'] ?? false,
            ],
            /**
             * The wallet cannot cover the order but has something to spend, or `null`: it pays
             * `wallet` and a gateway the rest, `online` (D138). Offer it as a choice beside the
             * gateways; send `pay_part_from_wallet` and `wallet_part` = `wallet.amount`.
             */
            'wallet_part' => ($context['wallet_part'] ?? null) === null ? null : [
                'balance' => MoneyResource::nullable($context['wallet_part']['balance']),
                'wallet' => new MoneyResource($context['wallet_part']['wallet']),
                'online' => new MoneyResource($context['wallet_part']['online']),
            ],
            'lines' => array_map(fn (CartLineQuote $line) => $this->line($line), $quote->cart->lines),
            'subtotal' => new MoneyResource($quote->cart->subtotal),
            /**
             * The coupon as entered, or the one Banij applied on its own (`automatic`), and what
             * the server made of it, or `null`. `delivery` is true for a delivery coupon: its
             * `discount` comes off delivery, not the goods.
             */
            'coupon' => $quote->coupon === null ? null : [
                'entered' => $context['coupon_code'] ?? $quote->coupon->coupon?->code,
                'accepted' => $quote->coupon->isAccepted,
                'code' => $quote->coupon->coupon?->code,
                'name' => $quote->coupon->coupon?->name,
                'discount' => MoneyResource::nullable($quote->coupon->discount),
                'reason' => $quote->coupon->message(),
                'automatic' => $quote->coupon->method === CouponMethod::Automatic,
                'delivery' => $quote->coupon->deliveryDiscount !== null,
            ],
            'discount' => new MoneyResource($quote->discount),
            /**
             * What is paid for delivery, after any delivery coupon: by the delivery address's
             * zone and the order's weight, like a customer order (D160). Zero while
             * `delivery_priced` is false.
             */
            'delivery' => new MoneyResource($quote->delivery),
            /** False until there is a delivery address the charge can be worked out for. The order cannot be confirmed before that. */
            'delivery_priced' => $delivery['delivery_priced'],
            /** The delivery zone, to show beside the charge: "Inside Dhaka", "Sub-Dhaka" or "Outside Dhaka". `null` when nothing is delivered or it is not priced. */
            'delivery_area' => $delivery['delivery_area'],
            /** Delivery to this zone is free. */
            'delivery_free' => $delivery['delivery_free'],
            /** What a heavy order adds, already in `delivery`, or `null`. */
            'delivery_weight' => $weight === null ? null : [
                'grams' => $weight->weightGrams,
                'included_grams' => $weight->includedGrams,
                'extra_kg' => $weight->extraKg,
                'per_kg' => new MoneyResource($weight->perKg),
                'charge' => new MoneyResource($weight->amount),
            ],
            /** Why delivery to the address given cannot be priced, to show the person, or `null`. */
            'delivery_problem' => $delivery['delivery_problem'],
            /** What a delivery coupon took off delivery, or `null`. */
            'delivery_discount' => MoneyResource::nullable($quote->deliveryDiscount),
            /** Each tax charge, as the server worked it out. */
            'tax' => $quote->tax->toArray(),
            /** Tax added on top of the prices; inclusive tax is already in them. */
            'tax_added' => new MoneyResource($quote->tax->addedTotal()),
            /**
             * The Platform fee on the products after their discount, part of `total`, or `null`
             * when there is none (D140). The same whatever the order is paid with.
             */
            'platform_fee' => PlatformFeeLineResource::nullable($quote->platformFee),
            'total' => new MoneyResource($quote->total),
            'addresses' => [
                'billing' => $quote->billingAddress?->toSnapshot(),
                'shipping' => $quote->shippingAddress?->toSnapshot(),
            ],
            /** The account's active saved addresses. */
            'address_book' => $context['address_book'],
            /** The `id` of the saved address this checkout currently uses, or `null`. */
            'selected_address_id' => $context['selected_address_id'],
            'ready_to_confirm' => $quote->isReadyToConfirm(),
            /** `warehouse` (kept at Banij Warehouse as your own stock) or `address` (delivered). */
            'destination' => $quote->destination?->value,
            /** The destinations this account may choose: `warehouse` only with Partner Selling. */
            'destinations' => $this->context['destinations'],
            /** An order from this cart already waiting for payment. */
            'pending_order' => $context['pending_order'],
            /** Accepted values of `intended_resale_channel` when placing the order. */
            'resale_channels' => $context['resale_channels'],
        ];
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
            'unit_price' => MoneyResource::nullable($line->unitPrice),
            'line_total' => MoneyResource::nullable($line->lineTotal),
        ];
    }
}
