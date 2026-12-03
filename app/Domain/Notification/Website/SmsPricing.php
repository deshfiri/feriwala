<?php

namespace App\Domain\Notification\Website;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * What one SMS costs a website owner (D42): set by Banij's administrators, in
 * Taka, per SMS part (160 characters in English, 70 in Bangla — what the SMS
 * network itself counts). ৳0 until somebody sets it, so nobody is charged for
 * an SMS before a price has been decided. Email is never charged.
 */
class SmsPricing
{
    public const PRICE = 'sms.website_price';

    public function __construct(
        protected SettingsRepository $settings,
        protected RecordAuditLog $audit,
    ) {}

    /** The price of one SMS part. */
    public function perSms(): Money
    {
        $saved = $this->settings->get(self::PRICE);

        return is_string($saved) && $saved !== '' ? Money::fromDecimal($saved, Currency::BDT) : Money::zero(Currency::BDT);
    }

    /** What an SMS of `$segments` parts costs. */
    public function forSegments(int $segments): Money
    {
        return $this->perSms()->multipliedBy(max(1, $segments));
    }

    public function set(User $actor, Money $price): void
    {
        $before = $this->perSms();

        $this->settings->define(self::PRICE, 'sms', SettingType::String, null, label: 'Website SMS price (per SMS part)');
        $this->settings->set(self::PRICE, $price->toDecimal(), $actor->id);

        $this->audit->handle(new AuditEntry(
            action: 'sms.website_price_changed',
            actorId: $actor->id,
            auditableType: User::class,
            auditableId: $actor->id,
            before: ['price' => $before->toDecimal()],
            after: ['price' => $price->toDecimal()],
            module: 'notification',
        ));
    }
}
