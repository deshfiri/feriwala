<?php

namespace App\Domain\SupportTicket\Models;

use App\Concerns\HasPublicId;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One of Banij's support teams. Staff join it; a category routes new tickets
 * to it. Deactivated rather than deleted once tickets point at it.
 *
 * @property int $id
 * @property string $public_id
 * @property string $key
 * @property string $name
 * @property string|null $description
 * @property bool $is_active
 */
class SupportDepartment extends Model
{
    use HasPublicId;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'support_department_members')->withTimestamps();
    }
}
