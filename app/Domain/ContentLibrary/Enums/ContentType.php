<?php

namespace App\Domain\ContentLibrary\Enums;

/**
 * What a piece of content is for. Each product counts each type on its own:
 * Product Video 01, 02, 03 beside Product Poster 01, 02.
 */
enum ContentType: string
{
    case ProductVideo = 'product_video';
    case PromotionalVideo = 'promotional_video';
    case ProductPoster = 'product_poster';
    case ProductImage = 'product_image';
    case AdCopy = 'ad_copy';
    case ProductDescription = 'product_description';
    case Caption = 'caption';
    case GeneralText = 'general_text';
    case Document = 'document';
    case ExternalLink = 'external_link';
    case Other = 'other';

    public function group(): ContentGroup
    {
        return match ($this) {
            self::ProductVideo, self::PromotionalVideo => ContentGroup::Videos,
            self::ProductPoster => ContentGroup::Posters,
            self::ProductImage => ContentGroup::Images,
            self::AdCopy => ContentGroup::AdCopies,
            self::ProductDescription, self::Caption, self::GeneralText => ContentGroup::Descriptions,
            self::Document => ContentGroup::Documents,
            self::ExternalLink => ContentGroup::Links,
            self::Other => ContentGroup::Other,
        };
    }

    public function label(): string
    {
        return (string) __('content_library.types.'.$this->value);
    }

    /** As it stands in a file's name, in every language. */
    public function fileLabel(): string
    {
        return str_replace('_', ' ', ucwords($this->value, '_'));
    }

    /** @return list<self> the types a file of this kind can be */
    public static function forMime(string $mime): array
    {
        return match (true) {
            str_starts_with($mime, 'video/') => [self::ProductVideo, self::PromotionalVideo, self::Other],
            str_starts_with($mime, 'image/') => [self::ProductImage, self::ProductPoster, self::Other],
            default => [self::Document, self::Other],
        };
    }

    /** @return list<self> */
    public static function forText(): array
    {
        return [self::AdCopy, self::ProductDescription, self::Caption, self::GeneralText];
    }

    /** @return list<self> most videos are a link to one, and are counted with the videos */
    public static function forLink(): array
    {
        return [self::ExternalLink, self::ProductVideo, self::PromotionalVideo];
    }

    /** @return list<self> a picture by its address on another website, counted with the pictures (D123) */
    public static function forImageLink(): array
    {
        return [self::ProductImage, self::ProductPoster];
    }
}
