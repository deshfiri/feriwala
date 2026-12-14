<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Models\OrderReturn;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Send, or just make, the payment link for what a customer owes on an exchange
 * (D35, amended 2027-01-16): the payment is opened on the replacement order
 * ({@see OpenExchangePayment}) and the link goes out exactly as a storefront
 * order's does ({@see SendOrderPaymentLink}), with its limits and cool-down.
 */
class SendExchangePaymentLink
{
    public function __construct(
        protected OpenExchangePayment $payments,
        protected SendOrderPaymentLink $links,
    ) {}

    /**
     * @return array{url: string, expires_at: CarbonImmutable, sent: list<string>}
     */
    public function handle(OrderReturn $case, bool $bySms, bool $byEmail, ?User $actor): array
    {
        [$order] = $this->payments->handle($case);

        return $this->links->handle($order->refresh(), $bySms, $byEmail, $actor);
    }
}
