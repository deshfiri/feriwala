<?php

namespace App\Domain\Notification\Enums;

use App\Domain\Account\Enums\AccountStatus;

/**
 * Which partners an update goes to. Always business accounts — Banij's own
 * customers — and never a storefront's shoppers, who are the partners'.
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
     * The account statuses this audience covers; null for a hand-picked list.
     *
     * @return list<string>|null
     */
    public function statuses(): ?array
    {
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
