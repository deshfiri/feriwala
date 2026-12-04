<?php

namespace App\Domain\Billing;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\Models\Website;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Models\User;
use App\Support\Concurrency\DistributedLock;
use App\Support\Money\Currency;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Banij's centralized payment hub for partner storefronts (D41).
 *
 * Every storefront's online payment is taken by Banij, the merchant of
 * record (D12), through **one** gateway: the hub's default. The customer picks
 * "Online payment", never a provider; the storefront sends them to Banij's
 * own `/pay/{token}` link, and Banij opens the default gateway's hosted
 * checkout and redirects straight to it.
 *
 * Off unless both are true:
 *  - `payment.storefront_hub.available` (config, `PAYMENT_HUB_AVAILABLE`):
 *    the deployment's switch, false until the gateway merchant has approved
 *    centralized collection for several partner websites;
 *  - the administrators' own switch (`payment.storefront_hub.enabled`), which
 *    can only be turned on with a valid default gateway.
 *
 * While it is off, storefront online payment works exactly as before (the
 * gateway fixed when the order is placed, the session opened at once).
 * Turning it off never stops verification, callbacks or refunds of payments
 * already made: those run on the payment's own gateway, as always.
 */
class StorefrontPaymentHub
{
    public const ENABLED = 'payment.storefront_hub.enabled';

    public const DEFAULT_GATEWAY = 'payment.storefront_hub.default_gateway';

    public function __construct(
        protected SettingsRepository $settings,
        protected PaymentGatewayManager $gateways,
        protected RecordAuditLog $audit,
        protected DistributedLock $lock,
    ) {}

    /** Whether this deployment may run the hub at all (merchant approval). */
    public function available(): bool
    {
        return (bool) config('payment.storefront_hub.available', false);
    }

    /** Whether storefront online payments go through the hub now. */
    public function enabled(): bool
    {
        return $this->available() && (bool) $this->settings->get(self::ENABLED, false);
    }

    /**
     * The gateways the hub can use, in display order.
     *
     * @return list<string>
     */
    public function supported(): array
    {
        /** @var list<string> $names */
        $names = array_values(array_filter(
            (array) config('payment.storefront_hub.gateways', ['sslcommerz', 'eps']),
            fn (mixed $name) => is_string($name) && $this->gateways->isImplemented($name),
        ));

        return $names;
    }

    /** The default as chosen, whether or not it can take a payment now. */
    public function chosenDefault(): ?string
    {
        $chosen = $this->settings->get(self::DEFAULT_GATEWAY);

        // Not chosen for the hub: Banij's default gateway (Settings → Payments).
        return is_string($chosen) && $chosen !== '' ? $chosen : $this->gateways->chosenDefault();
    }

    /**
     * The gateway a new storefront payment attempt goes through: the chosen
     * default, only while it is supported, switched on and credentialled for
     * the currency. Null otherwise — and then online payment is simply not
     * offered: there is no silent failover to another gateway.
     */
    public function defaultGateway(Currency $currency = Currency::BDT): ?string
    {
        $chosen = $this->chosenDefault();

        if ($chosen === null || ! in_array($chosen, $this->supported(), true)) {
            return null;
        }

        return in_array($chosen, $this->gateways->switchedOnFor($currency), true) ? $chosen : null;
    }

    /**
     * Whether a storefront offers online payment: its own switch (on unless
     * the shop or staff turned it off) and, through the hub, a valid default.
     */
    public function onlineEnabledFor(Website $website): bool
    {
        $own = data_get($website->payment_config, 'online.enabled');

        return ! is_bool($own) || $own;
    }

    /**
     * Choose the default gateway. Exactly one: the setting holds one name,
     * written under a lock so two administrators saving at once leave one
     * answer, and only a supported gateway that can take payments now.
     *
     * @throws InvalidArgumentException
     */
    public function setDefault(User $actor, string $gateway): void
    {
        if (! in_array($gateway, $this->supported(), true)) {
            throw new InvalidArgumentException(__('payment_hub.refused.not_supported'));
        }

        if (! in_array($gateway, $this->gateways->switchedOnFor(Currency::BDT), true)) {
            throw new InvalidArgumentException(__('payment_hub.refused.not_ready'));
        }

        $this->lock->run('payment-hub:settings', function () use ($actor, $gateway): void {
            DB::transaction(function () use ($actor, $gateway): void {
                $before = $this->chosenDefault();
                $this->define();
                $this->settings->set(self::DEFAULT_GATEWAY, $gateway, $actor->id);
                $this->record($actor, 'payment_hub.default_changed', ['from' => $before, 'to' => $gateway]);
            });
        });
    }

    /**
     * Switch the hub on or off. On needs the deployment's approval and a
     * valid default gateway; off is always allowed and stops only new
     * attempts through the hub.
     *
     * @throws InvalidArgumentException
     */
    public function setEnabled(User $actor, bool $enabled): void
    {
        if ($enabled && ! $this->available()) {
            throw new InvalidArgumentException(__('payment_hub.refused.not_available'));
        }

        if ($enabled && $this->defaultGateway() === null) {
            throw new InvalidArgumentException(__('payment_hub.refused.no_default'));
        }

        // Storefronts follow only https payment links, and the links are built
        // on APP_URL: a live hub on plain http would fail every checkout.
        if ($enabled && app()->isProduction() && ! str_starts_with((string) config('app.url'), 'https://')) {
            throw new InvalidArgumentException(__('payment_hub.refused.not_https'));
        }

        $this->lock->run('payment-hub:settings', function () use ($actor, $enabled): void {
            DB::transaction(function () use ($actor, $enabled): void {
                $this->define();
                $this->settings->set(self::ENABLED, $enabled, $actor->id);
                $this->record($actor, $enabled ? 'payment_hub.enabled' : 'payment_hub.disabled', ['default_gateway' => $this->chosenDefault()]);
            });
        });
    }

    /**
     * Whether a gateway is the one the running hub depends on, so switching it
     * off would leave storefronts with no online payment.
     */
    public function dependsOn(string $gateway): bool
    {
        return $this->enabled() && $this->chosenDefault() === $gateway;
    }

    /**
     * Whether an address is the hosted checkout of this gateway: https, on the
     * standard port, with no credentials, on one of the provider's own hosts
     * (config `payment.gateways.{name}.checkout_hosts`, matched as the host
     * or a subdomain of it). The hub redirects to nothing else.
     */
    public function isCheckoutUrl(string $gateway, string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($host === '') {
            return false;
        }

        foreach ((array) config("payment.gateways.{$gateway}.checkout_hosts", []) as $allowed) {
            $allowed = strtolower((string) $allowed);

            if ($allowed !== '' && ($host === $allowed || str_ends_with($host, '.'.$allowed))) {
                return true;
            }
        }

        return false;
    }

    /**
     * What an administrator sees about the hub.
     *
     * @return array{available: bool, enabled: bool, default_gateway: string|null, default_ready: bool, gateways: list<array{name: string, label: string, ready: bool}>}
     */
    public function summary(): array
    {
        $ready = $this->gateways->switchedOnFor(Currency::BDT);

        return [
            'available' => $this->available(),
            'enabled' => $this->enabled(),
            'default_gateway' => $this->chosenDefault(),
            'default_ready' => $this->defaultGateway() !== null,
            'gateways' => array_map(fn (string $name): array => [
                'name' => $name,
                'label' => (string) config("payment.gateways.{$name}.label", $name),
                'ready' => in_array($name, $ready, true),
            ], $this->supported()),
        ];
    }

    protected function define(): void
    {
        $this->settings->define(self::ENABLED, 'payment', SettingType::Boolean, false, label: 'Storefront payment hub enabled');
        $this->settings->define(self::DEFAULT_GATEWAY, 'payment', SettingType::String, null, label: 'Storefront payment hub default gateway');
    }

    /**
     * @param  array<string, mixed>  $after
     */
    protected function record(User $actor, string $action, array $after): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: User::class,
            auditableId: $actor->id,
            after: $after,
            module: 'payment',
        ));
    }
}
