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

    /** What a partner buys from Banij, for themself or for their own stock. */
    case Wholesale = 'wholesale';

    /** The goods Banij buys from a vendor, at the rate agreed with them. */
    case Vendor = 'vendor';

    public static function forPartnerSelling(string $paymentMethod): self
    {
        return $paymentMethod === self::COD ? self::PartnerCod : self::PartnerOnline;
    }

    /** The payment method whose rate this is; null where how it is paid makes no difference. */
    public function paymentMethod(): ?string
    {
        return match ($this) {
            self::PartnerCod => self::COD,
            self::PartnerOnline => self::ONLINE,
            self::Wholesale, self::Vendor => null,
        };
    }

    /** The rate the same order would have had, paid the other way; null where there is no other way. */
    public function otherWayOfPaying(): ?self
    {
        return match ($this) {
            self::PartnerCod => self::PartnerOnline,
            self::PartnerOnline => self::PartnerCod,
            self::Wholesale, self::Vendor => null,
        };
    }

    public function label(): string
    {
        return __('platform_fee.categories.'.$this->value);
    }
}
