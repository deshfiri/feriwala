<?php

namespace App\Domain\SupportTicket\Models;

use App\Concerns\HasPublicId;
use App\Domain\Notification\Enums\SmsStatus;
use App\Domain\Notification\Models\SmsMessageRecord;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Enums\SupportDeliveryStatus;
use App\Domain\SupportTicket\Enums\SupportNotificationKind;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One email or SMS a ticket update sends to one person, and how it went.
 *
 * An SMS row hands its text to the SMS channel and keeps the link to that
 * message, whose own status (queued, sent, failed, suppressed) is the truth
 * about it; {@see effectiveStatus()} reads it.
 *
 * @property int $id
 * @property string $public_id
 * @property int $support_ticket_id
 * @property int|null $user_id
 * @property int|null $agent_id
 * @property int|null $support_ticket_message_id
 * @property SupportNotificationKind $kind
 * @property string $channel mail | sms
 * @property string|null $recipient
 * @property SupportTicketStatus $ticket_status the ticket's status when it happened
 * @property SupportDeliveryStatus $status
 * @property int|null $sms_message_id
 * @property int $attempts
 * @property string|null $error
 * @property string $dedupe_key
 * @property CarbonImmutable $occurred_at
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $failed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read SupportTicket $ticket
 * @property-read User|null $user
 * @property-read User|null $agent
 * @property-read SupportTicketMessage|null $message
 * @property-read SmsMessageRecord|null $sms
 */
class SupportNotificationDelivery extends Model
{
    use HasPublicId;

    public const MAIL = 'mail';

    public const SMS = 'sms';

    protected $fillable = [
        'support_ticket_id', 'user_id', 'supplier_id', 'agent_id', 'support_ticket_message_id', 'kind', 'channel',
        'recipient', 'ticket_status', 'status', 'sms_message_id', 'attempts', 'error', 'dedupe_key',
        'occurred_at', 'sent_at', 'failed_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => SupportNotificationKind::class,
            'ticket_status' => SupportTicketStatus::class,
            'status' => SupportDeliveryStatus::class,
            'attempts' => 'integer',
            'occurred_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<SupportTicket, $this>
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The vendor it went to, for a vendor's ticket (D137).
     *
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** Whoever it went to: a partner's member or the vendor. */
    public function recipientModel(): User|Supplier|null
    {
        return $this->user ?? $this->supplier;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    /**
     * @return BelongsTo<SupportTicketMessage, $this>
     */
    public function message(): BelongsTo
    {
        return $this->belongsTo(SupportTicketMessage::class, 'support_ticket_message_id');
    }

    /**
     * @return BelongsTo<SmsMessageRecord, $this>
     */
    public function sms(): BelongsTo
    {
        return $this->belongsTo(SmsMessageRecord::class, 'sms_message_id');
    }

    /**
     * Where it really stands: an SMS handed to the SMS channel is as far along
     * as that message is.
     */
    public function effectiveStatus(): SupportDeliveryStatus
    {
        if ($this->channel !== self::SMS || $this->sms === null) {
            return $this->status;
        }

        return match ($this->sms->status) {
            SmsStatus::Sent => SupportDeliveryStatus::Sent,
            SmsStatus::Failed => SupportDeliveryStatus::Failed,
            SmsStatus::Suppressed => SupportDeliveryStatus::Skipped,
            default => SupportDeliveryStatus::Pending,
        };
    }

    /** Why it failed or was skipped, from the SMS channel when it was an SMS. */
    public function effectiveError(): ?string
    {
        return $this->channel === self::SMS && $this->sms !== null && filled($this->sms->error)
            ? $this->sms->error
            : $this->error;
    }
}
