<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Supplier\Data\SupplierPostingContext;
use App\Domain\Supplier\Enums\PayableChangeSource;
use App\Domain\Supplier\Enums\PayableReversalKind;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPayableReversal;
use App\Domain\Supplier\SupplierWalletService;
use App\Models\User;
use App\Notifications\Supplier\SupplierPayableReversalSettled;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Staff take units back off a vendor payable that was already paid, because
 * the goods turned out faulty or went back to the vendor (D131, release 3).
 *
 * The only way a paid vendor gives money back: a customer return never does.
 * Appends one `vendor_claim` reversal, exactly the units times the agreed rate,
 * and takes that amount out of the vendor's withdrawable money; what the wallet
 * does not hold is recorded as recovery, taken from the vendor's next earnings.
 * The Platform fee on those units is given back first (D140), so the vendor
 * loses what they were paid for them and no more. Never a negative balance,
 * never an edit to the payable. Needs `supplier_payable.approve`, the right to
 * move vendor money, and a reason.
 */
class ClaimBackFromSupplierPayable
{
    public function __construct(
        protected SupplierWalletService $wallets,
        protected OpenSupplierWallet $openWallet,
        protected SettleSupplierPlatformFee $platformFee,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function handle(SupplierPayable $payable, User $actor, int $quantity, string $reason, ?string $requestKey = null): SupplierPayableReversal
    {
        if (! $actor->can(PermissionCatalogue::name(PermissionModule::SupplierPayable, PermissionAction::Approve))) {
            throw new AuthorizationException('Claiming money back from a vendor needs supplier_payable.approve.');
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException(__('supplier.admin.payables.claim.reason_required'));
        }

        $key = 'supplier-payable-claim:'.$payable->public_id.':'.($requestKey ?? (string) Str::ulid());

        $existing = SupplierPayableReversal::query()->where('idempotency_key', $key)->first();

        if ($existing !== null) {
            return $existing;
        }

        return $this->database->transaction(function () use ($payable, $actor, $quantity, $reason, $key) {
            /** @var SupplierPayable $locked */
            $locked = SupplierPayable::query()->lockForUpdate()->findOrFail($payable->id);

            if ($locked->settled_at === null) {
                throw new InvalidArgumentException(__('supplier.admin.payables.claim.not_paid'));
            }

            $left = $locked->quantity - $locked->reversedQuantity();

            if ($quantity < 1 || $quantity > $left) {
                throw new InvalidArgumentException(__('supplier.admin.payables.claim.too_many', ['count' => $left]));
            }

            $amount = $locked->supplier_rate->multipliedBy($quantity);

            $reversal = SupplierPayableReversal::create([
                'supplier_payable_id' => $locked->id,
                'kind' => PayableReversalKind::VendorClaim->value,
                'quantity' => $quantity,
                'amount' => $amount,
                'currency_code' => $locked->currency_code,
                'reason' => $reason,
                'created_by' => $actor->id,
                'idempotency_key' => $key,
                'created_at' => now(),
            ]);

            $wallet = $this->openWallet->handle($locked->supplier, Currency::from($locked->currency_code));
            $walletKey = 'supplier-payable-claim-wallet:'.$reversal->public_id;
            $feeBack = $this->platformFee->handle($locked, $wallet, $reversal)->amount ?? Money::zero($amount->currency);

            $entry = $this->wallets->debitForReversal($wallet, $amount, new SupplierPostingContext(
                source: 'payable_reversal',
                description: "Claimed back on payable {$locked->reference}",
                idempotencyKey: $walletKey,
                reason: $reason,
                supplierPayableId: $locked->id,
                supplierPayableReversalId: $reversal->id,
            ));

            $reversal->forceFill(['settlement_reversal_reference' => $entry->reference])->save();

            $entries = SupplierLedgerEntry::query()->forCommand($walletKey)->get();
            $debited = $entries->reduce(
                fn (Money $sum, SupplierLedgerEntry $each) => $sum->plus($each->debit),
                Money::zero($amount->currency),
            );

            $to = $locked->reversedQuantity() >= $locked->quantity ? PayableStatus::Reversed : PayableStatus::PartiallyReversed;

            if ($locked->status !== $to && $locked->canTransitionTo($to)) {
                $locked->transitionWithHistory(
                    $to,
                    new StatusChange(actorId: $actor->id, reason: $reason),
                    ['source' => PayableChangeSource::Staff],
                );
            }

            $this->audit->handle(new AuditEntry(
                action: 'supplier_payable.claimed_back',
                actorId: $actor->id,
                auditableType: SupplierPayable::class,
                auditableId: $locked->id,
                after: ['quantity' => $quantity, 'amount' => $amount->toDecimal(), 'platform_fee_given_back' => $feeBack->toDecimal(), 'new_status' => $to->value],
                reason: $reason,
                accountId: $locked->supplier_id,
                module: PermissionModule::SupplierPayable->value,
            ));

            $locked->supplier->notify(
                (new SupplierPayableReversalSettled(
                    $locked,
                    $reversal,
                    debited: $debited,
                    recorded: ($entries->last() ?? $entry)->recovery_after->minus(($entries->first() ?? $entry)->recovery_before),
                    feeReturned: $feeBack,
                ))->locale($locked->supplier->locale)
            );

            return $reversal;
        });
    }
}
