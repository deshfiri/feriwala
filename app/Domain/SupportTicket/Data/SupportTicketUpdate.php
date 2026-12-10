<?php

namespace App\Domain\SupportTicket\Data;

use App\Domain\SupportTicket\Actions\ComposeSupportTicketUpdate;

/**
 * Everything one email or SMS about a ticket says, already in the reader's
 * language — built once by {@see ComposeSupportTicketUpdate}
 * so the two channels cannot tell different stories.
 */
final class SupportTicketUpdate
{
    /**
     * @param  array{label: string, tone: string}  $status
     * @param  list<string>  $signature  the signature, one line each
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $subjectLine,
        public readonly string $greeting,
        public readonly string $intro,
        public readonly string $reference,
        public readonly string $ticketSubject,
        public readonly array $status,
        public readonly string $date,
        public readonly ?string $agentName,
        public readonly ?string $body,
        public readonly ?string $bodyLabel,
        public readonly ?string $attachments,
        public readonly array $signature,
        public readonly string $url,
        public readonly string $action,
        public readonly string $footnote,
    ) {}
}
