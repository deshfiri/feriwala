<?php

namespace App\Domain\Learning\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * Who a learning video is for (D112): partners, vendors, or both. Each sees in
 * their own Learning Center only the videos meant for them.
 */
enum LearningAudience: string
{
    use HasTranslatedLabel;

    case Partners = 'partners';
    case Vendors = 'vendors';
    case Everyone = 'everyone';

    /** Whether someone on this side (Partners or Vendors) sees a video meant for this audience. */
    public function reaches(self $side): bool
    {
        return $this === self::Everyone || $this === $side;
    }

    /**
     * The audiences a side sees.
     *
     * @return list<string>
     */
    public static function seenBy(self $side): array
    {
        return [$side->value, self::Everyone->value];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $audience) => $audience->value, self::cases());
    }

    protected static function statusLabelGroup(): string
    {
        return 'learning_audience';
    }
}
