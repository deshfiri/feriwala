<?php

namespace App\Domain\Wholesale\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\ResolvePayerAddress;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wholesale\Exceptions\CheckoutRefused;
use App\Domain\Wholesale\Models\Cart;
use App\Domain\Wholesale\Queries\PriceCheckout;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * Confirm a wholesale checkout (§14, P4-8).
 *
 * The person sends the payment method they chose and the fingerprint of the
 * summary they were shown — never a total. Under a lock on the cart the checkout
 * is priced again, and the confirmation is recorded only when:
 *
 *   - the cart is still ready: every line available, in stock and at a price
 *     already accepted;
 *   - where the purchase goes is chosen: kept at Banij Warehouse, or delivered;
 *   - a billing address is given, and a shipping address when it is delivered;
 *   - the payment method is a gateway that can take this payment now, and
 *     the billing address is complete enough for it (street, city, district,
 *     4-digit postcode);
 *   - the summary priced now is the one they saw.
 *
 * Confirming the same summary with the same method again leaves the confirmation
 * as it was. Nothing here takes a payment, places an order or reserves stock.
 */
class ConfirmCheckout
{
    public function __construct(
        protected OpenCart $carts,
        protected PriceCheckout $checkout,
        protected PaymentGatewayManager $gateways,
        protected DatabaseManager $database,
        protected ResolvePayerAddress $payerAddress,
    ) {}

    /**
     * @throws CheckoutRefused
     */
    public function handle(User $user, BusinessAccount $account, string $paymentMethod, string $fingerprintSeen): Cart
    {
        return $this->database->transaction(function () use ($user, $account, $paymentMethod, $fingerprintSeen) {
            $cart = $this->lockedCart($user, $account);

            if ($cart === null) {
                throw CheckoutRefused::cartNotReady();
            }

            $quote = $this->checkout->quote($cart, $account);

            if (! $quote->cart->isReadyForCheckout()) {
                throw CheckoutRefused::cartNotReady();
            }

            // Store at Banij Warehouse or deliver: chosen before anything is confirmed.
            if ($quote->destination === null) {
                throw CheckoutRefused::destinationMissing();
            }

            if (! $quote->hasAddresses()) {
                throw $quote->destination === WholesaleDestination::Warehouse
                    ? CheckoutRefused::billingAddressMissing()
                    : CheckoutRefused::addressesMissing();
            }

            if (WalletPaymentMethod::is($paymentMethod)) {
                // The wallet buys the goods outright, so it is charged the whole
                // total even for a Non-Conditional account.
                if (! WalletPaymentMethod::canCover($account, $quote->total)) {
                    throw CheckoutRefused::walletInsufficient();
                }
            } elseif (! in_array($paymentMethod, $this->gateways->availableFor($quote->total->currency), true)) {
                throw CheckoutRefused::paymentMethodUnavailable();
            } elseif ($this->payerAddress->fromSnapshot($quote->billingAddress?->toSnapshot() ?? []) === null) {
                // Paid online: every gateway is sent the payer's complete billing address.
                throw CheckoutRefused::billingAddressIncomplete();
            }

            $fingerprint = $quote->fingerprint();

            if (! hash_equals($fingerprint, $fingerprintSeen)) {
                throw CheckoutRefused::changed();
            }

            if ($cart->confirmed_at !== null
                && $cart->confirmed_fingerprint === $fingerprint
                && $cart->payment_method === $paymentMethod) {
                return $cart;
            }

            $cart->forceFill([
                'payment_method' => $paymentMethod,
                'confirmed_at' => CarbonImmutable::now(),
                'confirmed_fingerprint' => $fingerprint,
                'currency_code' => $quote->total->currency->value,
                'confirmed_total' => $quote->total,
            ])->save();

            return $cart;
        });
    }

    /**
     * Withdraw a confirmation, so the order can be changed and confirmed again.
     */
    public function withdraw(User $user, BusinessAccount $account): void
    {
        $this->database->transaction(function () use ($user, $account) {
            $this->lockedCart($user, $account)?->forceFill([
                'payment_method' => null,
                'confirmed_at' => null,
                'confirmed_fingerprint' => null,
                'confirmed_total' => null,
            ])->save();
        });
    }

    protected function lockedCart(User $user, BusinessAccount $account): ?Cart
    {
        $cart = $this->carts->find($user, $account);

        if ($cart === null) {
            return null;
        }

        /** @var Cart|null $locked */
        $locked = Cart::query()->whereKey($cart->id)->lockForUpdate()->first();

        return $locked;
    }
}
