<?php

namespace App\Domain\Order\Actions;

use App\Domain\Billing\Actions\SettlePayment;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\UnpaidOrderCancellation;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\PaidAtGateway;
use App\Domain\Order\WholesalePlatformFee;
use App\Integrations\Payment\Exceptions\GatewayUnavailable;
use App\Support\Concurrency\Exceptions\LockTimeout;

/**
 * A wholesale order still awaiting payment is paid at the Platform fee in force, never at
 * one that has since been changed (D140, owner's rule of 2026-12-27).
 *
 * Asked each time somebody goes to pay it. When the fee now comes to something else, the
 * order is closed as any other nobody paid, giving back its stock and coupon, and the
 * person is told to look at the new total and place it again: everything is still in their
 * cart. Its figures are not changed under them, and never while a gateway may already be
 * showing the old one.
 *
 * A gateway page opened before the change is honoured at the total it shows: paid there,
 * the order is paid. So the gateway is asked first, and an order is closed only when it
 * says nobody has paid. When it cannot say, the order stays as it is.
 *
 * One whose time to pay is over is not asked about: it cannot be paid at any fee now. One
 * that staff have on hold gets new time when it goes on, and its fee is asked about then.
 */
class AssertPlatformFeeStands
{
    public function __construct(
        protected WholesalePlatformFee $platformFee,
        protected PaidAtGateway $paidAtGateway,
        protected SettlePayment $settle,
        protected CancelUnpaidOrder $cancel,
    ) {}

    /**
     * @throws OrderRefused when the fee has changed, or the order is paid or may be
     * @throws LockTimeout when a settlement is holding the payment
     */
    public function handle(Order $order): void
    {
        if ($order->source !== OrderSource::ErpWholesale || $order->status !== OrderStatus::PaymentPending || $order->shipsPartnerStock()) {
            return;
        }

        if ($order->payment?->expires_at?->isFuture() !== true) {
            return;
        }

        if ($this->platformFee->inForce($order)->equals($order->platform_fee)) {
            return;
        }

        // Nobody can have paid on a page that was never opened.
        if ($order->payment->status !== PaymentStatus::Draft) {
            $this->assertNotPaid($order->payment);
        }

        $this->cancel->handle($order, UnpaidOrderCancellation::PlatformFeeChanged);

        throw OrderRefused::platformFeeChanged();
    }

    /**
     * @throws OrderRefused when it was paid, and when the gateway cannot say
     * @throws LockTimeout
     */
    protected function assertNotPaid(Payment $payment): void
    {
        try {
            $paid = $this->paidAtGateway->answer($payment);
        } catch (GatewayUnavailable) {
            throw OrderRefused::paymentUnconfirmed();
        }

        if ($paid === null) {
            return;
        }

        try {
            $this->settle->handle($payment, $paid);
        } catch (GatewayUnavailable) {
            // The sweep will confirm it; either way it is not closed.
        }

        throw OrderRefused::alreadyPaidElsewhere();
    }
}
