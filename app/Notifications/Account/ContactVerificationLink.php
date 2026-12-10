<?php

namespace App\Notifications\Account;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Staff sent a code to this person's mobile: where to type it, without having
 * to sign in first. Carries no code.
 */
class ContactVerificationLink extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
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
            ->subject(__('contact_verification.mail.link_subject'))
            ->line(__('contact_verification.mail.link_intro'))
            ->action(__('contact_verification.mail.open_page'), $this->link)
            ->line(__('contact_verification.mail.never_share'));
    }
}
