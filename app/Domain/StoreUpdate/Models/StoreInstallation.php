<?php

namespace App\Domain\StoreUpdate\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * The version a store said it runs, and when.
 *
 * @property int $id
 * @property int $website_id
 * @property string $version
 * @property string|null $php
 * @property CarbonImmutable $seen_at
 */
class StoreInstallation extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['seen_at' => 'immutable_datetime'];
    }
}
