<?php

namespace App\Domain\Notification\Enums;

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Supplier\Enums\SupplierStatus;

/**
 * Whom a notification goes to among its panel's people: for partners, business
 * accounts (Banij's own customers, never a storefront's shoppers); for vendors,
 * suppliers. The same four choices on both sides.
 */
enum AnnouncementAudience: string
{
    /** Every partner whose account is not closed. */
    case All = 'all';

    /** Partners who are trading (activated). */
    case Activated = 'activated';

    /** Partners still signing up. */
    case Onboarding = 'onboarding';

    /** Partners picked by hand. */
    case Selected = 'selected';

    /**
     * The statuses an audience reaches, partners' or vendors'; null for a
     * hand-picked list.
     *
     * @return list<string>|null
     */
    public function statuses(AnnouncementPanel $panel = AnnouncementPanel::Partner): ?array
    {
        if ($panel === AnnouncementPanel::Vendor) {
            $vendors = fn (callable $keep) => array_values(array_map(
                fn (SupplierStatus $status) => $status->value,
                array_filter(SupplierStatus::cases(), $keep),
            ));

            return match ($this) {
                self::All => $vendors(fn (SupplierStatus $status) => ! $status->isTerminal()),
                self::Activated => $vendors(fn (SupplierStatus $status) => $status->isOperational()),
                // Still applying: neither open for business nor turned away, suspended or closed.
                self::Onboarding => $vendors(fn (SupplierStatus $status) => ! $status->isOperational()
                    && ! in_array($status, [SupplierStatus::Rejected, SupplierStatus::Suspended, SupplierStatus::Closed], true)),
                self::Selected => null,
            };
        }

        $matching = fn (callable $keep) => array_values(array_map(
            fn (AccountStatus $status) => $status->value,
            array_filter(AccountStatus::cases(), $keep),
        ));

        return match ($this) {
            self::All => $matching(fn (AccountStatus $status) => ! $status->isTerminal()),
            self::Activated => $matching(fn (AccountStatus $status) => $status->isActivated()),
            self::Onboarding => $matching(fn (AccountStatus $status) => $status->isOnboarding()),
            self::Selected => null,
        };
    }
}
