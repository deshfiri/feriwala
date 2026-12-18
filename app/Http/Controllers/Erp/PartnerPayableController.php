<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Actions\PartnerPayables;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Queries\PartnerOwed;
use App\Domain\Order\Queries\PartnerPayableBook;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What the Partner owes Banij for sales below their wholesale price (D72), and
 * paying it.
 *
 * Self-scoped like the rest of the wallet: a record is looked for among this
 * account's own, so anybody else's is not found (§31.3). Paying online is adding
 * money to the wallet: what is owed is taken from it the moment it arrives.
 */
class PartnerPayableController extends Controller
{
    use ResolvesBusinessAccount;

    public function __construct(
        protected PartnerPayableBook $book,
        protected PartnerOwed $owed,
    ) {}

    public function index(Request $request): Response
    {
        $account = $this->businessAccountFor($request);
        $filters = $this->book->filters($request->query());

        return Inertia::render('wallet/payables', [
            'payables' => $this->book->paginate($account->id, $filters),
            'totals' => $this->book->totals($account->id, $filters),
            'filters' => $filters,
            'statuses' => $this->book->statuses(),
            // One "Pay now" for everything owed: the wallet first, the rest online.
            'pay_url' => $this->owed->forPayNow($account, $request->user('web'))['pay_url'],
        ]);
    }

    public function show(Request $request, string $payable): Response
    {
        $account = $this->businessAccountFor($request);
        $record = $this->find($account, $payable);

        return Inertia::render('wallet/payable', [
            'payable' => $this->book->detail($record, forStaff: false),
            'settle' => $this->settle($request, $account, $record),
        ]);
    }

    /**
     * Pay from the wallet now: one record, or everything owed, oldest first. It
     * takes what may be spent and no more; the rest stays owed.
     */
    public function pay(Request $request, PartnerPayables $payables, ?string $payable = null): RedirectResponse
    {
        $account = $this->businessAccountFor($request);
        $only = $payable === null ? null : $this->find($account, $payable);
        $any = $only ?? PartnerPayable::query()->owed()->where('business_account_id', $account->id)->oldest('id')->first();

        if ($any === null) {
            throw ValidationException::withMessages(['payable' => __('payables.errors.nothing_owed')]);
        }

        Gate::authorize('settle', $any);

        /** @var User $person */
        $person = $request->user();
        $taken = $payables->settleFromWallet($person, $account->id, $only);

        if (! $taken->isPositive()) {
            throw ValidationException::withMessages([
                'payable' => $any->refresh()->status->isOwed() ? __('payables.errors.wallet_empty') : __('payables.errors.nothing_owed'),
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('payables.flash.paid', ['amount' => $taken->format()])]);

        return back();
    }

    /**
     * How it can be paid, or null when nothing is owed or this person may not.
     *
     * @return array{url: string, due: array<string, mixed>, from_wallet: array<string, mixed>|null, top_up: array<string, mixed>|null}|null
     */
    protected function settle(Request $request, BusinessAccount $account, ?PartnerPayable $only): ?array
    {
        $any = $only ?? PartnerPayable::query()->owed()->where('business_account_id', $account->id)->first();

        if ($any === null || ! $any->status->isOwed() || $request->user()?->can('settle', $any) !== true) {
            return null;
        }

        $wallet = WalletPaymentMethod::walletFor($account);
        $due = $only?->remaining() ?? $this->owed->payables($account->id, $any->original_amount->currency);
        $usable = WalletPaymentMethod::spendable($account, $due);

        return [
            'url' => $only === null ? route('wallet.payables.pay-all') : route('wallet.payables.pay', $only->public_id),
            'due' => $due->jsonSerialize(),
            // What paying from the wallet would take now; null when it holds nothing to spend.
            'from_wallet' => $usable?->isPositive() === true ? ($due->greaterThan($usable) ? $usable : $due)->jsonSerialize() : null,
            'top_up' => $wallet === null ? null : ($this->owed->forWallet($account, $wallet)['top_up'] ?? null),
        ];
    }

    protected function find(BusinessAccount $account, string $payable): PartnerPayable
    {
        return PartnerPayable::query()
            ->where('business_account_id', $account->id)
            ->where('public_id', $payable)
            ->firstOrFail();
    }
}
