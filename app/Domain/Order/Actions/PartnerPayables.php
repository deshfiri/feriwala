<?php

namespace App\Domain\Order\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Enums\PartnerPayableStatus;
use App\Domain\Order\Exceptions\PartnerDueRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\PartnerPayableEntry;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerDirection;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Exceptions\WalletOperationRefused;
use App\Domain\Wallet\Models\LedgerEntry;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\WalletService;
use App\Models\User;
use App\Notifications\Wallet\PartnerPayableUpdated;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * What Partners owe Banij — for storefront sales that came to less than the
 * product's wholesale price (D72), and dues Banij adds by hand (D122) — raised,
 * recovered and undone, here and nowhere else.
 *
 *   - **Raised** once per order, when its profit would have been credited, or by
 *     staff for a Partner, with a reason, once per click. What the wallet can pay
 *     is taken at once; the rest waits.
 *   - **Recovered** as money arrives, whole or in part, never more than is owed
 *     and never more than may be spent: money reserved, held or kept as a
 *     deposit is not touched, and no balance ever goes below zero.
 *   - **Undone** when the sale is: what was never taken is let go, and what was
 *     taken goes back as the kind of money it was. A due added by hand is only
 *     ever lowered or cancelled by staff, and only what is still owed: what was
 *     taken stays taken.
 *
 * Every step locks the payable and then the wallet, writes one append-only entry
 * with its wallet transaction, and carries a key made of the payable and the
 * entry's own number, so two sweeps, a credit and a click meeting take it once.
 */
class PartnerPayables
{
    public function __construct(
        protected WalletService $wallets,
        protected OpenWallet $openWallet,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * Inside the caller's transaction, with the order locked.
     *
     * @param  array{lines: list<array<string, mixed>>, breakdown?: array<string, mixed>}  $details
     */
    public function raise(Order $order, Money $amount, array $details): PartnerPayable
    {
        $existing = PartnerPayable::query()->where('order_id', $order->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        $payable = PartnerPayable::create([
            'business_account_id' => $order->business_account_id,
            'order_id' => $order->id,
            'kind' => PartnerPayable::WHOLESALE_SHORTFALL,
            'status' => PartnerPayableStatus::Pending,
            'currency_code' => $amount->currency->value,
            'original_amount' => $amount,
            'recovered_amount' => Money::zero($amount->currency),
            'reversed_amount' => Money::zero($amount->currency),
            'details' => $details,
        ]);

        $this->record($payable, 'partner_payable.raised', $amount);
        $this->tell($payable, PartnerPayableUpdated::RAISED, $amount);
        $this->recover($payable);

        return $payable->refresh();
    }

    /**
     * A due Banij adds for a Partner by hand (D122). The same click twice adds
     * it once: the second finds the first by its key.
     */
    public function raiseManual(BusinessAccount $account, Money $amount, string $reason, ?string $staffReference, User $actor, string $idempotencyKey): PartnerPayable
    {
        if (! $amount->isPositive()) {
            throw PartnerDueRefused::because(__('payables.manual.errors.amount'));
        }

        $payable = $this->database->transaction(function () use ($account, $amount, $reason, $staffReference, $actor, $idempotencyKey): PartnerPayable {
            $existing = PartnerPayable::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                return $existing;
            }

            $payable = PartnerPayable::create([
                'business_account_id' => $account->id,
                'order_id' => null,
                'kind' => PartnerPayable::MANUAL_DUE,
                'status' => PartnerPayableStatus::Pending,
                'currency_code' => $amount->currency->value,
                'original_amount' => $amount,
                'recovered_amount' => Money::zero($amount->currency),
                'reversed_amount' => Money::zero($amount->currency),
                'details' => ['lines' => []],
                'reason' => $reason,
                'staff_reference' => $staffReference,
                'raised_by_id' => $actor->id,
                'idempotency_key' => $idempotencyKey,
            ]);

            $this->record($payable, 'partner_payable.manual_raised', $amount, $actor, $reason);
            $this->tell($payable, PartnerPayableUpdated::RAISED, $amount);

            return $payable;
        });

        // Taken after it is written, under its own lock, as every credit takes it.
        $this->recover($payable);

        return $payable->refresh();
    }

    /**
     * Staff lowering what is still owed on a due they added (D122): to nothing
     * cancels the rest. Only ever less, and only what was never taken; what was
     * taken stays taken.
     *
     * @param  Money  $remaining  what is to be owed from now on
     * @return Money what was let go
     */
    public function lower(PartnerPayable $payable, Money $remaining, string $reason, User $actor): Money
    {
        return $this->database->transaction(function () use ($payable, $remaining, $reason, $actor): Money {
            $locked = PartnerPayable::query()->lockForUpdate()->findOrFail($payable->id);

            if (! $locked->isManual()) {
                throw PartnerDueRefused::because(__('payables.manual.errors.not_manual'));
            }

            if (! $locked->status->isOwed() || ! $locked->remaining()->isPositive()) {
                throw PartnerDueRefused::because(__('payables.manual.errors.nothing_owed'));
            }

            if ($remaining->currency !== $locked->remaining()->currency || $remaining->isNegative() || ! $locked->remaining()->greaterThan($remaining)) {
                throw PartnerDueRefused::because(__('payables.manual.errors.not_less', ['amount' => $locked->remaining()->format()]));
            }

            $letGo = $locked->remaining()->minus($remaining);
            $cancelled = $remaining->isZero();

            $this->enter($locked, PartnerPayableEntry::REVERSED, $letGo, $this->key($locked), null, PartnerPayableEntry::BY_STAFF, $actor, $reason);
            $locked->forceFill(['reversed_amount' => $locked->reversed_amount->plus($letGo)]);
            $this->settle($locked);
            $this->record($locked, $cancelled ? 'partner_payable.manual_cancelled' : 'partner_payable.manual_lowered', $letGo, $actor, $reason);
            $this->tell($locked, PartnerPayableUpdated::REVERSED, $letGo);

            return $letGo;
        });
    }

    /**
     * Take what the wallet can pay of it now.
     *
     * @param  User|null  $actor  the Partner, when they asked for it
     * @return Money what this call took
     */
    public function recover(PartnerPayable $payable, ?User $actor = null): Money
    {
        return $this->database->transaction(function () use ($payable, $actor): Money {
            $locked = PartnerPayable::query()->lockForUpdate()->findOrFail($payable->id);
            $zero = Money::zero($locked->original_amount->currency);

            if (! $locked->status->isOwed()) {
                return $zero;
            }

            /** @var Wallet|null $wallet */
            $wallet = Wallet::query()->where('business_account_id', $locked->business_account_id)->lockForUpdate()->first();
            $spendable = $wallet?->usableBalance();

            if ($wallet === null || $spendable === null || $spendable->currency !== $zero->currency || ! $spendable->isPositive()) {
                return $zero;
            }

            $amount = $locked->remaining()->greaterThan($spendable) ? $spendable : $locked->remaining();
            $key = $this->key($locked);

            try {
                $transaction = $this->wallets->debit(
                    $wallet,
                    $locked->isManual() ? LedgerTransactionType::ManualDueDebit : LedgerTransactionType::PartnerPayableDebit,
                    $amount,
                    new PostingContext(
                        source: 'partner_payable',
                        description: $locked->isManual()
                            ? __('payables.ledger.manual_recovered', ['reference' => $locked->reference])
                            : __('payables.ledger.recovered', ['reference' => $locked->reference, 'order' => $locked->order?->reference]),
                        idempotencyKey: $key,
                        userId: $actor?->id,
                    ),
                );
            } catch (WalletOperationRefused) {
                // Stopped for a reason of its own: it stays owed, and is tried again.
                return $zero;
            }

            $this->enter($locked, PartnerPayableEntry::RECOVERED, $amount, $key, $transaction->id, $actor === null ? PartnerPayableEntry::AUTOMATIC : PartnerPayableEntry::BY_PARTNER, $actor);
            $locked->forceFill(['recovered_amount' => $locked->recovered_amount->plus($amount)]);
            $this->settle($locked);
            $this->record($locked, 'partner_payable.recovered', $amount, $actor);
            $this->tell($locked, $locked->status === PartnerPayableStatus::Paid ? PartnerPayableUpdated::SETTLED : PartnerPayableUpdated::PARTLY_RECOVERED, $amount);

            return $amount;
        });
    }

    /**
     * The Partner paying what they owe from their wallet: one payable, or all of
     * them, oldest first.
     *
     * @return Money what was taken
     */
    public function settleFromWallet(User $actor, int $accountId, ?PartnerPayable $only = null): Money
    {
        $taken = Money::zero(Currency::base());
        $owed = PartnerPayable::query()
            ->owed()
            ->where('business_account_id', $accountId)
            ->when($only !== null, fn ($query) => $query->whereKey($only?->id))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($owed as $payable) {
            $taken = $taken->plus($this->recover($payable, $actor));
        }

        return $taken;
    }

    /**
     * The sale changed after it was raised: units came back, or it was cancelled.
     * Only ever less is owed than was: a payable is never raised twice, and a
     * later price change never touches it.
     *
     * Inside the caller's transaction, with the order locked.
     *
     * @param  Money  $owed  what the sale as it now stands leaves owing
     */
    public function follow(Order $order, Money $owed, string $reason): void
    {
        $payable = PartnerPayable::query()->where('order_id', $order->id)->lockForUpdate()->first();

        if ($payable === null || $payable->status === PartnerPayableStatus::Reversed) {
            return;
        }

        $standing = $payable->original_amount->minus($payable->reversed_amount);

        if (! $standing->greaterThan($owed)) {
            return;
        }

        $undo = $standing->minus($owed);
        $untaken = $payable->remaining();
        $letGo = $undo->greaterThan($untaken) ? $untaken : $undo;
        $giveBack = $undo->minus($letGo);

        if ($letGo->isPositive()) {
            $this->enter($payable, PartnerPayableEntry::REVERSED, $letGo, $this->key($payable), null, null, null, $reason);
            $payable->forceFill(['reversed_amount' => $payable->reversed_amount->plus($letGo)]);
        }

        if ($giveBack->isPositive()) {
            $this->giveBack($payable, $giveBack, $reason);
            $payable->forceFill([
                'recovered_amount' => $payable->recovered_amount->minus($giveBack),
                'reversed_amount' => $payable->reversed_amount->plus($giveBack),
            ]);
        }

        $this->settle($payable);
        $this->record($payable, 'partner_payable.reversed', $undo, null, $reason);
        $this->tell($payable, PartnerPayableUpdated::REVERSED, $undo);
    }

    /**
     * Money taken for it goes back as the kinds it was taken from: what could be
     * withdrawn first, never more of it than was taken and is not back yet, and
     * the rest as credit that can be spent here.
     */
    protected function giveBack(PartnerPayable $payable, Money $amount, string $reason): void
    {
        $wallet = $this->openWallet->handle($payable->businessAccount, $amount->currency);
        $entries = $payable->entries()->with('walletTransaction')->whereIn('type', [PartnerPayableEntry::RECOVERED, PartnerPayableEntry::RETURNED])->get();
        $withdrawableOut = Money::zero($amount->currency);

        foreach ($entries as $entry) {
            $platform = $entry->walletTransaction->platform_credit_amount ?? Money::zero($amount->currency);
            $withdrawable = $entry->amount->minus($platform);
            $withdrawableOut = $entry->type === PartnerPayableEntry::RECOVERED ? $withdrawableOut->plus($withdrawable) : $withdrawableOut->minus($withdrawable);
        }

        $asWithdrawable = $amount->greaterThan($withdrawableOut) ? $withdrawableOut : $amount;
        $taken = $entries->last(fn (PartnerPayableEntry $entry) => $entry->type === PartnerPayableEntry::RECOVERED);
        $corrects = $taken === null ? null : LedgerEntry::query()->where('wallet_transaction_id', $taken->wallet_transaction_id)->value('id');

        foreach ([[BalanceType::Withdrawable, $asWithdrawable], [BalanceType::PlatformCredit, $amount->minus($asWithdrawable)]] as [$kind, $share]) {
            if (! $share->isPositive()) {
                continue;
            }

            $key = $this->key($payable);
            $transaction = $this->wallets->credit(
                $wallet,
                LedgerTransactionType::ReturnAdjustment,
                $share,
                new PostingContext(
                    source: 'partner_payable',
                    description: __('payables.ledger.returned', ['reference' => $payable->reference, 'order' => $payable->order?->reference]),
                    idempotencyKey: $key,
                    reason: $reason,
                    direction: LedgerDirection::Credit,
                    correctsLedgerEntryId: $corrects,
                ),
                $kind,
            );
            $this->enter($payable, PartnerPayableEntry::RETURNED, $share, $key, $transaction->id, null, null, $reason);
        }
    }

    /** Where it stands follows from its figures, as the database checks. */
    protected function settle(PartnerPayable $payable): void
    {
        $to = match (true) {
            $payable->reversed_amount->equals($payable->original_amount) => PartnerPayableStatus::Reversed,
            ! $payable->remaining()->isPositive() => PartnerPayableStatus::Paid,
            $payable->recovered_amount->isPositive() => PartnerPayableStatus::PartiallyPaid,
            default => PartnerPayableStatus::Pending,
        };

        if ($payable->status !== $to) {
            $payable->transitionTo($to);
        }

        $payable->forceFill([
            'settled_at' => $to === PartnerPayableStatus::Paid ? ($payable->settled_at ?? CarbonImmutable::now()) : null,
            'reversed_at' => $to === PartnerPayableStatus::Reversed ? CarbonImmutable::now() : null,
        ])->save();
    }

    protected function enter(PartnerPayable $payable, string $type, Money $amount, string $key, ?int $transactionId, ?string $method, ?User $actor, ?string $reason = null): void
    {
        $payable->entries()->create([
            'type' => $type,
            'method' => $method,
            'currency_code' => $amount->currency->value,
            'amount' => $amount,
            'wallet_transaction_id' => $transactionId,
            'actor_id' => $actor?->id,
            'reason' => $reason,
            'idempotency_key' => $key,
            'created_at' => CarbonImmutable::now(),
        ]);
    }

    /** The next entry's own key. The payable is locked, so nobody else can be writing it. */
    protected function key(PartnerPayable $payable): string
    {
        return 'partner-payable:'.$payable->public_id.':'.($payable->entries()->count() + 1);
    }

    protected function record(PartnerPayable $payable, string $action, Money $amount, ?User $actor = null, ?string $reason = null): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor?->id,
            actorType: $actor === null ? 'system' : 'user',
            auditableType: PartnerPayable::class,
            auditableId: $payable->id,
            after: [
                'reference' => $payable->reference,
                'kind' => $payable->kind,
                'order' => $payable->order?->reference,
                'staff_reference' => $payable->staff_reference,
                'amount' => $amount->toDecimal(),
                'remaining' => $payable->remaining()->toDecimal(),
                'status' => $payable->status->value,
            ],
            reason: $reason,
            accountId: $payable->business_account_id,
            module: 'wallet',
        ));
    }

    /** Told once it commits; a missed notice never undoes what it was about. */
    protected function tell(PartnerPayable $payable, string $outcome, Money $amount): void
    {
        $owner = $payable->businessAccount->owner;

        if (! $owner instanceof User) {
            return;
        }

        $notice = new PartnerPayableUpdated($payable, $outcome, $amount);

        $this->database->connection()->afterCommit(function () use ($owner, $notice): void {
            try {
                $owner->notify($notice);
            } catch (Throwable $throwable) {
                report($throwable);
            }
        });
    }
}
