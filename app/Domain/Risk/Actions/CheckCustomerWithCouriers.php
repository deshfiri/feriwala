<?php

namespace App\Domain\Risk\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\ExternalStore\Models\ExternalOrder;
use App\Domain\Order\Models\Order;
use App\Domain\Risk\Courier\CourierHistory;
use App\Domain\Risk\Queries\CustomerHistory;
use App\Models\User;
use Illuminate\Cache\RateLimiter;

/**
 * A person asking the courier services about an order's customer (D47). Only
 * ever the customer of an order they may open, only so often, and each time in
 * the audit trail.
 */
class CheckCustomerWithCouriers
{
    public const STAFF_PER_HOUR = 120;

    public const ACCOUNT_PER_HOUR = 40;

    public function __construct(
        protected CourierHistory $couriers,
        protected CustomerHistory $history,
        protected AssessOrderRisk $assess,
        protected HoldOrderForReview $hold,
        protected RateLimiter $limiter,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @return array<string, string>|null what went wrong by service, or null when they have asked too often
     */
    public function handle(Order|ExternalOrder $order, User $actor, ?BusinessAccount $account = null): ?array
    {
        $mobile = $this->history->mobileOf($order);

        if ($mobile === null || ! $this->couriers->needsAsking($mobile)) {
            return [];
        }

        $key = $account === null ? 'courier-check:staff:'.$actor->id : 'courier-check:account:'.$account->id;

        if (! $this->limiter->attempt($key, $account === null ? self::STAFF_PER_HOUR : self::ACCOUNT_PER_HOUR, fn () => true, 3600)) {
            return null;
        }

        $problems = $this->couriers->ask($mobile);

        $this->audit->handle(new AuditEntry(
            action: 'fraud_protection.courier_history_checked',
            actorId: $actor->id,
            auditableType: $order::class,
            auditableId: $order->id,
            after: ['services' => array_keys($this->couriers->ready()), 'failed' => array_keys($problems)],
            accountId: $order->business_account_id,
            module: 'fraud_protection',
            isSensitive: true,
        ));

        if ($order instanceof Order && $this->assess->again($order) !== null) {
            $this->hold->ifRisky($order);
        }

        return $problems;
    }
}
