<?php

namespace App\Notifications\Access;

use App\Domain\Access\Models\StaffChangeRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tells a Super Admin that a change asked of them was taken back, so there is
 * nothing left to decide.
 */
class StaffChangeWithdrawn extends Notification implements ShouldQueue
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
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => 'access.change_withdrawn',
            'request' => $this->request->public_id,
            'staff' => $this->request->subject->public_id,
            'change' => $this->request->change->value,
        ];
    }
}
