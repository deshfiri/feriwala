<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Actions\ProcessRefund;
use App\Domain\Billing\Actions\RefundPaymentToWallet;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\Refundability;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\StockLedger;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wallet\WalletService;
use App\Integrations\Payment\Data\RefundResult;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * The business cancels its own paid wholesale order before Banij starts
 * processing it, and the money goes back to its wallet at once (D34, amended
 * 2026-12-13, Project Owner: "the amount will be added to the wallet again").
 *
 * Under a lock on the order and its payment, in one transaction:
 *
 *   - only an ERP wholesale order the business paid in full and Banij has not
 *     started processing: nothing has been processed, packed or sent;
 *   - the units the purchase gave the Partner's own stock are taken back
 *     first, from that purchase's own lot ({@see ReversePartnerPurchase});
 *     when some are already held or sold on the Partner's website, nothing
 *     is cancelled and the business is told why;
 *   - its stock goes back to sale once — a reservation still held is
 *     released, units a paid order moved into processing return to available
 *     through the stock ledger under a key. An order whose stock comes from a
 *     Vendor or another source is not cancelled here; Banij support does it;
 *   - the refund is recorded as a refund request, decided and processed on the
 *     spot, so the payment reads Refunded and nothing else can refund it again;
 *   - the money is credited to the wallet as a new ledger entry the statement
 *     shows. Paid from the wallet, it returns as it was spent — platform credit
 *     as platform credit, withdrawable money as withdrawable
 *     ({@see RefundPaymentToWallet}). Paid online, the whole amount is
 *     credited as withdrawable money;
 *   - the order moves to Refund pending and then Refunded, with the reason.
 *
 * Idempotent: an order already cancelled or refunded is answered as it is, and
 * every credit and stock movement carries a key, so a repeat moves nothing.
 */
class CancelPaidWholesaleOrder
{
    /**
     * A wholesale order is paid in full before anything happens to it (D34):
     * paid is its confirmed step. One kept at Banij Warehouse is Stored, and may
     * be cancelled too while none of its units are used (2026-12-14) — the take-
     * back below refuses it otherwise.
     *
     * @var list<OrderStatus>
     */
    public const CANCELLABLE = [OrderStatus::Paid, OrderStatus::Stored];

    public function __construct(
        protected DatabaseManager $database,
        protected StockReservations $reservations,
        protected StockLedger $ledger,
        protected RefundableAmount $refundable,
        protected RefundPaymentToWallet $walletRefunds,
        protected WalletService $wallets,
        protected ProcessRefund $refunds,
        protected RecordAuditLog $audit,
        protected ReversePartnerPurchase $partnerPurchases,
    ) {}

    /**
     * Whether the business may cancel a wholesale order standing at `$status`.
     */
    public static function cancellable(Order $order): bool
    {
        return $order->source === OrderSource::ErpWholesale
            && in_array($order->status, self::CANCELLABLE, true)
            && self::notStarted($order)
            && $order->payment?->status === PaymentStatus::Paid;
    }

    /**
     * Banij has not started on it: its stage is still Confirmed (paid, nothing
     * processed, packed or sent) or Stored. A wholesale order's own status stays
     * Paid while its fulfilment and delivery tracks move, so the status alone
     * cannot say so (found 2026-12-15: a shipped order could be cancelled).
     */
    public static function notStarted(Order $order): bool
    {
        // "Send my stock to me" may be cancelled until it is packed (2026-12-15).
        $open = $order->shipsPartnerStock()
            ? [OrderStage::Confirmed, OrderStage::Processing]
            : [OrderStage::Confirmed, OrderStage::Stored];

        return in_array(OrderStage::of($order), $open, true);
    }

    /**
     * @return array{0: Order, 1: bool} the order, and whether this call cancelled it
     *
     * @throws OrderRefused
     */
    public function handle(Order $order, User $actor, string $reason): array
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new OrderRefused(__('orders.wholesale_cancel.reason_required'), 'reason');
        }

        return $this->database->transaction(function () use ($order, $actor, $reason) {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->source !== OrderSource::ErpWholesale) {
                throw new OrderRefused(__('orders.wholesale_cancel.not_wholesale'), 'order');
            }

            // Already cancelled and refunded: the repeat is answered, nothing moves.
            if (in_array($locked->status, [OrderStatus::Cancelled, OrderStatus::RefundPending, OrderStatus::Refunded], true)) {
                return [$locked, false];
            }

            if (! in_array($locked->status, self::CANCELLABLE, true) || ! self::notStarted($locked)) {
                throw new OrderRefused(__('orders.wholesale_cancel.too_late'), 'order');
            }

            /** @var Payment|null $payment */
            $payment = $locked->payment()->lockForUpdate()->first();

            if ($payment === null || $payment->status !== PaymentStatus::Paid || $payment->isPartnerOwned()) {
                throw new OrderRefused(__('orders.wholesale_cancel.not_paid'), 'order');
            }

            // The whole payment, and nothing of it refunded already.
            $refundable = $this->refundable->handle($payment);

            if (! $refundable->equals($payment->amount) || ! $refundable->isPositive()) {
                throw new OrderRefused(__('orders.wholesale_cancel.needs_support'), 'order');
            }

            $wallet = Wallet::query()->where('business_account_id', $locked->business_account_id)->lockForUpdate()->first();

            if ($wallet === null) {
                throw new OrderRefused(__('orders.wholesale_cancel.needs_support'), 'order');
            }

            // The units the purchase gave the Partner go first, all or none: a
            // refunded purchase never leaves them sellable (found 2026-12-14).
            try {
                $this->partnerPurchases->handle($locked, $actor->id, $locked->reference.': '.$reason);
            } catch (InventoryRefused) {
                throw new OrderRefused(__('orders.wholesale_cancel.stock_in_use'), 'order');
            }

            $this->returnStock($locked, $reason);

            if ($locked->shipsPartnerStock()) {
                $this->stopFulfilment($locked, $actor, $reason);
            }

            $now = CarbonImmutable::now();

            $locked->forceFill([
                'cancelled_at' => $now,
                'cancellation_reason' => $reason,
            ]);
            $locked->moveTo(
                OrderStatus::RefundPending,
                new StatusChange(actorId: $actor->id, reason: $reason, publicNote: 'orders.wholesale_cancel.note_cancelled'),
                OrderStatusChangeSource::Account,
            );

            $request = RefundRequest::create([
                'payment_id' => $payment->id,
                'business_account_id' => $payment->business_account_id,
                // "Send my stock to me" paid only its delivery charge.
                'allocation_type' => $locked->shipsPartnerStock() ? AllocationType::DeliveryCharge : AllocationType::WholesaleGoods,
                'currency_code' => $payment->amount->currency->value,
                'amount' => $payment->amount,
                // Not the general refund rule for wholesale goods: the business's
                // own cancellation before processing, which always refunds (D34).
                'refundability' => Refundability::Always,
                'status' => RefundStatus::Requested,
                'reason' => $reason,
                'requested_by' => $actor->id,
            ]);

            $request->transitionTo(RefundStatus::Approved);
            $request->forceFill([
                'decided_by' => $actor->id,
                'decided_at' => $now,
                'decision_note' => 'Cancelled by the business before processing; refunded to its wallet.',
                'gateway' => WalletPaymentMethod::NAME,
                'idempotency_key' => 'wholesale-cancel:'.$locked->public_id,
                'submitted_at' => $now,
            ])->save();

            $result = WalletPaymentMethod::is($payment->gateway)
                ? $this->walletRefunds->handle($payment, $request)
                : $this->creditWithdrawable($wallet, $payment, $request, $locked);

            $this->refunds->apply($payment, $request, $result);

            $locked->refresh()->moveTo(
                OrderStatus::Refunded,
                new StatusChange(actorId: $actor->id, reason: $reason, publicNote: 'orders.wholesale_cancel.note_refunded'),
                OrderStatusChangeSource::Account,
            );

            $this->audit->handle(new AuditEntry(
                action: 'order.wholesale_cancelled_by_account',
                actorId: $actor->id,
                auditableType: 'order',
                auditableId: $locked->id,
                after: [
                    'reference' => $locked->reference,
                    'refund' => $request->public_id,
                    'amount' => $payment->amount->toDecimal(),
                    'paid_with' => WalletPaymentMethod::is($payment->gateway) ? 'wallet' : 'online',
                ],
                reason: $reason,
            ));

            return [$locked->refresh(), true];
        });
    }

    /**
     * "Send my stock to me" may be cancelled while Banij is still picking or
     * packing it (2026-12-15): the warehouse's work on it stops, so nothing is
     * packed or handed over for units already given back. Picking and packing
     * cannot be cancelled directly; they are held first, as staff would.
     */
    protected function stopFulfilment(Order $order, User $actor, string $reason): void
    {
        $change = new StatusChange(actorId: $actor->id, reason: $reason);

        if (! $order->canTransitionTo(OrderFulfillmentStatus::Cancelled, 'fulfillment_status')
            && $order->canTransitionTo(OrderFulfillmentStatus::OnHold, 'fulfillment_status')) {
            $order->moveFulfilmentTo(OrderFulfillmentStatus::OnHold, $change, OrderStatusChangeSource::Account);
        }

        if ($order->canTransitionTo(OrderFulfillmentStatus::Cancelled, 'fulfillment_status')) {
            $order->moveFulfilmentTo(OrderFulfillmentStatus::Cancelled, $change, OrderStatusChangeSource::Account);
        }
    }

    /**
     * Money paid online comes back as withdrawable money in the wallet: a new
     * credit on the ledger, under a key, so a repeat posts once.
     */
    protected function creditWithdrawable(Wallet $wallet, Payment $payment, RefundRequest $request, Order $order): RefundResult
    {
        $credit = $this->wallets->credit(
            $wallet,
            LedgerTransactionType::OrderRefundCredit,
            $payment->amount,
            new PostingContext(
                source: 'refund',
                description: __('wallet.pay.refund_description', ['order' => $order->reference]),
                idempotencyKey: 'order-refund:'.$request->public_id.':'.BalanceType::Withdrawable->value,
                paymentId: $payment->id,
            ),
            BalanceType::Withdrawable,
        );

        return RefundResult::succeeded(
            gatewayRefundReference: (string) $credit->reference,
            amount: $payment->amount,
            raw: ['wallet' => $wallet->public_id ?? null, 'paid_with' => $payment->gateway],
        );
    }

    /**
     * Give the order's stock back once: a held reservation is released; units
     * a paid order moved into processing return to available through the
     * ledger. Anything held elsewhere — a Vendor offer, an allocation, a
     * Partner's own stock — is Banij support's to undo.
     *
     * @throws OrderRefused
     */
    protected function returnStock(Order $order, string $reason): void
    {
        /** @var iterable<OrderItem> $items */
        $items = $order->items()->with(['stockReservation', 'activeAllocations'])->get();

        foreach ($items as $item) {
            if ($item->activeAllocations->isNotEmpty()) {
                throw new OrderRefused(__('orders.wholesale_cancel.needs_support'), 'order');
            }

            $reservation = $item->stockReservation;

            if ($reservation === null) {
                continue;
            }

            // "Send my stock to me": the Partner's own units it held go back to them.
            if ($reservation->isPartnerSourced() && $order->shipsPartnerStock()) {
                if ($reservation->status === StockReservationStatus::Active) {
                    $this->reservations->release($reservation, $order->reference.': '.$reason);

                    continue;
                }

                throw new OrderRefused(__('orders.wholesale_cancel.too_late'), 'order');
            }

            if ($reservation->isPartnerSourced() || $reservation->stock_item_id === null) {
                throw new OrderRefused(__('orders.wholesale_cancel.needs_support'), 'order');
            }

            if ($reservation->status === StockReservationStatus::Active) {
                $this->reservations->release($reservation, $order->reference.': '.$reason);

                continue;
            }

            if ($reservation->status === StockReservationStatus::Committed) {
                /** @var StockItem $stockItem */
                $stockItem = StockItem::query()->findOrFail($reservation->stock_item_id);

                // A stored purchase's units were recorded as sold to the Partner.
                $this->ledger->move(
                    $stockItem,
                    $order->status === OrderStatus::Stored ? StockBucket::Sold : StockBucket::Processing,
                    StockBucket::Available,
                    $reservation->quantity,
                    StockMovementType::Adjustment,
                    new MovementContext(
                        reason: $order->reference.': cancelled by the business before processing',
                        sourceType: 'stock_reservation',
                        sourceId: $reservation->id,
                        idempotencyKey: 'wholesale-cancel:'.$order->public_id.':returned:'.$reservation->id,
                    ),
                );
            }
        }
    }
}
