<?php

namespace App\Domain\Supplier\Exceptions;

use App\Domain\Supplier\Models\SupplierPayable;
use RuntimeException;

/**
 * Why a Supplier payable could not be settled (D25, P13-23).
 *
 * Said without naming the payable, whose page or line says which it is: many
 * refused for one reason are told once (D60).
 *
 * Deliberately not thrown for a payable that is already settled — that is
 * idempotent success, not a refusal, and {@see
 * \App\Domain\Supplier\Actions\SettleSupplierPayable} returns it as such.
 */
class SupplierPayableSettlementRefused extends RuntimeException
{
    public static function notEligible(SupplierPayable $payable): self
    {
        return new self(trans_choice('supplier.admin.payables.refused.not_eligible', 1, ['status' => $payable->status->label()]));
    }

    public static function notEarned(SupplierPayable $payable): self
    {
        return new self(trans_choice('supplier.admin.payables.refused.not_earned', 1));
    }
}
