<?php

namespace App\Domain\Cases\Queries;

use App\Domain\Order\CodFeeRate;
use App\Domain\Order\Data\ExchangeSplit;
use App\Domain\Order\Enums\ExchangeDeliveryBearer;
use App\Domain\Order\Enums\ExchangePaymentMethod;
use App\Domain\Order\Enums\ReturnCaseType;
use App\Domain\Order\Exceptions\ReturnRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Queries\PriceExchange;
use App\Domain\Order\Queries\ReturnChargeCalculator;
use App\Domain\Order\Queries\ReturnEligibility;
use App\Domain\Website\Models\Website;
use App\Support\Money\Money;

/**
 * What a return or an exchange would cost, before the Partner asks for it (D35).
 *
 * **The server's figures, shown as an estimate.** The return charge is half of the
 * original delivery charge, snapshotted on the order; an exchange adds the one new
 * delivery its replacement would be sent by, and the exact price difference for a
 * different product. Each is worked out from the order's own frozen figures and
 * the delivery-charge service — never from anything the browser says — and the
 * original delivery charge is shown as history, because it is not charged again.
 *
 * It is an **estimate**: who finally bears the cost, and so what is charged, is
 * decided by staff after the goods are inspected. It is worked out for exactly
 * the lines and quantities asked, and refuses what could not be asked for.
 */
class CaseEstimate
{
    public function __construct(
        protected ReturnChargeCalculator $charges,
        protected ReturnEligibility $eligibility,
        protected PriceExchange $pricing,
        protected CodFeeRate $codFee,
    ) {}

    /**
     * @param  array<string, int>  $quantities  what is coming back, by SKU
     * @param  array<string, string>  $replacements  an exchange's replacement, by the SKU it replaces
     * @return array<string, mixed>
     *
     * @throws ReturnRefused
     */
    public function for(Order $order, ReturnCaseType $type, array $quantities, array $replacements = [], ?ExchangeDeliveryBearer $bearer = null, ?ExchangePaymentMethod $payment = null): array
    {
        $order->loadMissing('items');

        $returnCharge = $this->charges->returnCharge($order);
        $estimate = [
            'type' => $type->value,
            'original_delivery' => $this->charges->originalDelivery($order)->jsonSerialize(),
            'return_charge' => $returnCharge->jsonSerialize(),
            'exchange_delivery' => null,
            'estimated_total' => $returnCharge->jsonSerialize(),
            'exchange' => null,
            // What the customer pays, by cash on delivery or online (D35, amended 2027-01-16).
            'customer_pays' => null,
            'delivery_bearer' => $bearer?->value,
            // Banij's COD fee on the cash the courier collects for the exchange (D35, amended 2027-01-16).
            'cod_fee' => null,
            'cod_fee_percent' => null,
        ];

        if ($type !== ReturnCaseType::Exchange || $quantities === []) {
            return $estimate;
        }

        $report = $this->eligibility->for($order);
        $returnable = collect($report['lines'])->keyBy('sku');
        $pairs = [];

        foreach ($quantities as $sku => $quantity) {
            if ($quantity < 1) {
                continue;
            }

            if (($returnable[$sku]['returnable'] ?? 0) < $quantity) {
                throw ReturnRefused::lineNotReturnable($sku, $quantity, (int) ($returnable[$sku]['returnable'] ?? 0));
            }

            /** @var OrderItem $item */
            $item = $order->items->firstWhere('sku', $sku);
            $pairs[] = ['item' => $item, 'quantity' => $quantity, 'sku' => $replacements[$sku] ?? $sku];
        }

        if ($pairs === []) {
            return $estimate;
        }

        /** @var Website $website */
        $website = Website::query()->findOrFail($order->website_id);
        $quote = $this->pricing->quote($order, $website, $pairs);

        $split = ExchangeSplit::of($quote, $bearer);

        // Cash on delivery: Banij's COD fee (the rate in Delivery settings) on what the courier
        // collects, without the tax in it, taken from the Partner's share as on a Storefront sale.
        $codFee = Money::zero($quote->currency);

        if (($payment ?? ExchangePaymentMethod::Cod) === ExchangePaymentMethod::Cod && $split->customerDue->isPositive()) {
            $base = $split->customerDue->minus($quote->tax);
            $estimate['cod_fee_percent'] = $this->codFee->percent();
            $codFee = $this->codFee->charge($base->isPositive() ? $base : Money::zero($quote->currency), $estimate['cod_fee_percent']);
            $estimate['cod_fee'] = $codFee->jsonSerialize();
        }

        $estimate['exchange_delivery'] = $quote->delivery->jsonSerialize();
        // The charges: the return charge, the delivery unless the customer pays it, and the COD fee.
        $estimate['estimated_total'] = $returnCharge->plus($split->chargedDelivery)->plus($codFee)->jsonSerialize();
        $estimate['exchange'] = [
            ...$quote->preview(),
            // The cheaper replacement's difference as priced, and what is left of it for the customer
            // once a delivery they pay is taken off.
            'price_refund' => $quote->refundDue->jsonSerialize(),
            'refund_due' => $split->refundDue->jsonSerialize(),
        ];
        $estimate['customer_pays'] = $split->customerDue->jsonSerialize();

        return $estimate;
    }
}
