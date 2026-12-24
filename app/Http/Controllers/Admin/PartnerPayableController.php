<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Actions\PartnerPayables;
use App\Domain\Order\Exceptions\PartnerDueRefused;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Queries\PartnerPayableBook;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use App\Support\Money\Rules\DecimalAmountRule;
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
 * with the sale, so there is nothing about it for a person to change. A due
 * added by hand is the one a person decides: added for any Partner with a
 * reason, then only lowered or cancelled, and only what is still owed. Each of
 * those takes `wallet.adjust_wallet` and a freshly confirmed password (on the
 * routes), and goes to the audit log with the reason.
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
            'can_lower' => Gate::allows('lower', $payable),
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

    /** Lower what is still owed on a due Banij added (D122). */
    public function lower(Request $request, PartnerPayable $payable): RedirectResponse
    {
        Gate::authorize('lower', $payable);

        $currency = Currency::from($payable->currency_code);
        $validated = $request->validate([
            'remaining' => ['required', new DecimalAmountRule($currency)],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        $remaining = DecimalAmount::parse($validated['remaining'], $currency);

        if ($remaining->isZero()) {
            return back()->withErrors(['remaining' => __('payables.manual.errors.use_cancel')]);
        }

        try {
            $this->payables->lower($payable, $remaining, trim($validated['reason']), $this->actor($request));
        } catch (PartnerDueRefused $refused) {
            return back()->withErrors(['remaining' => $refused->getMessage()]);
        }

        return back()->with('success', __('payables.manual.flash.lowered', ['amount' => $remaining->format()]));
    }

    /** Cancel what is still owed on a due Banij added (D122). What was taken stays taken. */
    public function cancel(Request $request, PartnerPayable $payable): RedirectResponse
    {
        Gate::authorize('lower', $payable);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        try {
            $letGo = $this->payables->lower($payable, Money::zero(Currency::from($payable->currency_code)), trim($validated['reason']), $this->actor($request));
        } catch (PartnerDueRefused $refused) {
            return back()->withErrors(['reason' => $refused->getMessage()]);
        }

        return back()->with('success', __('payables.manual.flash.cancelled', ['amount' => $letGo->format()]));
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
