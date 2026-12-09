<?php

namespace App\Domain\Notification\Jobs;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Notification\Models\PartnerAnnouncement;
use App\Domain\Notification\Models\PartnerAnnouncementDelivery;
use App\Models\User;
use App\Notifications\Announcements\PartnerUpdate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Sends one batch of partners an update, channel by channel.
 *
 * Each partner and channel is claimed with one row before anything is sent,
 * so a retried batch never reaches anybody twice. An SMS goes only to a
 * verified Bangladeshi mobile — a partner abroad, or one with no verified
 * number, is recorded as skipped rather than failed.
 */
class DeliverPartnerAnnouncement implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @param  list<int>  $accountIds
     */
    public function __construct(
        public readonly int $announcementId,
        public readonly array $accountIds,
    ) {}

    public function handle(): void
    {
        $announcement = PartnerAnnouncement::query()->find($this->announcementId);

        if ($announcement === null) {
            return;
        }

        $accounts = BusinessAccount::query()->whereIn('id', $this->accountIds)->with('owner')->get();

        foreach ($accounts as $account) {
            $owner = $account->owner;

            foreach ($announcement->channels as $channel) {
                $this->deliver($announcement, $account, $owner, $channel);
            }
        }
    }

    protected function deliver(PartnerAnnouncement $announcement, BusinessAccount $account, ?User $owner, string $channel): void
    {
        $claim = PartnerAnnouncementDelivery::query()->firstOrCreate(
            ['partner_announcement_id' => $announcement->id, 'business_account_id' => $account->id, 'channel' => $channel],
            ['user_id' => $owner?->id, 'status' => 'pending'],
        );

        if (! $claim->wasRecentlyCreated && $claim->status !== 'pending') {
            // Already settled on an earlier try.
            return;
        }

        $skip = $this->skipReason($owner, $channel);

        if ($skip !== null) {
            $claim->forceFill(['status' => 'skipped', 'reason' => $skip])->save();

            return;
        }

        /** @var User $owner */
        try {
            $owner->notifyNow(new PartnerUpdate(
                announcementId: $announcement->public_id,
                channel: match ($channel) {
                    'email' => 'mail',
                    'sms' => 'sms',
                    default => 'database',
                },
                subject: $announcement->email_subject,
                body: $announcement->email_body,
                smsBody: $announcement->sms_body,
            ));

            $claim->forceFill(['status' => 'sent', 'reason' => null])->save();
        } catch (Throwable $throwable) {
            $claim->forceFill(['status' => 'failed', 'reason' => mb_substr($throwable->getMessage(), 0, 200)])->save();
        }
    }

    /** Why this partner cannot be reached on this channel, or null when they can. */
    protected function skipReason(?User $owner, string $channel): ?string
    {
        if ($owner === null) {
            return 'no_owner';
        }

        return match ($channel) {
            'email' => filter_var($owner->email, FILTER_VALIDATE_EMAIL) ? null : 'no_email',
            'sms' => self::isBangladeshiMobile($owner->routeNotificationForSms()) ? null : 'no_bd_mobile',
            default => null,
        };
    }

    /** A verified Bangladeshi mobile in E.164: +8801 and nine more digits. */
    public static function isBangladeshiMobile(?string $mobile): bool
    {
        return is_string($mobile) && preg_match('/^\+8801[3-9]\d{8}$/', $mobile) === 1;
    }
}
