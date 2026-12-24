<?php

namespace App\Domain\ContentLibrary\Support;

use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Enums\ContentGroup;
use App\Domain\ContentLibrary\Models\ContentItem;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * What a downloaded file is called (D92): the product's name today, then the
 * type and serial. Where a file is kept says nothing about its name.
 */
class ContentFileNames
{
    /** Leaves room for the type, serial and ending within what a phone or PC takes. */
    private const PRODUCT_LENGTH = 110;

    /** VOF-Mini-Sewing-Machine-Product-Video-01.mp4 */
    public static function of(ContentItem $item, Product $product): string
    {
        $serial = $item->serial === null ? '' : '-'.ContentItem::number($item->serial);

        return self::product($product).'-'.self::clean($item->type->fileLabel()).$serial.'.'.self::extension($item);
    }

    /** VOF-Mini-Sewing-Machine-Content.zip, or -Videos.zip for one kind. */
    public static function archive(Product $product, ?ContentGroup $group = null): string
    {
        return self::product($product).'-'.self::clean($group?->folder() ?? 'Content').'.zip';
    }

    public static function extension(ContentItem $item): string
    {
        if ($item->body !== null) {
            return 'txt';
        }

        if ($item->isImageLink()) {
            return ExternalImage::extension($item->link_mime_type);
        }

        $extension = strtolower(pathinfo((string) $item->file?->path, PATHINFO_EXTENSION));

        return preg_match('/^[a-z0-9]{1,8}$/', $extension) === 1 ? $extension : 'bin';
    }

    /**
     * The header that saves a file under this name: as it is, Bangla included, for
     * browsers of today, and in plain letters for anything that reads no other.
     */
    public static function disposition(string $name): string
    {
        $plain = trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) ?? '', '-');

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, ltrim($plain, '.-') ?: 'content');
    }

    protected static function product(Product $product): string
    {
        return rtrim(mb_substr(self::clean($product->name), 0, self::PRODUCT_LENGTH), '-') ?: 'Product-'.self::clean($product->sku);
    }

    /** Letters and digits of any script, joined by hyphens: nothing a path could be made of. */
    protected static function clean(string $text): string
    {
        return trim(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '-', $text) ?? '', '-');
    }
}
