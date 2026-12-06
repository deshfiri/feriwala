<?php

namespace App\Domain\SupportTicket\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * When one person last read one ticket. Per person, never per ticket.
 *
 * @property int $support_ticket_id
 * @property int $user_id
 * @property CarbonImmutable $last_read_at
 */
class SupportTicketRead extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['last_read_at' => 'immutable_datetime'];
    }
}
