<?php

namespace App\Domain\Order\Policies;

use App\Domain\Account\Enums\AccountPermission;
use App\Domain\Order\Enums\PartnerPayableStatus;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Wallet\Policies\WalletPolicy;
use App\Models\User;

/**
 * Who may read what a Partner owes, and who may pay it (D72).
 *
 * Staff read every Partner's with the same right as their wallets. A Partner's
 * people read their own business's by membership; paying it moves the business's
 * money, so it takes whoever may ask for a withdrawal.
 *
 * Adding a due by hand (D122), and adjusting or cancelling any payable (D126),
 * decide what a Partner owes and can give money back, so they take the right
 * that moves a wallet by hand: `wallet.adjust_wallet`, behind a freshly
 * confirmed password on the routes.
 */
class PartnerPayablePolicy
{
    public function viewAny(User $user): bool
    {
        return WalletPolicy::canViewAny($user);
    }

    public function view(User $user, PartnerPayable $payable): bool
    {
        return $this->belongsTo($user, $payable) || WalletPolicy::canViewAny($user);
    }

    public function settle(User $user, PartnerPayable $payable): bool
    {
        return $this->belongsTo($user, $payable)
            && ($user->accountRole()?->hasPermission(AccountPermission::UpdateAccount) ?? false);
    }

    public function raise(User $user): bool
    {
        return WalletPolicy::canAdjust($user);
    }

    /** Any payable, paid or not, until it is cancelled (D126). */
    public function adjust(User $user, PartnerPayable $payable): bool
    {
        return WalletPolicy::canAdjust($user) && $payable->status !== PartnerPayableStatus::Cancelled;
    }

    protected function belongsTo(User $user, PartnerPayable $payable): bool
    {
        return $user->businessAccount !== null && $user->businessAccount->id === $payable->business_account_id;
    }
}
