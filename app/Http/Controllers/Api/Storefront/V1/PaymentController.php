<?php

namespace App\Http\Controllers\Api\Storefront\V1;

use App\Domain\Billing\Models\Payment;
use App\Domain\Order\Models\Order;
use App\Domain\Website\Api\StorefrontError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /payments/{payment}` — one online payment's status, for a storefront
 * that missed a `payment.*` webhook (D41). Scoped to the authenticated
 * website: the payment of another website's order is "not found", exactly
 * as an id that never existed. Never the gateway's own references,
 * credentials or anything about the customer beyond the order.
 */
class PaymentController extends StorefrontController
{
    public function show(Request $request, string $payment): JsonResponse
    {
        $website = $this->website($request);

        /** @var Payment|null $record */
        $record = Payment::query()->where('public_id', $payment)->first();

        // The order the customer paid for on this website: a storefront order, or an
        // exchange's replacement, whose payment is found through its case (D35, amended 2027-01-16).
        $order = $record === null ? null : Order::forGatewayPayment($record);

        if ($record === null || $order === null || ! $order->isPaidByItsCustomer() || $order->website_id !== $website->id) {
            return StorefrontError::respond($request, 404, 'not_found', 'No such payment on this website.');
        }

        return new JsonResponse(['data' => [
            'payment_id' => $record->public_id,
            'order_id' => $order->public_id,
            'payment_method' => 'online',
            'payment_status' => $record->status->value,
            'gateway' => $record->gateway,
            'amount' => $record->amount->jsonSerialize(),
            'expires_at' => $record->expires_at?->toIso8601String(),
            'paid_at' => $record->completed_at?->toIso8601String(),
            'order_status' => $order->status->value,
        ]]);
    }
}
