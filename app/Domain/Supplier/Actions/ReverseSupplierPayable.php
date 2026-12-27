<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Actions\ReceiveReturnedItems;
use App\Domain\Order\Models\OrderReturnItem;
use App\Domain\Supplier\Data\SupplierPostingContext;
use App\Domain\Supplier\Enums\PayableChangeSource;
use App\Domain\Supplier\Enums\PayableReversalKind;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\Models\SupplierPayableReversal;
use App\Domain\Supplier\SupplierWalletService;
use App\Notifications\Supplier\SupplierPayableReversalSettled;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The compensating record for goods that came back against a Supplier's
 * payable (D25, P13-22/P13-25).
 *
 * **Never edits the payable.** A return or refund appends one
 * {@see SupplierPayableReversal} row, exactly `$quantity` at the payable's own
 * Supplier Rate — the database refuses anything else, and refuses reversals
 * that together would exceed the original payable, so several partial returns
 * can never over-reverse it. Called from
 * {@see ReceiveReturnedItems} once a Supplier-backed
 * line's goods are taken back into Supplier stock; a line with no Supplier
 * payable — because it was never Supplier-backed — is simply left alone.
 *
 * **If the payable had already been settled**, this also claws the amount
 * back from the Supplier's wallet (P13-25): debited from whatever is
 * available, with the rest raised as `recovery` — never a negative balance,
 * never an unrecorded shortfall. The Platform fee on those goods is given back
 * first (D140). A payable reversed before it was ever settled moves no money;
 * the wallet does not exist for it to move.
 */
class ReverseSupplierPayable
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected SupplierWalletService $wallets,
        protected OpenSupplierWallet $openWallet,
        protected SettleSupplierPlatformFee $platformFee,
    ) {}

    public function handle(OrderReturnItem $returnItem, int $quantity, string $reason): ?SupplierPayableReversal
    {
        /** @var SupplierPayable|null $payable */
        $payable = SupplierPayable::query()->where('order_item_id', $returnItem->order_item_id)->first();

        // A vendor paid on Banij's approval keeps that pay whatever the
        // customer sends back: the goods were Banij's by then (D131).
        if ($payable === null || $quantity <= 0 || $payable->isPaidOnApproval()) {
            return null;
        }

        $key = 'supplier-payable-reversal:'.$returnItem->public_id;
        $existing = $this->byKey($key);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return $this->database->transaction(function () use ($payable, $returnItem, $quantity, $reason, $key) {
                /** @var SupplierPayable $locked */
                $locked = SupplierPayable::query()->lockForUpdate()->findOrFail($payable->id);

                // Captured before anything else changes: whether this payable
                // had already paid into the Supplier's wallet, which is what
                // decides whether this reversal has to claw money back.
                $wasSettled = $locked->settled_at !== null;

                $amount = $locked->supplier_rate->multipliedBy($quantity);

                $reversal = SupplierPayableReversal::create([
                    'supplier_payable_id' => $locked->id,
                    'kind' => PayableReversalKind::CustomerReturn->value,
                    'order_return_item_id' => $returnItem->id,
                    'quantity' => $quantity,
                    'amount' => $amount,
                    'currency_code' => $locked->currency_code,
                    'reason' => $reason,
                    'idempotency_key' => $key,
                    'created_at' => now(),
                ]);

                if ($wasSettled) {
                    $wallet = $this->openWallet->handle($locked->supplier, Currency::from($locked->currency_code));

                    $walletKey = 'supplier-payable-reversal-wallet:'.$returnItem->public_id;
                    $feeBack = $this->platformFee->handle($locked, $wallet, $reversal)->amount ?? Money::zero($amount->currency);

                    $entry = $this->wallets->debitForReversal($wallet, $amount, new SupplierPostingContext(
                        source: 'payable_reversal',
                        description: "Reversal for payable {$locked->reference}",
                        idempotencyKey: $walletKey,
                        reason: $reason,
                        supplierPayableId: $locked->id,
                        supplierPayableReversalId: $reversal->id,
                    ));

                    $reversal->forceFill(['settlement_reversal_reference' => $entry->reference])->save();

                    // One entry per kind of money the debit took, so the whole
                    // command is read, not only its first entry.
                    $entries = SupplierLedgerEntry::query()->forCommand($walletKey)->get();
                    $debited = $entries->reduce(
                        fn (Money $sum, SupplierLedgerEntry $each) => $sum->plus($each->debit),
                        Money::zero($amount->currency),
                    );

                    $locked->supplier->notify(
                        (new SupplierPayableReversalSettled(
                            $locked,
                            $reversal,
                            debited: $debited,
                            recorded: ($entries->last() ?? $entry)->recovery_after->minus(($entries->first() ?? $entry)->recovery_before),
                            feeReturned: $feeBack,
                        ))->locale($locked->supplier->locale)
                    );
                }

                $reversedQuantity = $locked->reversedQuantity();
                $to = $reversedQuantity >= $locked->quantity ? PayableStatus::Reversed : PayableStatus::PartiallyReversed;

                if ($locked->canTransitionTo($to)) {
                    $locked->transitionWithHistory(
                        $to,
                        StatusChange::bySystem(reason: $reason),
                        ['source' => PayableChangeSource::System],
                    );
                }

                $this->audit->handle(new AuditEntry(
                    action: 'supplier_payable.reversed',
                    auditableType: SupplierPayable::class,
                    auditableId: $locked->id,
                    after: ['quantity' => $quantity, 'amount' => $amount->toDecimal(), 'new_status' => $to->value],
                    reason: $reason,
                    accountId: $locked->supplier_id,
                    module: PermissionModule::SupplierPayable->value,
                ));

                return $reversal;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $racedWith = $this->byKey($key);

            if ($racedWith === null) {
                throw $exception;
            }

            return $racedWith;
        }
    }

    protected function byKey(string $key): ?SupplierPayableReversal
    {
        return SupplierPayableReversal::query()->where('idempotency_key', $key)->first();
    }
}
