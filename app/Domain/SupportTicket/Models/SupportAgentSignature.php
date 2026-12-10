<?php

namespace App\Domain\SupportTicket\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How one support agent signs the emails their replies send. Kept by the agent
 * (Support → My signature) or by whoever manages support settings.
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $full_name
 * @property string|null $designation
 * @property string|null $department
 * @property string|null $custom_signature
 * @property int|null $updated_by
 * @property CarbonImmutable|null $updated_at
 * @property-read User $user
 */
class SupportAgentSignature extends Model
{
    protected $fillable = ['user_id', 'full_name', 'designation', 'department', 'custom_signature', 'updated_by'];

    protected function casts(): array
    {
        return ['updated_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Whether anything was filled in at all; an empty row signs like no row. */
    public function isConfigured(): bool
    {
        return filled($this->custom_signature) || filled($this->full_name) || filled($this->designation) || filled($this->department);
    }
}
