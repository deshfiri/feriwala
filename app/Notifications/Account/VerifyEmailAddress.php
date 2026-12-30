<?php

namespace App\Notifications\Account;

use App\Domain\Account\Registration\VerificationEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Verifies an email address by its link, or by the code under it (D152).
 *
 * Sent at once rather than queued: a code is a credential, and a queued job
 * would keep it, readable, in the queue store until it ran.
 */
class VerifyEmailAddress extends Notification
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
            ->subject(__('auth.verify.mail.subject'))
            ->greeting(__('auth.verify.mail.greeting'))
            ->line(__('auth.verify.mail.link'))
            ->action(__('auth.verify.mail.action'), $this->link)
            ->line(__('auth.verify.mail.code'))
            ->line('**'.$this->code.'**')
            ->line(__('auth.verify.mail.expires', ['minutes' => VerificationEmail::MINUTES]))
            ->line(__('auth.verify.mail.not_you'));
    }
}
