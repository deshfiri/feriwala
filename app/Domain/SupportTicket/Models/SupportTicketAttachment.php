<?php

namespace App\Domain\SupportTicket\Models;

use App\Concerns\HasPublicId;
use App\Domain\Storage\Models\StoredFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A private file on one message. Downloaded only through the ticket's own
 * authorisation, and only if its message is one the reader may see.
 *
 * @property int $id
 * @property string $public_id
 * @property int $support_ticket_id
 * @property int $support_ticket_message_id
 * @property int $stored_file_id
 * @property string $display_name
 * @property string $mime_type
 * @property int $size_bytes
 * @property-read SupportTicketMessage $message
 * @property-read StoredFile $storedFile
 */
class SupportTicketAttachment extends Model
{
    use HasPublicId;

    protected $guarded = ['id'];

    /**
     * @return BelongsTo<SupportTicketMessage, $this>
     */
    public function message(): BelongsTo
    {
        return $this->belongsTo(SupportTicketMessage::class, 'support_ticket_message_id');
    }

    /**
     * @return BelongsTo<StoredFile, $this>
     */
    public function storedFile(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class);
    }
}
