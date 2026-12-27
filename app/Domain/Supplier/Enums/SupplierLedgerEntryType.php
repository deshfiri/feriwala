<?php

namespace App\Domain\Supplier\Enums;

use App\Domain\Wallet\Enums\BalanceType;
use App\Domain\Wallet\Enums\LedgerDirection;
use App\Domain\Wallet\Enums\LedgerTransactionType;

/**
 * What moved in a Supplier's own ledger (D25, P13-23/P13-24).
 *
 * Mirrors {@see LedgerTransactionType}'s direction and
 * reason/actor rules, at the smaller scale this wallet needs. Two entries carry
 * more than one bucket at once rather than each needing a type of their own:
 *
 *   - {@see PayableReversalDebit} debits `total` by whatever is available and
 *     raises `recovery` by whatever is not (P13-25's settlement-side clawback),
 *     in one entry rather than two — a partial reversal that could only ever be
 *     "all debit" or "all recovery" would not fit the case that is genuinely
 *     both.
 *   - {@see WithdrawalPaidDebit} debits `total` and lowers `reserved` together,
 *     because a paid withdrawal both leaves the wallet and stops being held.
 */
enum SupplierLedgerEntryType: string
{
    /** A payable settled into the wallet (P13-23). */
    case SettlementCredit = 'settlement_credit';

    /** A settled payable was reversed by a return arriving afterwards (P13-25). */
    case PayableReversalDebit = 'payable_reversal_debit';

    /** A withdrawal request set money aside, spendable no longer (P13-24). */
    case WithdrawalReserved = 'withdrawal_reserved';

    /** A withdrawal was rejected or failed: its reservation is given back. */
    case WithdrawalReservationReleased = 'withdrawal_reservation_released';

    /** A withdrawal was paid: the reservation becomes a real debit. */
    case WithdrawalPaidDebit = 'withdrawal_paid_debit';

    /** A correction made by a person, not a workflow. */
    case ManualAdjustment = 'manual_adjustment';

    /**
     * The configured percentage of a payable's gross amount, charged the
     * moment its order reaches Delivered — identically for every account
     * type, and independent of whether the payable itself has settled
     * (D-new). History only: the Platform fee replaced it (D140).
     */
    case DeliverySuccessFeeDebit = 'delivery_success_fee_debit';

    /** The Platform fee on a payable Banij paid, out of that same money (D140). */
    case PlatformFeeDebit = 'platform_fee_debit';

    /** Its share given back: units came off a payable already paid (D140). */
    case PlatformFeeRefundCredit = 'platform_fee_refund_credit';

    /*
     * Converting platform credit into withdrawable money: the two halves of
     * one decision, each its own entry, sharing a conversion reference. The
     * total does not change.
     */
    case BalanceConversionDebit = 'balance_conversion_debit';
    case BalanceConversionCredit = 'balance_conversion_credit';

    public function direction(): ?LedgerDirection
    {
        return match ($this) {
            self::SettlementCredit, self::PlatformFeeRefundCredit, self::BalanceConversionCredit => LedgerDirection::Credit,
            self::PayableReversalDebit, self::WithdrawalPaidDebit, self::DeliverySuccessFeeDebit, self::PlatformFeeDebit,
            self::BalanceConversionDebit => LedgerDirection::Debit,
            self::WithdrawalReserved, self::WithdrawalReservationReleased, self::ManualAdjustment => null,
        };
    }

    /**
     * The kind of money a credit of this type brings in, where nobody has to
     * choose (D-new): what a Supplier earned is withdrawable, and so is a fee
     * taken out of it and given back. A manual adjustment returns null —
     * whether money can leave the platform is a decision, never a default.
     */
    public function creditBalanceType(): ?BalanceType
    {
        return match ($this) {
            self::SettlementCredit, self::PlatformFeeRefundCredit, self::BalanceConversionCredit => BalanceType::Withdrawable,
            self::BalanceConversionDebit => BalanceType::PlatformCredit,
            default => null,
        };
    }

    public function isConversion(): bool
    {
        return $this === self::BalanceConversionDebit || $this === self::BalanceConversionCredit;
    }

    /**
     * Whether a person has to say why.
     *
     * A reversal and a released reservation both answer a question an auditor
     * will ask ("why did this shrink?"); a settlement or a paid withdrawal
     * explains itself through the payable or withdrawal it points at.
     */
    public function requiresReason(): bool
    {
        return match ($this) {
            self::PayableReversalDebit, self::WithdrawalReservationReleased, self::ManualAdjustment,
            self::BalanceConversionDebit, self::BalanceConversionCredit => true,
            // Explains itself through the payable and order it points at.
            self::SettlementCredit, self::WithdrawalReserved, self::WithdrawalPaidDebit, self::DeliverySuccessFeeDebit,
            self::PlatformFeeDebit, self::PlatformFeeRefundCredit => false,
        };
    }

    public function requiresActor(): bool
    {
        return $this === self::ManualAdjustment || $this->isConversion();
    }

    public function label(): string
    {
        return match ($this) {
            self::SettlementCredit => 'Payable settlement',
            self::PayableReversalDebit => 'Reversal',
            self::WithdrawalReserved => 'Withdrawal reserved',
            self::WithdrawalReservationReleased => 'Withdrawal reservation released',
            self::WithdrawalPaidDebit => 'Withdrawal paid',
            self::ManualAdjustment => 'Manual adjustment',
            self::DeliverySuccessFeeDebit => 'Delivery success fee',
            self::PlatformFeeDebit => __('platform_fee.vendor_ledger.charged'),
            self::PlatformFeeRefundCredit => __('platform_fee.vendor_ledger.given_back'),
            self::BalanceConversionDebit => 'Converted from platform credit',
            self::BalanceConversionCredit => 'Converted to withdrawable',
        };
    }
}
