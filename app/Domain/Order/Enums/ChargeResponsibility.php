<?php

namespace App\Domain\Order\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * Who staff say bears a delivery outcome's charges (D55). There is no default:
 * staff always choose. Shared splits the amount across parties exactly.
 */
enum ChargeResponsibility: string
{
    /**
     * Who staff may name for a delivery or return charge (D55, amended
     * 2026-12-14, Project Owner: "the charge responsibility will be Banij and
     * partner"). The other cases stay for what was recorded before.
     *
     * @var list<self>
     */
    public const CHOSEN = [self::Partner, self::Banij];

    use HasTranslatedLabel;

    case Partner = 'partner';
    case Banij = 'banij';
    case Customer = 'customer';
    case Courier = 'courier';
    case Shared = 'shared';

    /** The one party this stands for, or null when it is shared. */
    public function party(): ?ChargeParty
    {
        return $this === self::Shared ? null : ChargeParty::from($this->value);
    }

    protected static function statusLabelGroup(): string
    {
        return 'charge_responsibility';
    }
}
