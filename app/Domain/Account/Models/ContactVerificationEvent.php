<?php

namespace App\Domain\Account\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step in the history of an email address or mobile number being
 * verified: a code sent, verified by code or link, verified by staff after
 * another check, reset, or the contact changed. Append-only.
 *
 * @property int $id
 * @property string $identity_type 'user' or 'supplier'
 * @property int $identity_id
 * @property string $channel 'email' or 'mobile'
 * @property string $event
 * @property string|null $method
 * @property string|null $check_method
 * @property string|null $contact_hint
 * @property int|null $actor_id
 * @property string|null $reason
 * @property string|null $remarks
 * @property string|null $evidence_disk
 * @property string|null $evidence_path
 * @property string|null $evidence_name
 * @property CarbonImmutable $created_at
 * @property-read User|null $actor
 */
class ContactVerificationEvent extends Model
{
    public const UPDATED_AT = null;

    public const CODE_SENT = 'code_sent';

    public const VERIFIED = 'verified';

    public const MANUALLY_VERIFIED = 'manually_verified';

    public const RESET = 'reset';

    public const CONTACT_CHANGED = 'contact_changed';

    public const FAILED = 'failed';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
