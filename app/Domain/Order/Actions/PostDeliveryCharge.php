<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\DeliveryChargeKind;
use App\Domain\Order\Enums\DeliveryChargeStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Exceptions\WalletOperationRefused;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wallet\WalletService;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;

/**
 * Put a delivery outcome's charge on whoever bears it, once (D55).
 *
 *   - **Partner**: debited from the wallet when it can cover the whole amount,
 *     otherwise **outstanding**. A balance is never forced negative; the amount
 *     is collected later by {@see RecoverOutstandingCharges}.
 *   - **Banij**: recorded in Banij's accounting only.
 *   - **Customer or Courier**: recoverable from them. Never taken from the
 *     Partner.
 *
 * Once, whatever arrives twice: the key names the order, the outcome revision,
 * the kind and the party, and it is unique on the charge row, the wallet
 * transaction and the ledger entry. A charge of nothing is not posted.
 */
class PostDeliveryCharge
{
    public function __construct(
        protected WalletService $wallet,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  string  $subject  what raised it, when not an outcome revision (the profit, say)
     */
    public function handle(
        Order $order,
        DeliveryChargeKind $kind,
        ChargeParty $party,
        Money $amount,
        string $reason,
        ?OrderDeliveryOutcome $outcome = null,
        ?User $actor = null,
        string $subject = '',
    ): ?OrderDeliveryCharge {
        if ($amount->isNegative()) {
            throw new InvalidArgumentException('A charge cannot be negative.');
        }

        if ($amount->isZero()) {
            return null;
        }

        $key = $this->key($order, $kind, $party, $outcome, $subject);

        if ($existing = $this->find($key)) {
            return $existing;
        }

        try {
            return $this->database->transaction(function () use ($order, $kind, $party, $amount, $reason, $outcome, $actor, $key) {
                Order::query()->lockForUpdate()->findOrFail($order->id);

                [$status, $transactionId] = $party === ChargeParty::Partner
                    ? $this->debit($order, $kind, $amount, $reason, $actor, $key)
                    : [$party->initialStatus(), null];

                return OrderDeliveryCharge::create([
                    'order_id' => $order->id,
                    'order_delivery_outcome_id' => $outcome?->id,
                    'business_account_id' => $order->business_account_id,
                    'kind' => $kind,
                    'entry_type' => OrderDeliveryCharge::CHARGE,
                    'party' => $party,
                    'amount' => $amount,
                    'currency_code' => $amount->currency->value,
                    'status' => $status,
                    'wallet_transaction_id' => $transactionId,
                    'reason' => $reason,
                    'actor_id' => $actor?->id,
                    'idempotency_key' => $key,
                    'posted_at' => CarbonImmutable::now(),
                ]);
            });
        } catch (UniqueConstraintViolationException $exception) {
            return $this->find($key) ?? throw $exception;
        }
    }

    public function key(Order $order, DeliveryChargeKind $kind, ChargeParty $party, ?OrderDeliveryOutcome $outcome = null, string $subject = ''): string
    {
        return implode(':', array_filter([
            'delivery-charge',
            $order->public_id,
            $outcome !== null ? 'r'.$outcome->revision : null,
            $subject !== '' ? $subject : null,
            $kind->value,
            $party->value,
        ], fn (?string $part) => $part !== null));
    }

    /**
     * Debit the Partner's wallet, or record that it could not.
     *
     * @return array{0: DeliveryChargeStatus, 1: int|null}
     */
    protected function debit(Order $order, DeliveryChargeKind $kind, Money $amount, string $reason, ?User $actor, string $key): array
    {
        $account = $order->businessAccount;
        $wallet = WalletPaymentMethod::walletFor($account);

        if ($wallet === null || ! WalletPaymentMethod::canCover($account, $amount)) {
            return [DeliveryChargeStatus::Outstanding, null];
        }

        try {
            $transaction = $this->wallet->debit(
                $wallet,
                $kind->ledgerType(),
                $amount,
                new PostingContext(
                    source: 'order_delivery',
                    description: $kind->label().' — '.$order->reference,
                    idempotencyKey: $key,
                    reason: $reason,
                    actorId: $actor?->id,
                ),
            );
        } catch (WalletOperationRefused) {
            // A wallet that cannot take the debit right now leaves the amount
            // owed: never unrecorded, never forced.
            return [DeliveryChargeStatus::Outstanding, null];
        }

        return [DeliveryChargeStatus::Posted, $transaction->id];
    }

    protected function find(string $key): ?OrderDeliveryCharge
    {
        /** @var OrderDeliveryCharge|null $charge */
        $charge = OrderDeliveryCharge::query()->where('idempotency_key', $key)->first();

        return $charge;
    }
}
