<?php

namespace App\Notifications\Account;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a staff member that a Super Admin changed their login (D107): which
 * details, never their values, so a change nobody expected is noticed.
 */
class StaffLoginChanged extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $changed  name, email, mobile or password
     */
    public function __construct(public readonly array $changed) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $labels = array_map(fn (string $field) => __('staff_login.fields.'.$field), $this->changed);

        $mail = (new MailMessage)
            ->subject(__('staff_login.mail.subject'))
            ->line(__('staff_login.mail.changed', ['what' => implode(', ', $labels)]));

        if (in_array('password', $this->changed, true)) {
            $mail->line(__('staff_login.mail.signed_out'));
        }

        return $mail->line(__('staff_login.mail.not_you'));
    }
}
