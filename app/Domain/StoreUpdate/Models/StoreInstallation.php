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
 * @property list<string>|null $needs what its hosting lacks to update itself, as it last said; null when it never said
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
        return ['seen_at' => 'immutable_datetime', 'needs' => 'array'];
    }

    /**
     * What it lacks, in words, or null when it lacks nothing it has said.
     */
    public function needsInWords(): ?string
    {
        if ($this->needs === null || $this->needs === []) {
            return null;
        }

        return implode(', ', array_map(function (string $need): string {
            [$what, $where] = array_pad(explode(':', $need, 2), 2, '');
            $key = 'store_updates.needs.'.$what;

            return trans()->has($key) ? __($key, ['folder' => $where]) : $need;
        }, $this->needs));
    }
}
