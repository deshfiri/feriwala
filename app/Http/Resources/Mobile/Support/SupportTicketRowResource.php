<?php

namespace App\Http\Resources\Mobile\Support;

use App\Domain\SupportTicket\Queries\SupportTicketList;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the partner's tickets as a row in their list.
 *
 * Built from {@see SupportTicketList::forPartner()}, the rows the web list shows.
 * `unread` means a reply from Banij the person has not opened yet; `preview` is
 * the newest message, shortened, and `preview_from` who wrote it (`partner` or
 * `staff`). Internal notes never appear.
 *
 * @property array<string, mixed> $resource
 */
class SupportTicketRowResource extends JsonResource
{
    /**
     * @return array{id: string, reference: string, subject: string, category: string, status: string, status_label: string, status_tone: string, assignee: string|null, created_at: string, last_activity_at: string, unread: bool, preview: string|null, preview_from: string|null}
     */
    public function toArray(Request $request): array
    {
        $row = $this->resource;

        return [
            /** Public identifier (ULID). */
            'id' => $row['id'],
            'reference' => $row['reference'],
            'subject' => $row['subject'],
            'category' => $row['category'],
            'status' => $row['status'],
            'status_label' => $row['status_label'],
            'status_tone' => $row['status_tone'],
            /** The Banij team member looking after it, once there is one. */
            'assignee' => $row['assignee'],
            'created_at' => $row['created_at'],
            'last_activity_at' => $row['last_activity_at'],
            'unread' => $row['unread'],
            'preview' => $row['preview'],
            'preview_from' => $row['preview_from'],
        ];
    }
}
