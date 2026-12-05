<?php

namespace App\Domain\StoreUpdate\Models;

use App\Concerns\HasPublicId;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
 * @property CarbonImmutable|null $released_at when every store could have it (D51)
 * @property int|null $released_by
 * @property CarbonImmutable $created_at
 * @property-read User|null $releasedBy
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
        return ['ready_at' => 'immutable_datetime', 'released_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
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

    /**
     * The newest version every store may have: released, and not taken back (D51).
     */
    public static function newestReleased(): ?self
    {
        /** @var self|null $release */
        $release = self::query()->where('status', self::READY)->whereNotNull('released_at')->orderByDesc('version_order')->first();

        return $release;
    }

    /** The newest version Banij holds, released or not. */
    public static function newestReady(): ?self
    {
        /** @var self|null $release */
        $release = self::query()->where('status', self::READY)->orderByDesc('version_order')->first();

        return $release;
    }

    public function isReleased(): bool
    {
        return $this->released_at !== null && $this->status === self::READY;
    }

    public function isNewerThan(?string $version): bool
    {
        return $version === null || ! self::isVersion($version) || self::orderOf($version) < $this->version_order;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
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
