<?php

namespace App\Http\Controllers\Payment;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\WebsiteOrderLanding;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * How a payment went, for the customer of an order sold under a business's own
 * name (D144): with no storefront, there is no shop to send them back to
 * ({@see WebsiteOrderLanding}).
 *
 * It says what the payment is now, never what the address claims; the outcome in
 * the address only tells an expired link from an unfinished payment. The customer
 * has no account here, so it shows the business and the order's reference, nothing
 * else of either, in the language their browser asks for.
 */
class PaymentResultController extends Controller
{
    /** Seconds before a payment still being confirmed is looked at again. */
    private const int REFRESH = 10;

    /** An order that is not going ahead, so money paid for it goes back. */
    private const array OVER = [OrderStatus::Cancelled, OrderStatus::RefundPending, OrderStatus::Refunded];

    public function __invoke(Request $request, string $order): Response
    {
        $record = Order::query()->where('public_id', $order)->with('website')->firstOrFail();

        abort_unless($record->website?->is_manual_channel === true, 404);

        $payment = $record->gatewayPayment();
        $state = match (true) {
            // Paid, but the order is over: too late, or called off since.
            $payment?->status->isSettled() === true && in_array($record->status, self::OVER, true) => 'returned',
            $payment?->status->isSettled() === true => 'paid',
            $payment?->status === PaymentStatus::Pending => 'checking',
            ! $record->awaitsPayment() => 'closed',
            $request->query('payment') === 'expired' => 'expired',
            default => 'unpaid',
        };

        return response()->view('payments.result', [
            'state' => $state,
            'locale' => $request->getPreferredLanguage(['en', 'bn']) ?? 'en',
            'words' => ['business' => $record->website->name, 'order' => $record->reference],
            'refresh' => $state === 'checking' ? self::REFRESH : null,
        ])->withHeaders([
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
