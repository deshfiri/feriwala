<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderNote;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Leave a staff note on an order (P6-7).
 *
 * A note never changes the order: it is a record beside it, written once and
 * kept, with the same fact in the audit log. Authorisation is the caller's.
 */
class AddOrderNote
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    public function handle(Order $order, User $author, string $body): OrderNote
    {
        $body = trim($body);

        if ($body === '' || mb_strlen($body) > OrderNote::MAX_LENGTH) {
            throw new InvalidArgumentException('An order note must be between 1 and '.OrderNote::MAX_LENGTH.' characters.');
        }

        return $this->database->transaction(function () use ($order, $author, $body) {
            $note = OrderNote::create([
                'order_id' => $order->id,
                'author_id' => $author->id,
                'body' => $body,
                'created_at' => now(),
            ]);

            $this->audit->handle(new AuditEntry(
                action: 'order.note_added',
                actorId: $author->id,
                auditableType: Order::class,
                auditableId: $order->id,
                after: ['note' => $note->public_id],
                accountId: $order->business_account_id,
                module: PermissionModule::Order->value,
            ));

            return $note;
        });
    }
}
