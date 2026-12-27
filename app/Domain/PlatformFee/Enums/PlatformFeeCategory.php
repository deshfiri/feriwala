<?php

namespace App\Domain\PlatformFee\Enums;

/**
 * What a Platform fee is charged on (D140). Each has a rate of its own, switched
 * on and set on its own.
 */
enum PlatformFeeCategory: string
{
    /** How a partner website's customer pays. */
    public const COD = 'cod';

    public const ONLINE = 'online';

    /** A partner website's order, paid in cash on delivery. */
    case PartnerCod = 'partner_cod';

    /** A partner website's order, paid online. */
    case PartnerOnline = 'partner_online';

    public static function forPartnerSelling(string $paymentMethod): self
    {
        return $paymentMethod === self::COD ? self::PartnerCod : self::PartnerOnline;
    }

    /** The payment method whose rate this is. */
    public function paymentMethod(): string
    {
        return match ($this) {
            self::PartnerCod => self::COD,
            self::PartnerOnline => self::ONLINE,
        };
    }

    /** The rate the same order would have had, paid the other way. */
    public function otherWayOfPaying(): self
    {
        return match ($this) {
            self::PartnerCod => self::PartnerOnline,
            self::PartnerOnline => self::PartnerCod,
        };
    }

    public function label(): string
    {
        return __('platform_fee.categories.'.$this->value);
    }
}
