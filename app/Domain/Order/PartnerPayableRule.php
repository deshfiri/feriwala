<?php

namespace App\Domain\Order;

use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use Carbon\CarbonImmutable;

/**
 * Since when a storefront sale below its wholesale price is owed to Banij (D71).
 *
 * Stamped once, when the rule was released. A sale delivered before that is
 * never charged: it waits for staff, as every loss did before. With no start
 * recorded nothing is charged at all.
 */
final class PartnerPayableRule
{
    public const STARTS_AT = 'orders.wholesale_shortfall_from';

    public static function startAt(CarbonImmutable $at): void
    {
        app(SettingsRepository::class)->define(self::STARTS_AT, 'orders', SettingType::String, $at->utc()->toIso8601String());
    }

    public static function covers(?CarbonImmutable $deliveredAt): bool
    {
        $from = app(SettingsRepository::class)->get(self::STARTS_AT);

        return $deliveredAt !== null
            && is_string($from) && $from !== ''
            && ! $deliveredAt->lessThan(CarbonImmutable::parse($from));
    }
}
