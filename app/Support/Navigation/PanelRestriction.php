<?php

namespace App\Support\Navigation;

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;

/**
 * Why a partner's or vendor's whole panel is shut (D147, D148). One screen says
 * either; the values name its lines in `account.panel_restricted`.
 */
enum PanelRestriction: string
{
    case Suspended = 'suspended';
    case Closed = 'closed';

    public static function of(User|Supplier|null $holder): ?self
    {
        $status = $holder instanceof User ? $holder->businessAccount?->status : $holder?->status;

        return match ($status) {
            AccountStatus::Suspended, SupplierStatus::Suspended => self::Suspended,
            AccountStatus::Closed, SupplierStatus::Closed => self::Closed,
            default => null,
        };
    }

    public function title(): string
    {
        return __("account.panel_restricted.{$this->value}.title");
    }
}
