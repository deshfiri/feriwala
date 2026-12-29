<?php

namespace App\Notifications\Account;

/**
 * Tells an account holder that their suspension now ends at another time, or no
 * longer ends by itself (D149). As with {@see AccountSuspended}, never why.
 */
class AccountSuspensionChanged extends AccountSuspended
{
    protected function event(): string
    {
        return 'account.suspension_changed';
    }

    protected function words(): array
    {
        return [
            __('account.suspension.mail.changed_subject'),
            __($this->until === null ? 'account.suspension.mail.changed_open_ended' : 'account.suspension.mail.changed_line'),
        ];
    }
}
