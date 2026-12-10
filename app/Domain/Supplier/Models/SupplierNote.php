<?php

namespace App\Domain\Supplier\Models;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A note staff keep about a Supplier: what was agreed on a call, what to
 * check next. Internal; never shown to the Supplier.
 *
 * @property int $id
 * @property int $supplier_id
 * @property int $author_id
 * @property string $body
 * @property CarbonImmutable $created_at
 * @property-read User|null $author
 */
class SupplierNote extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
