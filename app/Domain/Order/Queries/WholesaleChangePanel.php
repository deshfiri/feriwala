<?php

namespace App\Domain\Order\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\CollectPayerAddress;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Enums\RevisionAdjustmentKind;
use App\Domain\Order\Enums\WholesaleChangeStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Models\OrderRevisionAdjustment;
use App\Domain\Order\Models\OrderRevisionLine;
use App\Domain\Order\Models\WholesaleChangeRequest;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Models\User;
use App\Support\Money\Money;

/**
 * What a wholesale order's page shows its business about changes to it (D71):
 * the one waiting for money, worked out again against the order, the prices and
 * the wallet as they stand now; and every change made so far.
 *
 * Never a staff note, who at Banij made a change, a warehouse or a cost.
 */
class WholesaleChangePanel
{
    public function __construct(
        protected AmendWholesaleOrder $amend,
        protected PaymentGatewayManager $gateways,
        protected CollectPayerAddress $payerAddress,
    ) {}

    /**
     * @return array<string, mixed>|null null when nothing is waiting
     */
    public function for(Order $order, User $person): ?array
    {
        $change = WholesaleChangeRequest::query()->open()->where('order_id', $order->id)->with('payment')->first();

        if ($change === null) {
            return null;
        }

        $payment = $change->payment;
        $confirming = $payment !== null && ($payment->status === PaymentStatus::Pending || $payment->status->isSettled());
        $saved = $change->status === WholesaleChangeStatus::Saved;
        $payable = $payment !== null && in_array($payment->status, [PaymentStatus::Draft, PaymentStatus::Initiated], true) && $payment->expires_at?->isFuture() === true
            && $change->base_revision === $order->revision_number;

        return [
            'id' => $change->public_id,
            'status' => $change->status->value,
            'method' => $change->method->value,
            'expires_at' => $change->expires_at?->toIso8601String(),
            'amount_due' => $change->amount_due->jsonSerialize(),
            'wallet_amount' => $change->wallet_amount->jsonSerialize(),
            'online_amount' => $change->online_amount->jsonSerialize(),
            'confirming' => $confirming,
            // Only a saved one is finished here, so only it needs today's figures.
            'preview' => $saved ? $this->amend->previewForAccount($person, $order, $change->amendment()) : null,
            'urls' => [
                'finish' => $saved ? route('wholesale.orders.changes.finish', [$order->public_id, $change->public_id]) : null,
                'pay' => ! $saved && $payable ? route('wholesale.orders.changes.pay', [$order->public_id, $change->public_id]) : null,
                'cancel' => $confirming ? null : route('wholesale.orders.changes.cancel', [$order->public_id, $change->public_id]),
                'top_up' => $saved ? route('wallet.top-up.create') : null,
            ],
        ];
    }

    /**
     * The change a business is adding money for, for the top-up pages to lead
     * back to: its order, and what the wallet still lacks for it.
     *
     * @return array{reference: string, url: string, shortfall: array<string, mixed>|null, due: Money|null}|null
     */
    public function waitingFor(BusinessAccount $account, User $person): ?array
    {
        $change = WholesaleChangeRequest::query()
            ->where('business_account_id', $account->id)
            ->where('status', WholesaleChangeStatus::Saved->value)
            ->with('order')
            ->latest('id')
            ->first();

        if ($change === null || $person->cannot('cancel', $change->order)) {
            return null;
        }

        $preview = $this->amend->previewForAccount($person, $change->order, $change->amendment());
        $due = $preview['settlement']['additional']['amount'] ?? null;

        return [
            'reference' => $change->order->reference,
            'url' => route('wholesale.orders.show', $change->order->public_id),
            'shortfall' => $preview['settlement']['shortfall'] ?? null,
            // At today's prices, as the order's page shows it.
            'due' => is_string($due) ? Money::fromDecimal($due, $change->order->total->currency) : null,
        ];
    }

    /**
     * How a change the wallet cannot cover may be paid for.
     *
     * @return array{store: string, gateways: list<array{name: string, label: string}>, payer_address: array<string, mixed>|null}
     */
    public function options(Order $order): array
    {
        $gateways = array_values($this->gateways->availableFor($order->total->currency));

        return [
            'store' => route('wholesale.orders.changes.store', $order->public_id),
            'gateways' => array_map(fn (string $gateway) => [
                'name' => $gateway,
                'label' => is_string($label = config("payment.gateways.{$gateway}.label")) && $label !== '' ? $label : $gateway,
            ], $gateways),
            // Every online payment needs a complete billing address: asked for here when none is on file.
            'payer_address' => $this->payerAddress->forCheckout($order->businessAccount, $gateways),
        ];
    }

    /**
     * @return list<array<string, mixed>> newest first
     */
    public function history(Order $order): array
    {
        $revisions = $order->revisions()->with(['lines', 'adjustments'])->reorder('revision_number', 'desc')->get();

        return array_values($revisions->map(fn (OrderRevision $revision) => [
            'id' => $revision->public_id,
            'number' => $revision->revision_number,
            'at' => $revision->applied_at?->toIso8601String(),
            'by_you' => $revision->made_by === AmendWholesaleOrder::BY_PARTNER,
            // A business reads the reason it gave; Banij's is for its own staff.
            'reason' => $revision->made_by === AmendWholesaleOrder::BY_PARTNER ? $revision->reason : null,
            'total_before' => $revision->total_before->jsonSerialize(),
            'total_after' => $revision->total_after->jsonSerialize(),
            'difference' => $revision->total_difference->jsonSerialize(),
            'lines' => self::lines($revision),
            'money' => self::money($revision),
        ])->all());
    }

    /**
     * What a change did to each product it touched.
     *
     * @return list<array<string, mixed>>
     */
    public static function lines(OrderRevision $revision): array
    {
        return array_values($revision->lines->map(fn (OrderRevisionLine $line) => [
            'name' => $line->product_name.($line->variant_label === null ? '' : ' — '.$line->variant_label),
            'sku' => $line->sku,
            'change' => $line->change->value,
            'quantity_before' => $line->quantity_before,
            'quantity_after' => $line->quantity_after,
            'price_before' => $line->unit_price_before?->jsonSerialize(),
            'price_after' => $line->unit_price_after?->jsonSerialize(),
        ])->all());
    }

    /**
     * What a change took and gave back, with the references it can be traced by.
     *
     * @return list<array{kind: string, amount: array<string, mixed>|null, method: string|null, payment: string|null, reference: string|null}>
     */
    public static function money(OrderRevision $revision): array
    {
        return array_values($revision->adjustments
            ->filter(fn (OrderRevisionAdjustment $entry) => in_array($entry->kind, [
                RevisionAdjustmentKind::WalletDebit, RevisionAdjustmentKind::WalletCredit, RevisionAdjustmentKind::BalanceDuePayment,
            ], true))
            ->map(fn (OrderRevisionAdjustment $entry) => [
                'kind' => $entry->kind->value,
                'amount' => $entry->amount?->jsonSerialize(),
                'method' => $entry->detail['method'] ?? null,
                'payment' => $entry->detail['payment'] ?? null,
                'reference' => $entry->detail['wallet_reference'] ?? $entry->detail['gateway_reference'] ?? null,
            ])->all());
    }
}
