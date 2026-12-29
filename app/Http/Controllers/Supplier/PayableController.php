<?php

namespace App\Http\Controllers\Supplier;

use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Supplier\Actions\WithdrawSupplierCommitment;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
use App\Http\Controllers\Controller;
use App\Support\Search\Search;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A Supplier's own payables (D25, P13-22).
 *
 * Scoped through the authenticated Supplier's own `supplier_id` — one Supplier
 * can never see another's payable or its rate. Shows the pending and eligible
 * amounts, and what has been reversed; never the platform margin, which is
 * Banij's own figure.
 */
class PayableController extends Controller
{
    public function __construct(protected SupplierPayableBreakdowns $breakdowns) {}

    public function index(Request $request): Response
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $payables = SupplierPayable::query()
            ->where('supplier_id', $supplier->id)
            ->with(['order:id,reference', 'orderItem:id,product_name,variant_label', 'stockOrder:id,reference', 'offer.product', 'offer.variant.values'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->tap(fn ($query) => Search::in($query, $request->string('search')->toString(), [
                Search::code('supplier_payables.reference'),
                Search::code('supplier_payables.settlement_reference'),
                Search::related('supplier_payables.order_id', Order::query()->select('orders.id'), [Search::code('orders.reference')]),
                Search::related('supplier_payables.supplier_fulfilment_commitment_id', SupplierFulfilmentCommitment::query()->select('supplier_fulfilment_commitments.id'), [Search::code('supplier_fulfilment_commitments.reference')]),
                Search::related('supplier_payables.order_item_id', OrderItem::query()->select('order_items.id'), [Search::text('order_items.product_name'), Search::text('order_items.variant_label')]),
                Search::related('supplier_payables.supplier_offer_id', SupplierOffer::query()->select('supplier_offers.id'), [Search::product('supplier_offers.product_id')]),
            ]))
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        $this->breakdowns->prepare($payables->items());

        return Inertia::render('supplier/payables/index', [
            'payables' => $payables->through(fn (SupplierPayable $payable) => $this->row($payable)),
        ]);
    }

    public function show(Request $request, string $payable): Response
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        /** @var SupplierPayable $model */
        $model = SupplierPayable::query()
            ->where('supplier_id', $supplier->id)
            ->where('public_id', $payable)
            ->with(['order:id,reference', 'orderItem:id,product_name,variant_label', 'stockOrder:id,reference', 'offer.product', 'offer.variant.values', 'reversals', 'statusHistory'])
            ->firstOrFail();

        return Inertia::render('supplier/payables/show', [
            'payable' => [
                ...$this->row($model),
                'breakdown' => $this->breakdowns->of($model)->toArray(),
                'approved_quantity' => $model->approvedQuantity(),
                'purchase_invoice' => $model->purchaseInvoice === null ? null : [
                    'id' => $model->purchaseInvoice->public_id,
                    'number' => $model->purchaseInvoice->number,
                ],
                'reversals' => $model->reversals->map(fn ($reversal) => [
                    'kind' => $reversal->kind->value,
                    'kind_label' => __('supplier.payables.reversal_kinds.'.$reversal->kind->value),
                    'quantity' => $reversal->quantity,
                    'amount' => $reversal->amount->jsonSerialize(),
                    'reason' => $reversal->reason,
                    // Set only once the reversal actually clawed money back
                    // from the wallet — null for a reversal of a payable
                    // that had not yet settled, which moved no money.
                    'wallet_reference' => $reversal->settlement_reversal_reference,
                    'created_at' => $reversal->created_at->toIso8601String(),
                ])->all(),
                'history' => $model->statusHistory->map(fn ($change) => [
                    'previous_status' => $change->previous_status?->label(),
                    'new_status' => $change->new_status->label(),
                    'reason' => WithdrawSupplierCommitment::inWords($change->reason),
                    'changed_at' => $change->changed_at->toIso8601String(),
                ])->all(),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(SupplierPayable $payable): array
    {
        return [
            'id' => $payable->public_id,
            'reference' => $payable->reference,
            // A stock order Banij placed for its own warehouse has no order (D131).
            'order_reference' => $payable->order->reference ?? $payable->stockOrder?->reference,
            'product_name' => $payable->suppliedItem()['product_name'],
            'variant_label' => $payable->suppliedItem()['variant_label'],
            'is_stock_order' => $payable->supplier_fulfilment_commitment_id !== null,
            'quantity' => $payable->quantity,
            'supplier_rate' => $payable->supplier_rate->jsonSerialize(),
            'gross_amount' => $payable->gross_amount->jsonSerialize(),
            // What this Supplier gets: after what was taken off and the Platform fee (D140).
            'net_amount' => $this->breakdowns->of($payable)->net->jsonSerialize(),
            'status' => $payable->status->value,
            'status_label' => $payable->status->label(),
            'status_tone' => $payable->status->tone(),
            'paid_on_approval' => $payable->isPaidOnApproval(),
            'delivered_at' => $payable->delivered_at?->toIso8601String(),
            'payment_settled_at' => $payable->payment_settled_at?->toIso8601String(),
            'eligible_at' => $payable->eligible_at?->toIso8601String(),
            'settled_at' => $payable->settled_at?->toIso8601String(),
            'settlement_reference' => $payable->settlement_reference,
            'created_at' => $payable->created_at->toIso8601String(),
        ];
    }
}
