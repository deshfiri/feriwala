<?php

namespace App\Notifications\Backup;

use App\Domain\Backup\Actions\CheckDatabaseBackups;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * There is no recent copy of the database ({@see CheckDatabaseBackups}). Says
 * when the last good one was; why the tries failed is on the page.
 */
class DatabaseBackupLate extends Notification implements ShouldQueue
{
    use Queueable;

    public const EVENT = 'backup.late';

    public function __construct(
        public readonly ?string $newest,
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
        $newest = $this->newest === null ? null : CarbonImmutable::parse($this->newest)->timezone(config('app.timezone'));

        return (new MailMessage)
            ->error()
            ->subject(__('backups.late.subject'))
            ->line($newest === null
                ? __('backups.late.never')
                : __('backups.late.since', ['when' => $newest->toDayDateTimeString()]))
            ->line(__('backups.late.what_to_do'))
            ->action(__('backups.late.action'), route('admin.backups.index'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['event' => self::EVENT, 'newest' => $this->newest];
    }
}
