<?php

namespace App\Domain\SupportTicket\Actions;

use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Exceptions\SupportTicketRefused;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketFeedback;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Models\User;
use Illuminate\Database\QueryException;

/**
 * A partner's 1–5 rating of a resolution, once per resolution cycle. The unique
 * index is the last word on duplicates, so a double submit records one.
 */
class RateSupportTicket
{
    public function __construct(protected SupportTicketAccess $access) {}

    public function handle(User|Supplier $author, SupportTicket $ticket, int $rating, ?string $comment = null): SupportTicketFeedback
    {
        if (! $this->access->customerOwns($author, $ticket)) {
            throw SupportTicketRefused::because('not_allowed');
        }

        if (! in_array($ticket->status, [SupportTicketStatus::Resolved, SupportTicketStatus::Closed], true) || $ticket->resolved_at === null) {
            throw SupportTicketRefused::because('rate_not_resolved', 'rating');
        }

        if ($rating < 1 || $rating > 5) {
            throw SupportTicketRefused::because('rating', 'rating');
        }

        $rated = SupportTicketFeedback::query()
            ->where('support_ticket_id', $ticket->id)
            ->where('resolution_cycle', $ticket->resolution_cycle)
            ->exists();

        if ($rated) {
            throw SupportTicketRefused::because('already_rated', 'rating');
        }

        try {
            /** @var SupportTicketFeedback */
            return SupportTicketFeedback::query()->create([
                'support_ticket_id' => $ticket->id,
                'resolution_cycle' => $ticket->resolution_cycle,
                // A vendor's rating names no user: the ticket says whose it is (D137).
                'author_id' => $author instanceof User ? $author->id : null,
                'rating' => $rating,
                'comment' => filled($comment) ? mb_substr(trim((string) $comment), 0, 1000) : null,
            ]);
        } catch (QueryException $exception) {
            if (str_contains($exception->getMessage(), 'support_ticket_feedback_cycle_unique')) {
                throw SupportTicketRefused::because('already_rated', 'rating');
            }

            throw $exception;
        }
    }
}
