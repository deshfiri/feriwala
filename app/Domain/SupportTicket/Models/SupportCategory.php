<?php

namespace App\Domain\SupportTicket\Models;

use App\Concerns\HasPublicId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a ticket is about, and which department it goes to first. Disabled,
 * never deleted, once a ticket uses it.
 *
 * @property int $id
 * @property string $public_id
 * @property string $key
 * @property string $name
 * @property string|null $name_bn
 * @property int|null $support_department_id
 * @property list<string>|null $related_kinds
 * @property bool $is_active
 * @property int $sort_order
 * @property-read SupportDepartment|null $department
 */
class SupportCategory extends Model
{
    use HasPublicId;

    /** The records a ticket may point at. */
    public const RELATED_KINDS = ['order', 'product', 'website', 'payment'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'related_kinds' => 'array'];
    }

    /**
     * @return BelongsTo<SupportDepartment, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(SupportDepartment::class, 'support_department_id');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** The name in the reader's language. */
    public function displayName(): string
    {
        return app()->getLocale() === 'bn' && filled($this->name_bn) ? (string) $this->name_bn : $this->name;
    }

    /**
     * @return list<string>
     */
    public function relatedKinds(): array
    {
        return array_values(array_intersect(self::RELATED_KINDS, $this->related_kinds ?? []));
    }
}
