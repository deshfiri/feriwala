<?php

namespace App\Domain\Notification\Website;

use App\Domain\Notification\Enums\SmsStatus;
use App\Domain\Notification\Models\SmsMessageRecord;
use Illuminate\Database\DatabaseManager;

/**
 * A website SMS has been sent: what it costs its owner is worked out now, at
 * the price of the moment it went, and is owed (D42).
 *
 * Only for an SMS that actually went: one the provider refused, or that was
 * never sent, costs nothing. Once per SMS. Then {@see CollectSmsCharges} tries
 * to take it — with everything else owed — from the owner's wallet; when the
 * wallet has nothing, it simply stays owed until money arrives.
 */
class RecordSmsCharge
{
    public const PENDING = 'pending';

    public const COLLECTED = 'collected';

    public function __construct(
        protected DatabaseManager $database,
        protected SmsPricing $pricing,
        protected CollectSmsCharges $collect,
    ) {}

    public function handle(SmsMessageRecord $sms): void
    {
        $owed = $this->database->transaction(function () use ($sms): bool {
            /** @var SmsMessageRecord $locked */
            $locked = SmsMessageRecord::query()->lockForUpdate()->findOrFail($sms->id);

            if ($locked->website_id === null || $locked->business_account_id === null
                || $locked->status !== SmsStatus::Sent || $locked->charge_amount !== null) {
                return false;
            }

            $price = $this->pricing->forSegments($locked->segments);

            $locked->forceFill([
                'charge_amount' => $price->toDecimal(),
                'charge_currency_code' => $price->currency->value,
                // Nothing to collect while the price is ৳0.
                'charge_status' => $price->isPositive() ? self::PENDING : null,
            ])->save();

            return $price->isPositive();
        });

        if ($owed) {
            $accountId = (int) $sms->business_account_id;
            $this->database->afterCommit(fn () => $this->collect->forAccount($accountId));
        }
    }
}
