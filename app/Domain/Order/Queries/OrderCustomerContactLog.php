<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderCustomerContact;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * An order's customer contact log as its page and the list's drawer show it
 * (D59): newest first, with where to log another and whether this viewer may.
 */
class OrderCustomerContactLog
{
    /**
     * @return array{entries: list<array<string, mixed>>, url: string, can_add: bool}
     */
    public function for(Order $order, User $viewer): array
    {
        $entries = OrderCustomerContact::query()
            ->where('order_id', $order->id)
            ->with('author:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return [
            'entries' => array_values($entries->map(fn (OrderCustomerContact $contact) => self::entry($contact))->all()),
            'url' => route('admin.orders.contacts.store', $order->public_id),
            'can_add' => Gate::forUser($viewer)->allows('transition', $order),
        ];
    }

    /**
     * @return array{id: string, channel: string, direction: string, outcome: string, outcome_tone: string, summary: string|null, next_step: string|null, follow_up_at: string|null, author: string, at: string}
     */
    public static function entry(OrderCustomerContact $contact): array
    {
        return [
            'id' => $contact->public_id,
            'channel' => $contact->channel->value,
            'direction' => $contact->direction,
            'outcome' => $contact->outcome->value,
            'outcome_tone' => $contact->outcome->tone(),
            'summary' => $contact->summary,
            'next_step' => $contact->next_step,
            'follow_up_at' => $contact->follow_up_at?->toIso8601String(),
            'author' => $contact->author->name,
            'at' => $contact->created_at->toIso8601String(),
        ];
    }
}
