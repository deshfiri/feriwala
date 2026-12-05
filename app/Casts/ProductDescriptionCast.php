<?php

namespace App\Casts;

use App\Domain\Catalog\ProductDescription;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A product description, made safe on every write.
 *
 * Whatever writes it — the editor, an import, the API, a seeder — what reaches
 * the column is {@see ProductDescription::forStorage()}: cleaned HTML, or null.
 * Rows from before the editor are read back as they are; the readers in
 * {@see ProductDescription} take plain text and HTML alike.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
class ProductDescriptionCast implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : ProductDescription::forStorage((string) $value);
    }
}
