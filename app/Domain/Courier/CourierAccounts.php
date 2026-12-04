<?php

namespace App\Domain\Courier;

use App\Domain\Courier\Actions\RotateCourierWebhookSecret;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Integrations\Courier\CourierManager;
use App\Integrations\Courier\Steadfast\SteadfastCredentials;
use Illuminate\Support\Carbon;

/**
 * Banij's accounts with the couriers it books parcels with (Settings →
 * Couriers), and which one is the default.
 *
 * Steadfast keeps its own settings ({@see SteadfastCredentials}). Pathao, RedX
 * and Carrybee keep theirs here, as `courier.<code>.<field>`: keys encrypted
 * and never shown again, store numbers in plain text. A courier is ready when
 * every key it needs is saved and it is switched on.
 */
class CourierAccounts
{
    public const DEFAULT = 'courier.default';

    /** What each courier needs, by the field name the screen posts. */
    public const FIELDS = [
        'pathao' => ['client_id', 'client_secret', 'username', 'password', 'store_id'],
        'redx' => ['access_token', 'pickup_store_id'],
        'carrybee' => ['client_id', 'client_secret', 'client_context', 'store_id'],
    ];

    /** Shown again on the screen: not secret. */
    public const PLAIN = ['client_id', 'username', 'store_id', 'pickup_store_id'];

    /** May stay empty. */
    public const OPTIONAL = ['pickup_store_id'];

    /**
     * The secret a courier sends with its status callbacks, made by Banij and
     * shown once ({@see RotateCourierWebhookSecret}).
     */
    public const WEBHOOK_SECRET = 'webhook_secret';

    /** When a status update carrying the right secret last came in: proof the link works. */
    public const WEBHOOK_SEEN = 'webhook_last_at';

    public function __construct(
        protected SettingsRepository $settings,
        protected SteadfastCredentials $steadfast,
        protected CourierManager $couriers,
    ) {}

    /**
     * The couriers parcels can be booked with, in the order the screen shows them.
     *
     * @return list<CourierProviderCode>
     */
    public static function bookable(): array
    {
        return [CourierProviderCode::Steadfast, CourierProviderCode::Pathao, CourierProviderCode::Redx, CourierProviderCode::Carrybee];
    }

    public static function key(string $courier, string $field): string
    {
        return 'courier.'.$courier.'.'.$field;
    }

    public function value(string $courier, string $field): ?string
    {
        $value = $this->settings->get(self::key($courier, $field));

        // Pathao's keys were once typed under Fraud protection: still used until
        // they are typed here.
        if (($value === null || $value === '') && $courier === 'pathao') {
            $value = $this->settings->get('fraud.courier.pathao.'.$field);
        }

        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    /**
     * The names of what is still missing, never values.
     *
     * @return list<string>
     */
    public function missing(CourierProviderCode $courier): array
    {
        if ($courier === CourierProviderCode::Steadfast) {
            return array_values(array_diff($this->steadfast->missing(), ['base_url']));
        }

        return array_values(array_filter(
            self::FIELDS[$courier->value] ?? [],
            fn (string $field) => ! in_array($field, self::OPTIONAL, true) && $this->value($courier->value, $field) === null,
        ));
    }

    /** What a courier's status callback must carry, or null before one is made. */
    public function webhookSecret(CourierProviderCode $courier): ?string
    {
        $value = $this->settings->get(self::key($courier->value, self::WEBHOOK_SECRET));

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** When this courier last sent an update with the right secret, or null. */
    public function webhookSeenAt(CourierProviderCode $courier): ?string
    {
        $value = $this->settings->get(self::key($courier->value, self::WEBHOOK_SEEN));

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Notes that an update with the right secret came in. Written at most every
     * ten minutes, so a busy day of updates does not rewrite it each time.
     */
    public function markWebhookSeen(CourierProviderCode $courier): void
    {
        $last = $this->webhookSeenAt($courier);

        if ($last !== null && Carbon::parse($last)->isAfter(now()->subMinutes(10))) {
            return;
        }

        $this->setWebhookSeen($courier, now()->toIso8601String());
    }

    /** A new secret is not pasted at the courier yet: the link is not proven again until it is used. */
    public function forgetWebhookSeen(CourierProviderCode $courier): void
    {
        if ($this->webhookSeenAt($courier) !== null) {
            $this->setWebhookSeen($courier, null);
        }
    }

    protected function setWebhookSeen(CourierProviderCode $courier, ?string $at): void
    {
        $key = self::key($courier->value, self::WEBHOOK_SEEN);

        $this->settings->define($key, 'courier', SettingType::String, label: $courier->label().' last status update');
        $this->settings->set($key, $at);
    }

    public function isConfigured(CourierProviderCode $courier): bool
    {
        if ($courier === CourierProviderCode::Steadfast) {
            return $this->steadfast->areConfigured();
        }

        return isset(self::FIELDS[$courier->value]) && $this->missing($courier) === [];
    }

    /** Keys saved and switched on: parcels can be booked with it. */
    public function isReady(CourierProviderCode $courier): bool
    {
        return in_array($courier, self::bookable(), true)
            && $this->isConfigured($courier)
            && $this->couriers->isAvailable($courier);
    }

    /** Whether it talks to the courier's test system rather than the live one. */
    public function sandbox(string $courier): bool
    {
        return (bool) $this->settings->get(self::key($courier, 'sandbox'), false);
    }

    public function baseUrl(string $courier): string
    {
        return (string) config('courier.apis.'.$courier.'.'.($this->sandbox($courier) ? 'sandbox' : 'live'));
    }

    /**
     * The courier a parcel is booked with: the one chosen, else Steadfast, the
     * only one there was before a choice could be made.
     */
    public function defaultCourier(): CourierProviderCode
    {
        $chosen = CourierProviderCode::tryFrom((string) $this->settings->get(self::DEFAULT, ''));

        return $chosen !== null && in_array($chosen, self::bookable(), true) ? $chosen : CourierProviderCode::Steadfast;
    }
}
