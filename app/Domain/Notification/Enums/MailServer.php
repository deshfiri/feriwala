<?php

namespace App\Domain\Notification\Enums;

/**
 * The two outgoing mail servers, set apart in Settings → Messaging.
 *
 * Banij's own mail (accounts, staff alerts, partner updates) goes through the
 * platform server; email a partner's storefront sends its shoppers goes
 * through the storefront server, so one being blocked or rate-limited never
 * stops the other. Until the storefront server is set up it borrows the
 * platform's, and until either is set up mail goes out as `.env` says.
 */
enum MailServer: string
{
    case Platform = 'platform';
    case Storefront = 'storefront';

    /** Where its settings live. The platform's keep their original keys. */
    public function prefix(): string
    {
        return match ($this) {
            self::Platform => 'mail.smtp.',
            self::Storefront => 'mail.storefront_smtp.',
        };
    }

    /** The Laravel mailer that sends through it (config/mail.php). */
    public function mailer(): string
    {
        return match ($this) {
            self::Platform => 'smtp',
            self::Storefront => 'storefront',
        };
    }
}
