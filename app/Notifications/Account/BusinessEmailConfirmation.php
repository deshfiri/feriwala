<?php

namespace App\Notifications\Account;

use App\Domain\Account\Actions\VerifyBusinessContact;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The link that proves a business email during onboarding (D113), sent to the
 * address itself. It works for {@see VerifyBusinessContact::LINK_MINUTES}
 * minutes, without signing in.
 */
class BusinessEmailConfirmation extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $link,
        public readonly string $business,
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
            ->subject(__('onboarding.contact.mail.subject'))
            ->line(__('onboarding.contact.mail.intro', ['business' => $this->business]))
            ->action(__('onboarding.contact.mail.action'), $this->link)
            ->line(__('onboarding.contact.mail.expires', ['minutes' => VerifyBusinessContact::LINK_MINUTES]))
            ->line(__('onboarding.contact.mail.not_you'));
    }
}
