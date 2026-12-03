<?php

namespace App\Domain\Risk\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * What a courier service last answered about a customer's number (D47). The
 * number itself is not here, only its keyed hash.
 *
 * @property int $id
 * @property string $mobile_hash
 * @property string $provider
 * @property list<array<string, mixed>> $records
 * @property CarbonImmutable $checked_at
 */
class CourierCustomerCheck extends Model
{
    /** Kept no longer than the services' own terms allow. */
    public const KEEP_DAYS = 30;

    public $timestamps = false;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['records' => 'array', 'checked_at' => 'immutable_datetime'];
    }
}
