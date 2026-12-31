<?php

namespace App\Domain\Notification\Jobs;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Notification\Enums\AnnouncementPanel;
use App\Domain\Notification\Enums\AnnouncementStatus;
use App\Domain\Notification\Models\Announcement;
use App\Domain\Notification\Models\AnnouncementDelivery;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use App\Notifications\Announcements\AnnouncementMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Sends one batch of recipients a notification, channel by channel: partners'
 * business accounts (to their owner) or vendors.
 *
 * Each recipient and channel is claimed with one row before anything is sent,
 * so a retried batch never reaches anybody twice. An SMS goes only to a
 * verified Bangladeshi mobile: anybody abroad, or with no verified number, is
 * recorded as skipped rather than failed. The last batch to finish marks the
 * notification sent.
 */
class DeliverAnnouncement implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @param  list<int>  $recipientIds  business account ids (partners) or supplier ids (vendors)
     */
    public function __construct(
        public readonly int $announcementId,
        public readonly array $recipientIds,
    ) {}

    public function handle(): void
    {
        $announcement = Announcement::query()->find($this->announcementId);

        if ($announcement === null) {
            return;
        }

        if ($announcement->panel === AnnouncementPanel::Vendor) {
            foreach (Supplier::query()->whereIn('id', $this->recipientIds)->get() as $supplier) {
                foreach ($announcement->channels as $channel) {
                    $this->deliver($announcement, ['supplier_id' => $supplier->id], $supplier, null, $channel);
                }
            }
        } else {
            foreach (BusinessAccount::query()->whereIn('id', $this->recipientIds)->with('owner')->get() as $account) {
                $owner = $account->owner;

                foreach ($announcement->channels as $channel) {
                    $this->deliver($announcement, ['business_account_id' => $account->id], $owner, $owner?->id, $channel);
                }
            }
        }

        $this->markSentWhenDone($announcement);
    }

    /**
     * @param  array<string, int>  $recipient
     */
    protected function deliver(Announcement $announcement, array $recipient, User|Supplier|null $notifiable, ?int $userId, string $channel): void
    {
        $claim = AnnouncementDelivery::query()->firstOrCreate(
            ['announcement_id' => $announcement->id, ...$recipient, 'channel' => $channel],
            ['user_id' => $userId, 'status' => 'pending'],
        );

        if (! $claim->wasRecentlyCreated && $claim->status !== 'pending') {
            // Already settled on an earlier try.
            return;
        }

        $skip = $this->skipReason($notifiable, $channel);

        if ($skip !== null || $notifiable === null) {
            $claim->forceFill(['status' => 'skipped', 'reason' => $skip ?? 'no_owner'])->save();

            return;
        }

        try {
            $notifiable->notifyNow(new AnnouncementMessage(
                announcementId: $announcement->public_id,
                panel: $announcement->panel,
                kind: $announcement->kind,
                channel: match ($channel) {
                    'email' => 'mail',
                    'sms' => 'sms',
                    default => 'database',
                },
                subject: $announcement->email_subject,
                body: $announcement->email_body,
                smsBody: $announcement->sms_body,
                language: $announcement->locale,
            ));

            $claim->forceFill(['status' => 'sent', 'reason' => null])->save();
        } catch (Throwable $throwable) {
            $claim->forceFill(['status' => 'failed', 'reason' => mb_substr($throwable->getMessage(), 0, 200)])->save();
        }
    }

    /**
     * Why a channel cannot reach this recipient, or null when it can.
     */
    protected function skipReason(User|Supplier|null $notifiable, string $channel): ?string
    {
        if ($notifiable === null) {
            return 'no_owner';
        }

        return match ($channel) {
            'email' => filter_var($notifiable->email, FILTER_VALIDATE_EMAIL) ? null : 'no_email',
            'sms' => self::isBangladeshiMobile($notifiable->routeNotificationForSms()) ? null : 'no_bd_mobile',
            default => null,
        };
    }

    /**
     * Sent once nothing is left pending for its recipients; the status is only
     * ever moved forward from sending.
     */
    protected function markSentWhenDone(Announcement $announcement): void
    {
        $pending = AnnouncementDelivery::query()
            ->where('announcement_id', $announcement->id)
            ->where('status', 'pending')
            ->exists();
        $claimed = AnnouncementDelivery::query()->where('announcement_id', $announcement->id)->count();

        if (! $pending && $claimed >= $announcement->recipients * count($announcement->channels)) {
            Announcement::query()
                ->whereKey($announcement->id)
                ->where('status', AnnouncementStatus::Sending->value)
                ->update(['status' => AnnouncementStatus::Sent->value]);
        }
    }

    public static function isBangladeshiMobile(?string $mobile): bool
    {
        return is_string($mobile) && preg_match('/^\+8801[3-9]\d{8}$/', $mobile) === 1;
    }
}
