<?php

namespace App\Domain\Supplier\Enums;

/**
 * A Supplier-submitted availability change, waiting on Admin authorization
 * before it takes effect (D25, P13-17). Since D131 a vendor sets its own count
 * at once; a request still pending then is `Superseded`, never approved later.
 */
enum StockUpdateStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Superseded = 'superseded';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
            self::Superseded => 'Replaced by the vendor',
        };
    }
}
