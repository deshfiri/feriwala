<?php

namespace App\Domain\Risk\Courier;

use App\Domain\Settings\SettingsRepository;

/**
 * Which courier services are asked about customers (D47). Their keys are the
 * ones parcels are booked with, saved under Settings → Couriers.
 */
class CourierHistorySettings
{
    public const STEADFAST = 'steadfast';

    public const PATHAO = 'pathao';

    /** The services that can be asked. Their keys live under Settings → Couriers. */
    public const SERVICES = [self::STEADFAST, self::PATHAO];

    public const PREFIX = 'fraud.courier.';

    public function __construct(
        protected SettingsRepository $settings,
    ) {}

    public static function key(string $provider, string $field): string
    {
        return self::PREFIX.$provider.'.'.$field;
    }

    public function enabled(string $provider): bool
    {
        return (bool) $this->settings->get(self::key($provider, 'enabled'), false);
    }
}
