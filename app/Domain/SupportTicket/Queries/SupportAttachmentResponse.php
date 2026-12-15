<?php

namespace App\Domain\SupportTicket\Queries;

use App\Domain\Storage\ManagedStorage;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketAttachment;
use App\Domain\SupportTicket\Models\SupportTicketMessage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens one attachment the caller has already been allowed to reach: from
 * Cloudflare R2 itself, where it is kept (D71), or streamed from this machine
 * where there is no R2. The
 * attachment must belong to this ticket, and a partner may only open one on a
 * public message: a file on an internal note is not found for them.
 */
class SupportAttachmentResponse
{
    public function __construct(protected ManagedStorage $storage) {}

    public function for(SupportTicket $ticket, string $attachmentId, bool $staff, bool $download): Response
    {
        /** @var SupportTicketAttachment|null $attachment */
        $attachment = SupportTicketAttachment::query()
            ->where('support_ticket_id', $ticket->id)
            ->where('public_id', $attachmentId)
            ->when(! $staff, fn ($q) => $q->whereHas('message', fn ($m) => $m->where('visibility', SupportTicketMessage::PUBLIC)))
            ->with('storedFile')
            ->first();

        abort_if($attachment === null, 404);

        $file = $attachment->storedFile;

        // On R2 it is opened from R2, through a link signed for this one look.
        $link = $this->storage->signedLink($file->disk, $file->path, $file->mime_type, $attachment->display_name, $download);

        if ($link !== null) {
            return redirect()->away($link, 302, ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
        }

        $contents = $this->storage->diskForFile($file)->get($file->path);

        abort_if($contents === null, 404);

        return response($contents, 200, [
            'Content-Type' => $file->mime_type,
            'Content-Length' => (string) strlen($contents),
            'Content-Disposition' => sprintf('%s; filename="%s"', $download ? 'attachment' : 'inline', addslashes($attachment->display_name)),
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; sandbox",
        ]);
    }
}
