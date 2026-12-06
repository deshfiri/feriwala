<?php

namespace App\Notifications\Access;

use App\Domain\Access\Enums\StaffChangeRequestStatus;
use App\Domain\Access\Models\StaffChangeRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the Super Admin who asked whether the other Super Admin approved the
 * change (and it was made) or rejected it (and nothing changed).
 */
class StaffChangeDecided extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public StaffChangeRequest $request,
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
        $approved = $this->approved();

        return (new MailMessage)
            ->subject(__($approved ? 'access.requests.mail.approved_subject' : 'access.requests.mail.rejected_subject'))
            ->line(__($approved ? 'access.requests.mail.approved_line' : 'access.requests.mail.rejected_line', [
                'name' => $this->request->subject->name,
                'change' => __('access.requests.change.'.$this->request->change->value),
            ]))
            ->action(__('access.requests.mail.review'), route('admin.staff.show', $this->request->subject->public_id));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => $this->approved() ? 'access.change_approved' : 'access.change_rejected',
            'request' => $this->request->public_id,
            'staff' => $this->request->subject->public_id,
            'change' => $this->request->change->value,
        ];
    }

    protected function approved(): bool
    {
        return $this->request->status === StaffChangeRequestStatus::Approved;
    }
}
