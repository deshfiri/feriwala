<?php

namespace App\Domain\Wholesale\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Support\Money\Money;

/**
 * The ways an account can pay an amount, as the payment screens list them: each
 * gateway that takes the currency, with what it converts to when it converts,
 * then the wallet with what it can spend.
 *
 * The wallet is always listed, and `sufficient` says whether it covers the
 * amount: the screen greys it out with its balance rather than hiding it.
 */
class PaymentMethodChoices
{
    public function __construct(
        protected PaymentGatewayManager $gateways,
    ) {}

    /**
     * @return list<array{name: string, label: string, fx: array<string, mixed>|null, balance: array<string, mixed>|null, sufficient: bool}>
     */
    public function for(BusinessAccount $account, Money $due): array
    {
        $gateways = array_map(function (string $name) use ($due): array {
            $label = config("payment.gateways.{$name}.label");

            return [
                'name' => $name,
                'label' => is_string($label) && $label !== '' ? $label : $name,
                // While nothing is due yet, the rate alone: never a charge of zero.
                'fx' => $this->gateways->conversionNotice($name, $due->currency, $due->isPositive() ? $due : null),
                'balance' => null,
                'sufficient' => true,
            ];
        }, array_values($this->gateways->availableFor($due->currency)));

        return [...$gateways, WalletPaymentMethod::offer($account, $due)];
    }
}
