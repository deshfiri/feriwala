<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Enums\OrderPaymentState;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Settings\PrintBrand;
use App\Support\Barcode\Code128;

/**
 * One order's invoice, as the print page lays it out: who sells, who buys,
 * what, for how much, and whether the courier collects it.
 *
 * A storefront order is the Partner's sale and carries their shop's logo and
 * contact details, with "Powered by Banij" at the foot; every other order is
 * Banij's own and carries Banij's ({@see PrintBrand}).
 *
 * Every figure is the order's own frozen amount, formatted — nothing is worked
 * out here. Text is handed to the view unescaped and escaped there; the barcode
 * is geometry only, and reads back as the order reference at the scan station.
 */
class OrderInvoiceDocument
{
    /** The barcode's widest, in inches: fits an A5 header beside the shop name. */
    public const BARCODE_WIDTH = 2.6;

    public const BARCODE_HEIGHT = 0.45;

    public function __construct(
        protected PrintBrand $brand,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Order $order): array
    {
        $order->loadMissing(['items', 'payment.invoice', 'website', 'businessAccount', 'shipments.courierProvider']);

        $customer = OrderCustomerDetails::of($order);
        $payment = OrderPaymentState::forOrder($order);
        $cashOnDelivery = $order->isCashOnDelivery();
        $shipment = $order->shipments->last();
        $seller = $this->brand->forOrder($order);
        $platformFee = $order->platformFeeLine();

        return [
            'reference' => $order->reference,
            'invoice_number' => $order->payment?->invoice?->number,
            'storefront_reference' => $order->storefront_order_reference,
            'placed_at' => $order->placed_at->timezone((string) config('app.timezone'))->format('d M Y, h:i A'),
            'seller' => $seller,
            // The Partner's paperwork says, at its foot, who runs it.
            'powered_by' => $seller['kind'] === 'store' ? ['name' => (string) config('app.name'), 'logo' => $this->brand->banijLogo()] : null,
            'account' => $order->businessAccount->name,
            'customer' => $customer,
            'customer_note' => $order->customer_note,
            'lines' => $order->items->map(fn (OrderItem $item) => [
                'name' => $item->product_name,
                'variant' => $item->variant_label,
                'sku' => $item->sku,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price->format(),
                'total' => $item->line_total->format(),
            ])->values()->all(),
            'item_count' => (int) $order->items->sum('quantity'),
            'totals' => array_filter([
                'subtotal' => $order->subtotal->format(),
                'discount' => $order->discount->isPositive() ? '-'.$order->discount->format() : null,
                'delivery' => $order->delivery->format(),
                'tax' => $order->tax->isPositive() ? $order->tax->format() : null,
                'cod_fee' => $order->cod_fee->isPositive() ? $order->cod_fee->format() : null,
            ], fn (?string $value) => $value !== null),
            'total' => $order->total->format(),
            // One additional charge on a wholesale order, by the name Banij gave it (D71).
            'extra_charge' => $order->extra_charge?->isPositive() === true
                ? ['label' => (string) $order->extra_charge_label, 'amount' => $order->extra_charge->format()]
                : null,
            // On its products, part of a wholesale order's total (D140).
            'platform_fee' => $platformFee === null ? null : [
                'label' => __('platform_fee.line', ['percent' => $platformFee['percent']]),
                'amount' => $platformFee['amount']['formatted'],
            ],
            // What the courier collects at the door: the whole total for unpaid cash on
            // delivery, nothing once the goods did not stay with the customer (D55, D74).
            'collect' => $cashOnDelivery && ! in_array($payment, [OrderPaymentState::Paid, OrderPaymentState::NothingToPay], true) ? $order->total->format() : null,
            'payment' => $payment?->value,
            // Partly delivered: the invoice lists the whole order, so it says what of it was paid (D74).
            'paid_in_part' => $cashOnDelivery && $payment === OrderPaymentState::Paid && OrderDeliveryOutcome::keptAndCounted($order)
                ? OrderDeliveryOutcome::currentFor($order)?->collected_cod_amount?->format()
                : null,
            'payment_method' => $cashOnDelivery ? 'cod' : ($order->payment === null ? null : 'online'),
            // Delivered by a courier: its logo, tracking and consignment ids on the invoice.
            'courier' => $shipment === null ? null : [
                'name' => $shipment->courierProvider->name,
                'logo' => $this->brand->courierLogo($shipment->courierProvider->code->value),
                'tracking' => $shipment->tracking_number ?? $shipment->external_id,
                'consignment' => $shipment->external_id !== null && $shipment->external_id !== $shipment->tracking_number ? $shipment->external_id : null,
            ],
            'barcode_svg' => Code128::canEncode($order->reference)
                ? Code128::svg($order->reference, self::BARCODE_WIDTH, self::BARCODE_HEIGHT)
                : null,
        ];
    }
}
