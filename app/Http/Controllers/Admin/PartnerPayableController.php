<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Actions\PartnerPayables;
use App\Domain\Order\Enums\PartnerPayableStatus;
use App\Domain\Order\Exceptions\PartnerDueRefused;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Queries\PartnerPayableBook;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use App\Support\Money\Rules\DecimalAmountRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What every Partner owes Banij: for sales below their wholesale price (D72),
 * and dues Banij adds by hand (D122).
 *
 * A sale's payable is raised by the sale, recovered from the wallet and undone
 * with the sale; a due is added here by hand. Either can be adjusted by staff
 * (D126): raised, lowered (giving back what was paid above the new amount), set
 * to nothing, or cancelled for good, each after a breakdown of what it will do.
 * Each takes `wallet.adjust_wallet` and a freshly confirmed password (on the
 * routes), a reason, and goes to the audit log with every figure it moved.
 */
class PartnerPayableController extends Controller
{
    public function __construct(
        protected PartnerPayableBook $book,
        protected PartnerPayables $payables,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', PartnerPayable::class);

        $filters = $this->book->filters($request->query());

        return Inertia::render('admin/partner-payables/index', [
            'payables' => $this->book->paginate(null, $filters),
            'totals' => $this->book->totals(null, $filters),
            'filters' => $filters,
            'statuses' => $this->book->statuses(),
            'can_add' => Gate::allows('raise', PartnerPayable::class),
            // Asked for only when the Add due form opens.
            'partners' => Inertia::optional(fn () => Gate::allows('raise', PartnerPayable::class) ? $this->partners() : []),
        ]);
    }

    public function show(Request $request, PartnerPayable $payable): Response
    {
        Gate::authorize('viewAny', PartnerPayable::class);

        return Inertia::render('admin/partner-payables/show', [
            'payable' => $this->book->detail($payable, forStaff: true),
            'can_adjust' => Gate::allows('adjust', $payable),
        ]);
    }

    /** Add a due for a Partner by hand (D122). */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('raise', PartnerPayable::class);

        $currency = Currency::base();
        $validated = $request->validate([
            'account' => ['required', 'string'],
            'amount' => ['required', new DecimalAmountRule($currency)],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'staff_reference' => ['nullable', 'string', 'max:64'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);

        $account = BusinessAccount::query()->where('public_id', $validated['account'])->first();

        if ($account === null) {
            return back()->withErrors(['account' => __('payables.manual.errors.partner')]);
        }

        try {
            $payable = $this->payables->raiseManual(
                $account,
                DecimalAmount::parse($validated['amount'], $currency),
                trim($validated['reason']),
                filled($validated['staff_reference'] ?? null) ? trim((string) $validated['staff_reference']) : null,
                $this->actor($request),
                $validated['idempotency_key'],
            );
        } catch (PartnerDueRefused $refused) {
            return back()->withErrors(['amount' => $refused->getMessage()]);
        }

        return to_route('admin.partner-payables.show', $payable->public_id)
            ->with('success', __('payables.manual.flash.added', ['reference' => $payable->reference, 'amount' => $payable->original_amount->format()]));
    }

    /**
     * What an adjustment would do, for the form to show before anything is
     * done (D126). Writes nothing; the figures are the ones the adjustment
     * then uses.
     */
    public function preview(Request $request, PartnerPayable $payable): JsonResponse
    {
        Gate::authorize('adjust', $payable);

        $currency = Currency::from($payable->currency_code);
        $validated = $request->validate([
            'cancel' => ['sometimes', 'boolean'],
            'amount' => ['required_unless:cancel,true', 'nullable', new DecimalAmountRule($currency)],
        ]);
        $cancel = (bool) ($validated['cancel'] ?? false);

        try {
            $plan = $this->payables->plan($payable, $cancel ? Money::zero($currency) : DecimalAmount::parse((string) $validated['amount'], $currency), $cancel);
        } catch (PartnerDueRefused $refused) {
            return response()->json(['valid' => false, 'message' => $refused->getMessage()]);
        }

        if (! $cancel && $plan['amount_after']->equals($plan['amount_before'])) {
            return response()->json(['valid' => false, 'message' => __('payables.adjust.errors.same', ['amount' => $plan['amount_before']->format()])]);
        }

        return response()->json([
            'valid' => true,
            'preview' => [
                ...array_map(fn (mixed $value) => $value instanceof Money ? $value->jsonSerialize() : $value, array_diff_key($plan, ['status_after' => true])),
                'status_after' => $plan['status_after']->value,
                'status_after_label' => $plan['status_after'] === PartnerPayableStatus::Reversed ? __('payables.adjust.zero_status') : $plan['status_after']->label(),
                'status_after_tone' => $plan['status_after']->tone(),
            ],
        ]);
    }

    /** Set any payable to a new amount (D126): raised, lowered or to nothing. */
    public function adjust(Request $request, PartnerPayable $payable): RedirectResponse
    {
        Gate::authorize('adjust', $payable);

        $currency = Currency::from($payable->currency_code);
        $validated = $request->validate([
            'amount' => ['required', new DecimalAmountRule($currency)],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);

        $amount = DecimalAmount::parse($validated['amount'], $currency);

        try {
            $adjustment = $this->payables->adjust($payable, $amount, trim($validated['reason']), $this->actor($request), $validated['idempotency_key']);
        } catch (PartnerDueRefused $refused) {
            return back()->withErrors(['amount' => $refused->getMessage()]);
        }

        return back()->with('success', $adjustment->refunded->isPositive()
            ? __('payables.adjust.flash.adjusted_refunded', ['amount' => $amount->format(), 'refund' => $adjustment->refunded->format()])
            : __('payables.adjust.flash.adjusted', ['amount' => $amount->format()]));
    }

    /** Cancel any payable for good (D126): everything paid goes back to the wallet. */
    public function cancel(Request $request, PartnerPayable $payable): RedirectResponse
    {
        Gate::authorize('adjust', $payable);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'uuid'],
        ]);

        try {
            $adjustment = $this->payables->adjust($payable, Money::zero(Currency::from($payable->currency_code)), trim($validated['reason']), $this->actor($request), $validated['idempotency_key'], cancel: true);
        } catch (PartnerDueRefused $refused) {
            return back()->withErrors(['reason' => $refused->getMessage()]);
        }

        return back()->with('success', __('payables.adjust.flash.cancelled', ['refund' => $adjustment->refunded->format()]));
    }

    /**
     * Every Partner a due can be added for, to choose from: by name, or by their
     * Partner ID.
     *
     * @return list<array{id: string, label: string, note: string|null, words: list<string>}>
     */
    protected function partners(): array
    {
        return array_values(BusinessAccount::query()
            ->orderBy('name')
            ->get(['id', 'public_id', 'name', 'partner_number'])
            ->map(fn (BusinessAccount $account) => [
                'id' => $account->public_id,
                'label' => (string) ($account->name ?: $account->partner_number),
                'note' => $account->partner_number,
                'words' => $account->partner_number === null ? [] : [$account->partner_number],
            ])
            ->all());
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
