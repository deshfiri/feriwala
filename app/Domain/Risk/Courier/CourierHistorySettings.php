<?php

namespace App\Domain\Risk\Courier;

use App\Domain\Settings\SettingsRepository;

/**
 * Which courier services are asked about customers, and the details Banij signs
 * in with (D47). The details are encrypted in settings and never shown again.
 */
class CourierHistorySettings
{
    public const STEADFAST = 'steadfast';

    public const PATHAO = 'pathao';

    public const BDCOURIER = 'bdcourier';

    /** What each service needs. Steadfast uses the keys parcels are booked with. */
    public const SECRETS = [
        self::STEADFAST => [],
        self::PATHAO => ['client_id', 'client_secret', 'username', 'password'],
        self::BDCOURIER => ['api_key'],
    ];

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

    public function secret(string $provider, string $field): ?string
    {
        $value = $this->settings->get(self::key($provider, $field));

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The names of what is still missing, never values.
     *
     * @return list<string>
     */
    public function missing(string $provider): array
    {
        return array_values(array_filter(
            self::SECRETS[$provider] ?? [],
            fn (string $field) => $this->secret($provider, $field) === null,
        ));
    }
}
