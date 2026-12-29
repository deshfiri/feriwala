<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Order\Models\Order;
use App\Domain\Supplier\Actions\BulkSettleSupplierPayables;
use App\Domain\Supplier\Actions\CancelSupplierPayableByStaff;
use App\Domain\Supplier\Actions\ClaimBackFromSupplierPayable;
use App\Domain\Supplier\Actions\SettleSupplierPayable;
use App\Domain\Supplier\Actions\WithdrawSupplierCommitment;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Exceptions\SupplierPayableSettlementRefused;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Feedback\BulkActionToast;
use App\Support\Search\Search;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Staff visibility into every Supplier payable, and its settlement (D25,
 * P13-22/P13-23).
 *
 * Viewing and settlement are deliberately separate permission strings —
 * `supplier_payable.view` and `supplier_payable.approve` — so a role can see
 * what is owed to Suppliers without holding the right to move money for it.
 * The settlement routes sit behind `RequirePassword`; reaching this
 * controller's `settle()`/`bulkSettle()` is the confirmation itself, the
 * same convention every other money-moving admin action in this application
 * already follows.
 */
class SupplierPayableController extends Controller
{
    public function __construct(protected SupplierPayableBreakdowns $breakdowns) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', SupplierPayable::class);

        $payables = SupplierPayable::query()
            ->with(['supplier:id,public_id,business_name', 'order:id,reference', 'stockOrder:id,reference'])
            ->when($request->filled('supplier'), fn ($q) => $q->whereHas('supplier', fn ($s) => $s->where('public_id', $request->string('supplier')->toString())))
            // An order reference however it is typed: with or without its dashes, or part of it.
            ->when($request->filled('order'), fn ($q) => $q->whereHas('order', fn ($o) => Search::in($o, $request->string('order')->toString(), [Search::code('orders.reference')])))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('currency'), fn ($q) => $q->where('currency_code', $request->string('currency')->toString()))
            ->when($request->filled('date_from'), fn ($q) => $q->where('created_at', '>=', $request->date('date_from')))
            ->when($request->filled('date_to'), fn ($q) => $q->where('created_at', '<=', $request->date('date_to')?->endOfDay()))
            ->tap(fn ($query) => Search::in($query, $request->string('search')->toString(), [
                Search::code('supplier_payables.reference'),
                Search::code('supplier_payables.settlement_reference'),
                Search::related('supplier_payables.order_id', Order::query()->select('orders.id'), [Search::code('orders.reference')]),
                Search::related('supplier_payables.supplier_fulfilment_commitment_id', SupplierFulfilmentCommitment::query()->select('supplier_fulfilment_commitments.id'), [Search::code('supplier_fulfilment_commitments.reference')]),
                Search::vendor('supplier_payables.supplier_id'),
            ]))
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        $this->breakdowns->prepare($payables->items());

        $user = $request->user();

        return Inertia::render('admin/supplier-payables/index', [
            'payables' => $payables->through(fn (SupplierPayable $payable) => $this->row($payable)),
            'statuses' => array_map(
                fn (PayableStatus $case) => ['value' => $case->value, 'label' => $case->label()],
                PayableStatus::cases(),
            ),
            'can' => [
                // Not `Gate::allows('settle', SupplierPayable::class)` — the
                // policy method is typed to a real instance, and a class
                // string in its place would throw rather than refuse. Asked
                // for directly instead, exactly the permission `settle()`
                // itself wraps.
                'settle' => $user !== null && $user->can(PermissionCatalogue::name(PermissionModule::SupplierPayable, PermissionAction::Approve)),
            ],
        ]);
    }

    public function show(Request $request, SupplierPayable $payable): Response
    {
        Gate::authorize('view', $payable);

        $payable->load(['supplier:id,public_id,business_name', 'order:id,reference', 'orderItem:id,product_name,variant_label', 'stockOrder:id,reference', 'offer.product', 'offer.variant.values', 'reversals', 'statusHistory.changedBy']);

        return Inertia::render('admin/supplier-payables/show', [
            'payable' => [
                ...$this->row($payable),
                ...$payable->suppliedItem(),
                'breakdown' => $this->breakdowns->of($payable)->toArray(),
                'approved_quantity' => $payable->approvedQuantity(),
                'purchase_invoice' => $payable->purchaseInvoice === null ? null : [
                    'id' => $payable->purchaseInvoice->public_id,
                    'number' => $payable->purchaseInvoice->number,
                ],
                'left_quantity' => $payable->quantity - $payable->reversedQuantity(),
                'reversals' => $payable->reversals->map(fn ($reversal) => [
                    'kind' => $reversal->kind->value,
                    'kind_label' => __('supplier.payables.reversal_kinds.'.$reversal->kind->value),
                    'quantity' => $reversal->quantity,
                    'amount' => $reversal->amount->jsonSerialize(),
                    'reason' => $reversal->reason,
                    'wallet_reference' => $reversal->settlement_reversal_reference,
                    'created_at' => $reversal->created_at->toIso8601String(),
                ])->all(),
                'history' => $payable->statusHistory->map(fn ($change) => [
                    'previous_status' => $change->previous_status?->label(),
                    'new_status' => $change->new_status->label(),
                    'reason' => WithdrawSupplierCommitment::inWords($change->reason),
                    'changed_by' => $change->changedBy?->name,
                    'changed_at' => $change->changed_at->toIso8601String(),
                ])->all(),
            ],
            'can' => [
                'settle' => Gate::allows('settle', $payable),
                // Units can be claimed back only once the vendor was paid for them (D131).
                // Never earned yet: cancelled with the vendor order behind it (D131).
                'cancel' => Gate::allows('settle', $payable)
                    && in_array($payable->status, [PayableStatus::Pending, PayableStatus::OnHold], true),
                'claim' => Gate::allows('settle', $payable)
                    && $payable->settled_at !== null
                    && $payable->quantity > $payable->reversedQuantity(),
            ],
        ]);
    }

    public function settle(Request $request, SupplierPayable $payable, SettleSupplierPayable $settle): RedirectResponse
    {
        Gate::authorize('settle', $payable);

        /** @var User $user */
        $user = $request->user();

        try {
            $settle->handle($payable, $user->id);
        } catch (SupplierPayableSettlementRefused $exception) {
            return back()->withErrors(['settlement' => $exception->getMessage()]);
        }

        return back()->with('success', __('supplier.admin.payables.settled'));
    }

    /**
     * Take units back off a paid vendor payable, out of the vendor's wallet (D131).
     */
    public function claim(Request $request, SupplierPayable $payable, ClaimBackFromSupplierPayable $claim): RedirectResponse
    {
        Gate::authorize('settle', $payable);

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:1000'],
            'request_key' => ['nullable', 'string', 'max:64'],
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $claim->handle($payable, $user, (int) $validated['quantity'], $validated['reason'], $validated['request_key'] ?? null);
        } catch (AuthorizationException) {
            abort(403);
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['quantity' => $exception->getMessage()]);
        }

        return back()->with('success', __('supplier.admin.payables.claim.done'));
    }

    /**
     * Cancel a payable that was never earned, with the vendor order behind it (D131).
     */
    public function cancel(Request $request, SupplierPayable $payable, CancelSupplierPayableByStaff $cancel): RedirectResponse
    {
        Gate::authorize('settle', $payable);

        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        /** @var User $user */
        $user = $request->user();

        try {
            $cancel->handle($payable, $user, $validated['reason']);
        } catch (AuthorizationException) {
            abort(403);
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['reason' => $exception->getMessage()]);
        }

        return back()->with('success', __('supplier.admin.payables.cancel.done'));
    }

    public function bulkSettle(Request $request, BulkSettleSupplierPayables $bulk): RedirectResponse
    {
        // Not `Gate::authorize('settle', SupplierPayable::class)` — the
        // policy method is typed to a real instance, and a class string in
        // its place would be a TypeError, not a refusal. `settle()` never
        // actually reads the instance it is handed (the same shape
        // `viewAny()` already has), so the permission check it wraps is
        // asked for directly here instead.
        Gate::authorize('viewAny', SupplierPayable::class);

        /** @var User $user */
        $user = $request->user();

        abort_unless(
            $user->can(PermissionCatalogue::name(PermissionModule::SupplierPayable, PermissionAction::Approve)),
            403,
        );

        $validated = $request->validate([
            'payables' => ['required', 'array', 'min:1', 'max:100'],
            'payables.*' => ['required', 'string'],
        ]);

        $payables = SupplierPayable::query()->whereIn('public_id', $validated['payables'])->get();

        $results = $bulk->handle($payables, $user->id);

        $refused = array_values(array_filter($results, fn (array $result) => ! $result['ok']));
        $already = count(array_filter($results, fn (array $result) => $result['already']));

        Inertia::flash('toast', BulkActionToast::make(
            'supplier.admin.payables.bulk_settled',
            count($results) - count($refused) - $already,
            $already,
            array_map(fn (array $result) => ['name' => $result['reference'], 'reason' => (string) $result['message']], $refused),
        ));

        return back()->with('bulk_result', [
            'succeeded' => count($results) - count($refused),
            'refused' => array_map(fn (array $result) => ['reference' => $result['reference'], 'reason' => $result['message']], $refused),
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
            'supplier' => $payable->supplier->business_name,
            // A stock order Banij placed for its own warehouse has no order (D131).
            'order_reference' => $payable->order->reference ?? $payable->stockOrder?->reference,
            'is_stock_order' => $payable->supplier_fulfilment_commitment_id !== null,
            'quantity' => $payable->quantity,
            'supplier_rate' => $payable->supplier_rate->jsonSerialize(),
            'gross_amount' => $payable->gross_amount->jsonSerialize(),
            // What the vendor gets: after what was taken off and the Platform fee (D140).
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
