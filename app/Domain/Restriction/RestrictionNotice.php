<?php

namespace App\Domain\Restriction;

use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\Exceptions\FeatureRestricted;
use Carbon\CarbonImmutable;

/**
 * The words of a restriction notice (D137), worked out when it is read so the
 * bell, the vendor's list, the app and the email all say it in the reader's
 * language: "Wholesale Ordering until 2 Jan 2027, 3:00 PM; Wallet Withdrawal
 * until removed".
 */
final class RestrictionNotice
{
    public static function isRestrictionEvent(string $event): bool
    {
        return str_starts_with($event, 'restriction.');
    }

    public static function title(string $event): string
    {
        $events = __('notification.events');
        $line = is_array($events) ? ($events[$event]['title'] ?? null) : null;

        return is_string($line) ? $line : $event;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function description(array $data): ?string
    {
        $event = is_string($data['event'] ?? null) ? $data['event'] : '';
        $items = is_array($data['restrictions'] ?? null) ? $data['restrictions'] : [];

        $events = __('notification.events');
        $line = is_array($events) ? ($events[$event]['description'] ?? null) : null;

        if (! is_string($line)) {
            return null;
        }

        $listsEnd = in_array($event, [RestrictionEvents::APPLIED, RestrictionEvents::EXTENDED, RestrictionEvents::CHANGED], true);
        $parts = [];

        foreach ($items as $item) {
            $feature = is_array($item) ? RestrictedFeature::tryFrom((string) ($item['feature'] ?? '')) : null;

            if ($feature === null) {
                continue;
            }

            if (! $listsEnd) {
                $parts[] = $feature->label();

                continue;
            }

            $endsAt = is_string($item['ends_at'] ?? null) ? CarbonImmutable::parse($item['ends_at']) : null;

            $parts[] = __('restriction.notice.item', [
                'feature' => $feature->label(),
                'until' => $endsAt === null
                    ? __('restriction.notice.until_removed')
                    : __('restriction.notice.until', ['date' => FeatureRestricted::when($endsAt)]),
            ]);
        }

        return str_replace(':features', implode(__('restriction.notice.separator'), $parts), $line);
    }
}
