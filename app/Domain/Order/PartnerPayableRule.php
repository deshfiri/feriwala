<?php

namespace App\Domain\Order;

use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use Carbon\CarbonImmutable;

/**
 * When a storefront sale below its wholesale price was first owed to Banij (D72).
 *
 * Stamped once, when the rule was released, and kept as that record. Since the
 * owner's decision of 2026-12-18 it no longer limits anything: every loss is
 * owed, whenever it was delivered (`storefront-profit:charge-losses` charges the
 * ones left waiting from before).
 */
final class PartnerPayableRule
{
    public const STARTS_AT = 'orders.wholesale_shortfall_from';

    public static function startAt(CarbonImmutable $at): void
    {
        app(SettingsRepository::class)->define(self::STARTS_AT, 'orders', SettingType::String, $at->utc()->toIso8601String());
    }
}
