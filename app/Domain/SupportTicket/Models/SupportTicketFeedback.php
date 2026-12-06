<?php

namespace App\Domain\SupportTicket\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A partner's 1–5 rating of one resolution cycle. One per cycle.
 *
 * @property int $support_ticket_id
 * @property int $resolution_cycle
 * @property int $author_id
 * @property int $rating
 * @property string|null $comment
 * @property CarbonImmutable $created_at
 */
class SupportTicketFeedback extends Model
{
    protected $table = 'support_ticket_feedback';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
