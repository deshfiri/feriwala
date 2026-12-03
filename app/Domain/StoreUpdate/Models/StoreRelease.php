<?php

namespace App\Domain\StoreUpdate\Models;

use App\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One signed version of the storefront (D49).
 *
 * @property int $id
 * @property string $public_id
 * @property string $version
 * @property int $version_order
 * @property string|null $notes
 * @property string|null $commit
 * @property string $manifest the exact bytes that were signed
 * @property string $signature base64
 * @property int $size
 * @property int $pieces
 * @property string $status receiving, ready or withdrawn
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable $created_at
 */
class StoreRelease extends Model
{
    use HasPublicId;

    public const RECEIVING = 'receiving';

    public const READY = 'ready';

    public const WITHDRAWN = 'withdrawn';

    protected $guarded = [];

    protected $hidden = ['manifest', 'signature'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['ready_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    public static function isVersion(string $version): bool
    {
        return preg_match('/^(0|[1-9]\d{0,4})\.(0|[1-9]\d{0,4})\.(0|[1-9]\d{0,4})$/D', $version) === 1;
    }

    /** A number that puts versions in order. */
    public static function orderOf(string $version): int
    {
        [$major, $minor, $patch] = array_map('intval', explode('.', $version));

        return $major * 10_000_000_000 + $minor * 100_000 + $patch;
    }

    public function piecePath(int $piece): string
    {
        return config('store_updates.folder').'/'.$this->version.'/'.$piece;
    }

    /**
     * @return list<string>
     */
    public function pieceHashes(): array
    {
        return array_values((array) (json_decode($this->manifest, true)['package']['chunks'] ?? []));
    }
}
