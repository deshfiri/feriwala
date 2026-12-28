<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Billing\Actions\RecordPaymentLog;
use App\Domain\Billing\Actions\SettlePayment;
use App\Domain\Billing\Actions\VerifyGatewayReturn;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentLog;
use App\Domain\Order\Enums\WholesaleChangeStatus;
use App\Domain\Order\Models\WholesaleChangeRequest;
use App\Domain\Order\Queries\WholesaleOrderTracking;
use App\Http\Controllers\Controller;
use App\Integrations\Payment\Data\GatewayResult;
use App\Integrations\Payment\Exceptions\GatewayUnavailable;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Support\Concurrency\Exceptions\LockTimeout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Throwable;

/**
 * Where the gateway sends a person back to after paying for a change to their
 * wholesale order (D71). The same rules as the order's own payment
 * ({@see WholesaleOrderPaymentReturnController}): scoped to their account, and
 * deciding nothing on the browser's word. Every return lands on the order, which
 * shows whether the change was made, is being confirmed, or can be paid again.
 */
class WholesaleChangePaymentReturnController extends Controller
{
    use ResolvesBusinessAccount;

    public function __construct(
        protected WholesaleOrderTracking $tracking,
        protected RecordPaymentLog $logs,
        protected PaymentGatewayManager $gateways,
    ) {}

    public function success(Request $request, string $order, string $change, SettlePayment $settle): RedirectResponse
    {
        $record = $this->changeFor($request, $order, $change);
        $payment = $record->payment;
        $result = $this->record($request, 'return', $record);

        if ($payment !== null && ! $payment->isSettled() && $result?->gatewayReference !== null) {
            try {
                $settle->handle($payment, $result->gatewayReference);
            } catch (GatewayUnavailable|LockTimeout) {
                // Not a failure: it could not be asked yet. The notification settles it.
            }
        }

        return $this->toOrder($record);
    }

    public function cancelled(Request $request, string $order, string $change, VerifyGatewayReturn $verify): RedirectResponse
    {
        return $this->acknowledge($request, $order, $change, $verify, 'cancel');
    }

    public function failed(Request $request, string $order, string $change, VerifyGatewayReturn $verify): RedirectResponse
    {
        return $this->acknowledge($request, $order, $change, $verify, 'fail');
    }

    protected function acknowledge(Request $request, string $order, string $change, VerifyGatewayReturn $verify, string $event): RedirectResponse
    {
        $record = $this->changeFor($request, $order, $change);
        $result = $this->record($request, $event, $record);

        if ($record->payment !== null && $result !== null) {
            $verify->handle($record->payment, $request, $result, $event);
        }

        return $this->toOrder($record, backedOut: true);
    }

    protected function toOrder(WholesaleChangeRequest $change, bool $backedOut = false): RedirectResponse
    {
        $change->refresh();

        [$type, $message] = match ($change->status) {
            WholesaleChangeStatus::Applied => ['success', 'orders.changes.flash.applied'],
            WholesaleChangeStatus::Refunded => ['warning', 'orders.changes.flash.returned'],
            WholesaleChangeStatus::AwaitingPayment => ['info', $backedOut ? 'orders.changes.flash.not_paid' : 'orders.changes.flash.checking'],
            default => match (true) {
                $change->payment?->status->needsReconciliation() === true => ['info', 'orders.flash.reconciling'],
                // Paid once the change was over: the money is in the wallet (D146).
                $change->payment?->status === PaymentStatus::Refunded => ['warning', 'orders.changes.flash.returned'],
                $change->payment?->status === PaymentStatus::Failed => ['warning', 'orders.changes.flash.declined'],
                default => ['info', 'orders.changes.flash.closed'],
            },
        };

        Inertia::flash('toast', ['type' => $type, 'message' => __($message)]);

        return to_route('wholesale.orders.show', $change->order->public_id);
    }

    /** Keep the return on the record (§42), and say what the gateway claims in it. */
    protected function record(Request $request, string $event, WholesaleChangeRequest $change): ?GatewayResult
    {
        $payment = $change->payment;
        $result = $payment === null ? null : $this->callbackFor($payment, $request);
        $gateway = $payment?->gateway;

        $this->logs->handle(
            gateway: is_string($gateway) && $gateway !== '' ? $gateway : 'unknown',
            direction: PaymentLog::INBOUND,
            event: $event,
            payment: $payment,
            reference: $result?->reference,
            gatewayReference: $result?->gatewayReference,
            outcome: $result?->outcome->value,
            context: [...$request->all(), 'order' => $change->order->reference, 'change' => $change->public_id],
            request: $request,
        );

        return $result;
    }

    protected function callbackFor(Payment $payment, Request $request): ?GatewayResult
    {
        try {
            return $this->gateways->driver((string) $payment->gateway)->handleCallback($request);
        } catch (Throwable) {
            return null;
        }
    }

    protected function changeFor(Request $request, string $order, string $change): WholesaleChangeRequest
    {
        $record = $this->tracking->find($this->businessAccountFor($request), $order);
        abort_if($record === null, 404);

        return WholesaleChangeRequest::query()->with(['payment', 'order'])->where('order_id', $record->id)->where('public_id', $change)->firstOrFail();
    }
}
