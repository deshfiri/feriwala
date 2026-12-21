<?php

namespace App\Domain\Catalog\Models;

use App\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Words that find the same products (D97): shoe, juta, জুতা. Staff keep them.
 *
 * @property int $id
 * @property string $public_id
 * @property list<string> $words
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SearchWordGroup extends Model
{
    use HasPublicId;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['words' => 'array'];
    }
}
