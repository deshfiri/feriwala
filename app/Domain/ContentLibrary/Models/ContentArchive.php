<?php

namespace App\Domain\ContentLibrary\Models;

use App\Concerns\HasPublicId;
use App\Domain\Catalog\Models\Product;
use App\Domain\Storage\Models\StoredFile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A ZIP of some of a Product's content (D92), prepared in the background and
 * shared by everybody who asks for the same files until it expires.
 *
 * @property int $id
 * @property string $public_id
 * @property int $product_id
 * @property string $fingerprint
 * @property string $name
 * @property list<int> $item_ids
 * @property list<string> $skipped
 * @property string $status
 * @property string|null $failure
 * @property int $files_total
 * @property int $files_done
 * @property int $bytes_total
 * @property int $bytes_done
 * @property int|null $stored_file_id
 * @property int|null $requested_by
 * @property CarbonImmutable $expires_at
 * @property-read Product $product
 * @property-read StoredFile|null $file
 */
class ContentArchive extends Model
{
    use HasPublicId;

    public const PENDING = 'pending';

    public const PREPARING = 'preparing';

    public const READY = 'ready';

    public const FAILED = 'failed';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'item_ids' => 'array',
            'skipped' => 'array',
            'files_total' => 'integer',
            'files_done' => 'integer',
            'bytes_total' => 'integer',
            'bytes_done' => 'integer',
            'expires_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<StoredFile, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'stored_file_id');
    }

    /** How far along it is, 0 to 100. */
    public function percent(): int
    {
        return match (true) {
            $this->status === self::READY => 100,
            // The last few per cent are putting the finished ZIP in place.
            $this->bytes_total > 0 => (int) min(95, floor($this->bytes_done / $this->bytes_total * 95)),
            default => 0,
        };
    }
}
