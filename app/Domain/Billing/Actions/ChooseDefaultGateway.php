<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\Jobs\AnnouncePaymentMethodsChanged;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Models\User;
use App\Support\Money\Currency;
use InvalidArgumentException;

/**
 * Chooses the gateway every new payment goes through (Settings → Payments),
 * or none, so the payer chooses again.
 *
 * Only a gateway that can take payments now: switched on, its keys saved and
 * able to confirm a payment. Storefronts are told to read their payment
 * methods again, so checkout follows at once.
 */
class ChooseDefaultGateway
{
    public function __construct(
        protected SettingsRepository $settings,
        protected PaymentGatewayManager $gateways,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @throws InvalidArgumentException when that gateway cannot take payments now
     */
    public function handle(User $actor, ?string $gateway): void
    {
        if ($gateway !== null && ! $this->gateways->isAvailable($gateway)) {
            throw new InvalidArgumentException(__('gateways.default.not_ready', [
                'gateway' => (string) config("payment.gateways.{$gateway}.label", $gateway),
            ]));
        }

        $before = $this->gateways->chosenDefault();

        if ($before === $gateway) {
            return;
        }

        $this->settings->define(PaymentGatewayManager::DEFAULT, 'payment', SettingType::String, label: 'Default payment gateway');
        $this->settings->set(PaymentGatewayManager::DEFAULT, $gateway, $actor->id);

        $this->audit->handle(new AuditEntry(
            action: 'payment.default_gateway_changed',
            actorId: $actor->id,
            before: ['gateway' => $before],
            after: ['gateway' => $gateway],
            module: 'payment',
        ));

        AnnouncePaymentMethodsChanged::dispatch(array_map(fn (Currency $currency) => $currency->value, Currency::cases()))->afterCommit();
    }
}
