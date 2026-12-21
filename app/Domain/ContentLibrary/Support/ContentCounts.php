<?php

namespace App\Domain\ContentLibrary\Support;

use App\Domain\ContentLibrary\Enums\ContentGroup;
use App\Domain\ContentLibrary\Enums\ContentType;

/** Counts of content by group, put in words: "3 videos and 5 posters". */
class ContentCounts
{
    /**
     * @param  array<string, int>  $groups  how many of each {@see ContentGroup}
     */
    public static function phrase(array $groups): string
    {
        $parts = [];

        foreach (ContentGroup::cases() as $group) {
            if (($groups[$group->value] ?? 0) > 0) {
                $parts[] = trans_choice('content_library.counted.'.$group->value, (int) $groups[$group->value]);
            }
        }

        $last = array_pop($parts);

        return $parts === [] ? (string) $last : implode(', ', $parts).' '.__('content_library.and').' '.$last;
    }

    /**
     * Counts by type, added up by group.
     *
     * @param  iterable<string, int>  $types
     * @return array<string, int>
     */
    public static function byGroup(iterable $types): array
    {
        $groups = [];

        foreach ($types as $type => $count) {
            $group = ContentType::from($type)->group()->value;
            $groups[$group] = ($groups[$group] ?? 0) + (int) $count;
        }

        return $groups;
    }
}
