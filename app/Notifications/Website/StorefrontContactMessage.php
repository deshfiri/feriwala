<?php

namespace App\Notifications\Website;

use App\Support\Localization\Locale;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A message a customer left on a partner website's contact form, emailed to
 * the shop's own contact address (storefront API `POST messages`).
 *
 * The recipient is the website's recorded contact email, never one the
 * storefront names, so a storefront credential cannot turn this into a way of
 * mailing anybody. Replying answers the customer.
 */
class StorefrontContactMessage extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $shop,
        public readonly string $name,
        public readonly string $email,
        public readonly ?string $phone,
        public readonly string $subject,
        public readonly string $message,
        public readonly Locale $language,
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
        $lang = $this->language->value;
        $line = fn (string $key, array $replace = []): string => (string) __('website.storefront_messages.contact.'.$key, ['shop' => $this->shop, ...$replace], $lang);

        $mail = (new MailMessage)
            ->from((string) config('mail.from.address'), $this->shop)
            ->replyTo($this->email, $this->name)
            ->subject($line('subject', ['subject' => $this->subject]))
            ->line($line('intro'))
            ->line($line('from', ['name' => $this->name]))
            ->line($line('email', ['email' => $this->email]));

        if ($this->phone !== null && $this->phone !== '') {
            $mail->line($line('phone', ['phone' => $this->phone]));
        }

        foreach (preg_split('/\R{2,}/', $this->message) ?: [] as $paragraph) {
            $mail->line(trim($paragraph));
        }

        return $mail->line($line('reply'))->salutation($this->shop);
    }
}
