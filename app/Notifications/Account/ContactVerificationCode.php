<?php

namespace App\Notifications\Account;

use App\Domain\Account\VerificationCodes;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An email verification code, with a link to the page where it is typed.
 *
 * Sent at once rather than queued: a code is a credential, and a queued job
 * would keep it, readable, in the queue store until it ran.
 */
class ContactVerificationCode extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly string $link,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('contact_verification.mail.code_subject'))
            ->line(__('contact_verification.mail.code_intro'))
            ->line('**'.$this->code.'**')
            ->line(__('contact_verification.mail.code_expiry', ['minutes' => intdiv(VerificationCodes::TTL_SECONDS, 60)]))
            ->action(__('contact_verification.mail.open_page'), $this->link)
            ->line(__('contact_verification.mail.never_share'));
    }
}
