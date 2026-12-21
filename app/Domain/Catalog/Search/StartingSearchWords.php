<?php

namespace App\Domain\Catalog\Search;

use App\Domain\Catalog\Models\SearchWordGroup;

/**
 * The common shopping words the search begins with (D97), in English, in Bangla
 * and in Bangla typed in English letters. Added once; from then on they are
 * staff's to change on Admin → Catalogue → Search words.
 */
class StartingSearchWords
{
    public const FILE = 'data/search-words.json';

    public function add(): void
    {
        if (SearchWordGroup::query()->exists()) {
            return;
        }

        /** @var list<list<string>> $groups */
        $groups = json_decode((string) file_get_contents(resource_path(self::FILE)), true, flags: JSON_THROW_ON_ERROR);

        foreach ($groups as $words) {
            SearchWordGroup::query()->create(['words' => $words]);
        }
    }
}
