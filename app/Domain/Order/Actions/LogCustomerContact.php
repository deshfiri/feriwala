<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Enums\ContactChannel;
use App\Domain\Order\Enums\ContactOutcome;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderCustomerContact;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Record one call or message with an order's customer (D59).
 *
 * The entry never changes the order: it is a record beside it, written once
 * and kept, with the same fact in the audit log. Authorisation is the caller's.
 */
class LogCustomerContact
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    public function handle(
        Order $order,
        User $author,
        ContactChannel $channel,
        string $direction,
        ContactOutcome $outcome,
        ?string $summary = null,
        ?string $nextStep = null,
        ?CarbonImmutable $followUpAt = null,
    ): OrderCustomerContact {
        $summary = $this->text($summary);
        $nextStep = $this->text($nextStep);

        if (! in_array($direction, OrderCustomerContact::DIRECTIONS, true)) {
            throw new InvalidArgumentException('A contact is either outbound or inbound.');
        }

        // Speaking with the customer is the point of the entry: say what they said.
        if ($outcome->reached() && $summary === null) {
            throw new InvalidArgumentException('Say what the customer said.');
        }

        if ($summary !== null && mb_strlen($summary) > OrderCustomerContact::SUMMARY_MAX) {
            throw new InvalidArgumentException('A contact summary is at most '.OrderCustomerContact::SUMMARY_MAX.' characters.');
        }

        if ($nextStep !== null && mb_strlen($nextStep) > OrderCustomerContact::NEXT_STEP_MAX) {
            throw new InvalidArgumentException('A next step is at most '.OrderCustomerContact::NEXT_STEP_MAX.' characters.');
        }

        if ($followUpAt !== null && $followUpAt->isPast()) {
            throw new InvalidArgumentException('A follow-up is set in the future.');
        }

        return $this->database->transaction(function () use ($order, $author, $channel, $direction, $outcome, $summary, $nextStep, $followUpAt) {
            $contact = OrderCustomerContact::create([
                'order_id' => $order->id,
                'author_id' => $author->id,
                'channel' => $channel,
                'direction' => $direction,
                'outcome' => $outcome,
                'summary' => $summary,
                'next_step' => $nextStep,
                'follow_up_at' => $followUpAt,
                'created_at' => now(),
            ]);

            $this->audit->handle(new AuditEntry(
                action: 'order.customer_contact_logged',
                actorId: $author->id,
                auditableType: Order::class,
                auditableId: $order->id,
                after: [
                    'contact' => $contact->public_id,
                    'channel' => $channel->value,
                    'direction' => $direction,
                    'outcome' => $outcome->value,
                    'follow_up_at' => $followUpAt?->toIso8601String(),
                ],
                accountId: $order->business_account_id,
                module: PermissionModule::Order->value,
            ));

            return $contact;
        });
    }

    protected function text(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
