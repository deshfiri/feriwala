<?php

namespace App\Notifications\Account;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Banij chose the partner's package while they were setting up their account
 * (D103), and said whether the activation payment is still due or waived.
 *
 * Sent so the partner knows why they are not asked to choose a package, and,
 * when it is waived, why they are not asked to pay.
 */
class OnboardingPackageAssigned extends Notification implements ShouldQueue
{
    use Queueable;

    public const EVENT = 'account.onboarding_package_assigned';

    public function __construct(
        public readonly string $package,
        public readonly bool $paymentWaived,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('onboarding.assigned.heading', ['package' => $this->package]))
            ->line(__($this->paymentWaived ? 'onboarding.assigned.waived' : 'onboarding.assigned.due'))
            ->action(__('onboarding.assigned.continue'), route('onboarding.status'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => self::EVENT,
            'package' => $this->package,
            'payment_waived' => $this->paymentWaived,
        ];
    }
}
