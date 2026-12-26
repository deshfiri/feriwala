<?php

namespace App\Domain\SupportTicket\Actions;

use App\Domain\Storage\Actions\StoreManagedFile;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\Exceptions\UnacceptableFile;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Exceptions\SupportTicketRefused;
use App\Domain\SupportTicket\Models\SupportTicketAttachment;
use App\Domain\SupportTicket\Models\SupportTicketMessage;
use App\Models\User;
use Illuminate\Http\UploadedFile;

/**
 * Files on one message, through the shared managed storage: private, the type
 * read from the file's own bytes (never the browser's claim or the name), the
 * size held to the configured limit, and the path never leaving the server.
 */
class StoreSupportAttachments
{
    public function __construct(protected StoreManagedFile $files) {}

    /**
     * Refuse before anything is written: too many files, or one too large or of
     * a type that is not accepted.
     *
     * @param  list<UploadedFile>  $files
     */
    public function check(array $files): void
    {
        $max = (int) config('support.attachments.max_files', 5);

        if (count($files) > $max) {
            throw SupportTicketRefused::because('too_many_files', 'attachments', ['max' => $max]);
        }

        $mimes = (array) config('support.attachments.mime_types');

        foreach ($files as $file) {
            $mime = (string) $file->getMimeType();

            if (! array_key_exists($mime, $mimes)) {
                throw SupportTicketRefused::because('file_type', 'attachments');
            }

            if ((int) $file->getSize() > $this->limitFor($mime)) {
                throw SupportTicketRefused::because('file_too_large', 'attachments', ['size' => $this->limitFor($mime) / 1024 / 1024]);
            }
        }
    }

    /**
     * A vendor's file is recorded with nobody as its creator: the creator column
     * names a user, and the message already says whose it is (D137).
     *
     * @param  list<UploadedFile>  $files
     */
    public function store(SupportTicketMessage $message, User|Supplier $uploader, array $files): void
    {
        $mimes = (array) config('support.attachments.mime_types');

        foreach ($files as $file) {
            $mime = (string) $file->getMimeType();

            try {
                $stored = $this->files->handle(
                    $file,
                    'support-attachments',
                    StorageVisibility::Private,
                    array_keys($mimes),
                    $this->limitFor($mime),
                    createdBy: $uploader instanceof User ? $uploader->id : null,
                    extensionsByMime: $mimes,
                );
            } catch (UnacceptableFile $refused) {
                throw SupportTicketRefused::because($refused->reason === UnacceptableFile::TOO_LARGE ? 'file_too_large' : 'file_type', 'attachments', ['size' => $this->limitFor($mime) / 1024 / 1024]);
            }

            SupportTicketAttachment::query()->create([
                'support_ticket_id' => $message->support_ticket_id,
                'support_ticket_message_id' => $message->id,
                'stored_file_id' => $stored->id,
                'display_name' => $this->displayName($file, $stored->mime_type, $mimes),
                'mime_type' => $stored->mime_type,
                'size_bytes' => $stored->size_bytes,
            ]);
        }
    }

    protected function limitFor(string $mime): int
    {
        return str_starts_with($mime, 'video/')
            ? (int) config('support.attachments.max_video_bytes')
            : (int) config('support.attachments.max_bytes');
    }

    /**
     * The name shown to readers: the uploader's own, cleaned, with the extension
     * the bytes actually are.
     *
     * @param  array<string, string>  $mimes
     */
    protected function displayName(UploadedFile $file, string $mime, array $mimes): string
    {
        $base = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^\pL\pN _.\-()]+/u', '', $base));

        return mb_substr($base === '' ? 'attachment' : $base, 0, 150).'.'.($mimes[$mime] ?? 'bin');
    }
}
