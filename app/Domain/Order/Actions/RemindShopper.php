<?php

namespace App\Domain\Order\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\SmsEventSwitch;
use App\Domain\Order\Enums\UnfinishedOrderStatus;
use App\Domain\Order\Exceptions\UnfinishedOrderRefused;
use App\Domain\Order\Models\UnfinishedOrder;
use App\Models\User;
use App\Notifications\Website\UnfinishedOrderReminder;
use App\Support\Localization\Locale;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;

/**
 * One SMS to a shopper who left without ordering (D99), with the link that opens
 * their basket again. Charged to the shop's owner like its other SMS (D42).
 *
 * Sent when the shop presses the button, or by itself once where the shop
 * switched that on ({@see RemindShoppersByThemselves}).
 */
class RemindShopper
{
    /** SMS one unfinished order may bring its shopper, however sent. */
    public const MOST = 3;

    public const MINUTES_BETWEEN = 10;

    public function __construct(
        protected SmsEventSwitch $switch,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  User|null  $actor  who pressed the button; null when it goes by itself
     *
     * @throws UnfinishedOrderRefused
     */
    public function handle(UnfinishedOrder $unfinished, ?User $actor): UnfinishedOrder
    {
        if (! $this->switch->isSwitchedOn(SmsEvent::UnfinishedOrderReminder->value)) {
            throw UnfinishedOrderRefused::because('sms_off');
        }

        return DB::transaction(function () use ($unfinished, $actor): UnfinishedOrder {
            /** @var UnfinishedOrder $kept */
            $kept = UnfinishedOrder::query()->with('website')->lockForUpdate()->findOrFail($unfinished->id);

            if (! $kept->status->isOpen()) {
                throw UnfinishedOrderRefused::because('closed');
            }

            if (! $kept->hasLeft()) {
                throw UnfinishedOrderRefused::because('still_there');
            }

            if ($kept->sms_count >= self::MOST) {
                throw UnfinishedOrderRefused::because('sms_enough', ['most' => self::MOST]);
            }

            if ($kept->sms_sent_at?->greaterThan(now()->subMinutes(self::MINUTES_BETWEEN))) {
                throw UnfinishedOrderRefused::because('sms_just_now', ['minutes' => self::MINUTES_BETWEEN]);
            }

            $url = $kept->resume_url;

            if ($url === null || ! $kept->website->status->isLive() || $kept->website->businessAccount->isClosed()) {
                throw UnfinishedOrderRefused::because('no_link');
            }

            $kept->forceFill(['sms_count' => $kept->sms_count + 1, 'sms_sent_at' => now(), 'sms_by_itself' => $actor === null]);

            if ($kept->status === UnfinishedOrderStatus::Waiting) {
                $kept->transitionTo(UnfinishedOrderStatus::Contacted);
            }

            $kept->save();

            (new AnonymousNotifiable)->route('sms', $kept->mobile)->notify(new UnfinishedOrderReminder(
                shop: (string) $kept->website->name,
                url: $url,
                businessAccountId: $kept->business_account_id,
                websiteId: $kept->website_id,
                dedupeKey: SmsEvent::UnfinishedOrderReminder->value.'|'.$kept->public_id.'|'.$kept->sms_count,
                language: Locale::parse((string) $kept->language),
            ));

            if ($actor !== null) {
                $this->audit->handle(new AuditEntry(
                    action: 'order.unfinished_reminded',
                    actorId: $actor->id,
                    auditableType: UnfinishedOrder::class,
                    auditableId: $kept->id,
                    after: ['sms' => $kept->sms_count],
                    accountId: $kept->business_account_id,
                    module: 'order',
                ));
            }

            return $kept;
        });
    }
}
