<?php

namespace App\Domain\Supplier\Models;

use App\Concerns\HasPublicId;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Supplier registration staff started and have not finished. What was
 * typed is kept encrypted (it can include an ID number) and is never a
 * password: the password is only ever set when the account is created.
 *
 * @property int $id
 * @property string $public_id
 * @property string|null $business_name
 * @property string|null $contact_person_name
 * @property array<string, mixed> $data
 * @property int $created_by
 * @property int $updated_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read User|null $updatedBy
 */
class SupplierDraft extends Model
{
    use HasPublicId;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'data' => 'encrypted:array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
