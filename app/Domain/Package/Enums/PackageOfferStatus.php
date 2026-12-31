<?php

namespace App\Domain\Package\Enums;

use App\Domain\Package\Data\PackagePrice;
use App\Support\Status\HasTranslatedLabel;

/**
 * Where a package's offer stands (D156).
 *
 * Read from the clock by {@see PackagePrice}, never stored, so there is no
 * status to move and none that can be out of date.
 */
enum PackageOfferStatus: string
{
    use HasTranslatedLabel;

    case Scheduled = 'scheduled';
    case Active = 'active';
    case Expired = 'expired';
    case Disabled = 'disabled';

    protected static function statusLabelGroup(): string
    {
        return 'package_offer';
    }

    public function tone(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::Scheduled => 'info',
            self::Expired => 'warning',
            self::Disabled => 'neutral',
        };
    }

    /** Running now, or set to: what ending an offer can end. */
    public function isLive(): bool
    {
        return $this === self::Active || $this === self::Scheduled;
    }
}
