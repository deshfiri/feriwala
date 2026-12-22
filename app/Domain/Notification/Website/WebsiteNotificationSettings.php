<?php

namespace App\Domain\Notification\Website;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\Enums\WebsiteNotificationEvent;
use App\Domain\Notification\Models\SmsMessageRecord;
use App\Domain\Website\Models\Website;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A website's own switches for telling its customers about their orders
 * (D42), kept in `websites.notification_settings`:
 *
 *     {"email": {"enabled": true,  "events": ["order_confirmed", …]},
 *      "sms":   {"enabled": false, "events": ["order_dispatched", …]}}
 *
 * Email is free and on until the shop turns it off. SMS is charged to the
 * owner's wallet, so it is off until the shop turns it on. A shop that has
 * saved nothing gets every event by email and none by SMS.
 */
class WebsiteNotificationSettings
{
    public const CHANNELS = ['email', 'sms'];

    /**
     * @return array{email: array{enabled: bool, events: list<string>}, sms: array{enabled: bool, events: list<string>}}
     */
    public function for(Website $website): array
    {
        $saved = $website->notification_settings ?? [];
        $all = array_map(fn (WebsiteNotificationEvent $event) => $event->value, WebsiteNotificationEvent::cases());

        $channel = function (string $name, bool $default) use ($saved, $all): array {
            $own = is_array($saved[$name] ?? null) ? $saved[$name] : [];
            $events = is_array($own['events'] ?? null) ? array_values(array_intersect($all, $own['events'])) : $all;

            return [
                'enabled' => is_bool($own['enabled'] ?? null) ? $own['enabled'] : $default,
                'events' => $events,
            ];
        };

        return ['email' => $channel('email', true), 'sms' => $channel('sms', false)];
    }

    /**
     * What the shop's settings page and the partner app show: the switches,
     * every moment, what an SMS costs, what is waiting for the balance and
     * what SMS cost this month. Money exactly as the server holds it.
     *
     * @return array<string, mixed>
     */
    public function present(Website $website): array
    {
        $sum = fn ($rows): Money => $rows->reduce(
            fn (Money $total, SmsMessageRecord $sms) => $total->plus(Money::fromDecimal((string) ($sms->charge_amount ?? '0'), Currency::BDT)),
            Money::zero(Currency::BDT),
        );

        // Owed: sent, charged, not yet taken from the wallet (D42).
        $owed = SmsMessageRecord::query()
            ->where('website_id', $website->id)
            ->where('charge_status', RecordSmsCharge::PENDING)
            ->get(['charge_amount']);

        $month = SmsMessageRecord::query()
            ->where('website_id', $website->id)
            ->whereIn('charge_status', [RecordSmsCharge::PENDING, RecordSmsCharge::COLLECTED])
            ->where('sent_at', '>=', CarbonImmutable::now()->startOfMonth())
            ->get(['charge_amount']);

        return [
            ...$this->for($website),
            'events' => array_map(fn (WebsiteNotificationEvent $event) => $event->value, WebsiteNotificationEvent::cases()),
            'sms_price' => app(SmsPricing::class)->perSms()->jsonSerialize(),
            'owed' => ['count' => $owed->count(), 'amount' => $sum($owed)->jsonSerialize()],
            'this_month' => ['count' => $month->count(), 'amount' => $sum($month)->jsonSerialize()],
            'history' => $this->history($website),
        ];
    }

    /**
     * The website's latest charged SMS, one line each: paid from the wallet or
     * still waiting for money (D42, D53).
     *
     * @return list<array{id: int, kind: string, recipient: string, sent_at: string|null, segments: int, amount: array<string, mixed>, status: string}>
     */
    public function history(Website $website, int $limit = 15): array
    {
        $kinds = [
            SmsEvent::WebsiteOrderUpdate->value => 'order_update',
            SmsEvent::StorefrontCustomerVerification->value => 'customer_code',
            SmsEvent::StorefrontPasswordReset->value => 'password_reset',
            SmsEvent::UnfinishedOrderReminder->value => 'unfinished_order',
        ];

        return array_values(SmsMessageRecord::query()
            ->where('website_id', $website->id)
            ->whereIn('charge_status', [RecordSmsCharge::PENDING, RecordSmsCharge::COLLECTED])
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'event', 'recipient', 'sent_at', 'segments', 'charge_amount', 'charge_status'])
            ->map(fn (SmsMessageRecord $sms) => [
                'id' => $sms->id,
                'kind' => $kinds[$sms->event] ?? 'other',
                'recipient' => (string) $sms->recipient,
                'sent_at' => $sms->sent_at?->toIso8601String(),
                'segments' => (int) $sms->segments,
                'amount' => Money::fromDecimal((string) ($sms->charge_amount ?? '0'), Currency::BDT)->jsonSerialize(),
                'status' => $sms->charge_status === RecordSmsCharge::COLLECTED ? 'paid' : 'pending',
            ])
            ->all());
    }

    public function wants(Website $website, string $channel, WebsiteNotificationEvent $event): bool
    {
        $settings = $this->for($website)[$channel] ?? null;

        return is_array($settings) && $settings['enabled'] && in_array($event->value, $settings['events'], true);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        $events = array_map(fn (WebsiteNotificationEvent $event) => $event->value, WebsiteNotificationEvent::cases());

        return [
            'email' => ['required', 'array'],
            'email.enabled' => ['required', 'boolean'],
            'email.events' => ['sometimes', 'array', 'max:'.count($events)],
            'email.events.*' => ['string', 'max:40'],
            'sms' => ['required', 'array'],
            'sms.enabled' => ['required', 'boolean'],
            'sms.events' => ['sometimes', 'array', 'max:'.count($events)],
            'sms.events.*' => ['string', 'max:40'],
        ];
    }

    /**
     * Keep the shop's choice, audited (turning SMS on is agreeing to pay for it).
     *
     * @param  array<string, mixed>  $input
     */
    public function save(Website $website, User $actor, array $input): void
    {
        $before = $this->for($website);
        $after = self::normalise($input);

        $website->forceFill(['notification_settings' => $after])->save();

        if ($before !== $after) {
            app(RecordAuditLog::class)->handle(new AuditEntry(
                action: 'website.notifications_changed',
                actorId: $actor->id,
                auditableType: Website::class,
                auditableId: $website->id,
                before: $before,
                after: $after,
                accountId: $website->business_account_id,
                module: 'website',
            ));
        }
    }

    /**
     * The shop's choice, cleaned: only the two channels, only known events.
     *
     * @param  array<string, mixed>  $input
     * @return array{email: array{enabled: bool, events: list<string>}, sms: array{enabled: bool, events: list<string>}}
     */
    public static function normalise(array $input): array
    {
        $all = array_map(fn (WebsiteNotificationEvent $event) => $event->value, WebsiteNotificationEvent::cases());
        $out = [];

        foreach (self::CHANNELS as $name) {
            $own = is_array($input[$name] ?? null) ? $input[$name] : [];
            $events = is_array($own['events'] ?? null) ? $own['events'] : [];

            $out[$name] = [
                'enabled' => (bool) ($own['enabled'] ?? false),
                'events' => array_values(array_intersect($all, array_map('strval', $events))),
            ];
        }

        return $out;
    }
}
