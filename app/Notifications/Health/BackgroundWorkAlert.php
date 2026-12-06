<?php

namespace App\Notifications\Health;

use Illuminate\Notifications\Notification;

/**
 * Banij's background work is stuck, still stuck, or working again (Admin →
 * System health): no worker reading the queues, a queue backing up, or jobs
 * failing.
 *
 * Deliberately **not queued**: it is sent because the queues may not be
 * running, so it is written straight to the bell. Carries only which problem
 * and its figures — never a job's payload or error.
 */
class BackgroundWorkAlert extends Notification
{
    /**
     * @param  string  $problem  one of BackgroundWorkHealth's problem keys
     * @param  'started'|'ongoing'|'resolved'  $state
     * @param  array<string, int|string|null>  $figures
     */
    public function __construct(
        public readonly string $problem,
        public readonly string $state,
        public readonly array $figures = [],
    ) {}

    public function event(): string
    {
        return $this->state === 'resolved' ? 'health.resolved' : 'health.'.$this->problem;
    }

    /**
     * @return array<int, string>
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
            'event' => $this->event(),
            'problem' => $this->problem,
            'state' => $this->state,
            ...$this->figures,
        ];
    }
}
