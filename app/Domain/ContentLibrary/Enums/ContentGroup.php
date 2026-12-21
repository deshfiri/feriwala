<?php

namespace App\Domain\ContentLibrary\Enums;

/**
 * What a Partner filters by and what a ZIP's folders are: several types of
 * content that are the same kind of thing to somebody looking for it.
 */
enum ContentGroup: string
{
    case Videos = 'videos';
    case Posters = 'posters';
    case Images = 'images';
    case AdCopies = 'ad_copies';
    case Descriptions = 'descriptions';
    case Documents = 'documents';
    case Links = 'links';
    case Other = 'other';

    /** @return list<ContentType> */
    public function types(): array
    {
        return array_values(array_filter(ContentType::cases(), fn (ContentType $type) => $type->group() === $this));
    }

    /** @return list<string> */
    public function typeValues(): array
    {
        return array_map(fn (ContentType $type) => $type->value, $this->types());
    }

    /** The folder it goes in inside a ZIP. English, as the file names are. */
    public function folder(): string
    {
        return match ($this) {
            self::Videos => 'Videos',
            self::Posters => 'Posters',
            self::Images => 'Images',
            self::AdCopies => 'Ad Copies',
            self::Descriptions => 'Descriptions',
            self::Documents => 'Documents',
            self::Links => 'Links',
            self::Other => 'Other',
        };
    }
}
