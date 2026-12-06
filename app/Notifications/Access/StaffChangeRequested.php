<?php

namespace App\Notifications\Access;

use App\Domain\Access\Models\StaffChangeRequest;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a Super Admin that another Super Admin asks to change their login, and
 * that nothing happens unless they approve it.
 */
class StaffChangeRequested extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public StaffChangeRequest $request,
        public User $requester,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('access.requests.mail.requested_subject'))
            ->line(__('access.requests.mail.requested_line', [
                'name' => $this->requester->name,
                'change' => __('access.requests.change.'.$this->request->change->value),
            ]))
            ->line(__('access.requests.mail.requested_nothing_yet'))
            ->action(__('access.requests.mail.review'), route('admin.staff.show', $this->request->subject->public_id));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => 'access.change_requested',
            'request' => $this->request->public_id,
            'staff' => $this->request->subject->public_id,
            'change' => $this->request->change->value,
        ];
    }
}
