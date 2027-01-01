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
use App\Support\Money\DecimalAmount;
use App\Support\Money\Exceptions\InvalidDecimalAmount;
use App\Support\Money\Money;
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
 *   - a billing address is given, and a shipping address when it is delivered,
 *     to a place its delivery charge can be worked out for (D160);
 *   - the payment method is a gateway that can take this payment now, and
 *     the billing address is complete enough for it (street, city, district,
 *     4-digit postcode);
 *   - the summary priced now is the one they saw.
 *
 * Part from the wallet, the rest online (D138): the payment method is the gateway
 * for the rest, the wallet must have something to spend yet not cover the whole
 * total, and what it can spend must be the amount the person was shown.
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
    public function handle(
        User $user,
        BusinessAccount $account,
        string $paymentMethod,
        string $fingerprintSeen,
        bool $partFromWallet = false,
        ?string $walletPartSeen = null,
    ): Cart {
        return $this->database->transaction(function () use ($user, $account, $paymentMethod, $fingerprintSeen, $partFromWallet, $walletPartSeen) {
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

            if (! $quote->isDeliveryPriced()) {
                throw CheckoutRefused::deliveryNotPriced((string) $quote->deliveryProblemMessage());
            }

            if ($partFromWallet) {
                self::assertWalletPart($account, $quote->total, $paymentMethod, $walletPartSeen);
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
                && $cart->payment_method === $paymentMethod
                && $cart->pay_part_from_wallet === $partFromWallet) {
                return $cart;
            }

            $cart->forceFill([
                'payment_method' => $paymentMethod,
                'pay_part_from_wallet' => $partFromWallet,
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
                'pay_part_from_wallet' => false,
                'confirmed_at' => null,
                'confirmed_fingerprint' => null,
                'confirmed_total' => null,
            ])->save();
        });
    }

    /**
     * The wallet pays part and a gateway the rest (D138): there must be a part
     * for the wallet to pay, a gateway for the rest, and the part the person was
     * shown must be what the wallet can spend now — the balance may have moved
     * since the page was drawn.
     *
     * @throws CheckoutRefused
     */
    public static function assertWalletPart(BusinessAccount $account, Money $total, string $paymentMethod, ?string $walletPartSeen): Money
    {
        if (WalletPaymentMethod::is($paymentMethod)) {
            throw CheckoutRefused::paymentMethodUnavailable();
        }

        if (WalletPaymentMethod::canCover($account, $total)) {
            throw CheckoutRefused::walletCoversAll();
        }

        $part = WalletPaymentMethod::partOf($account, $total) ?? throw CheckoutRefused::walletEmpty();

        // Only compared, never used: the part is always the wallet's own figure.
        try {
            $seen = DecimalAmount::parseOrNull($walletPartSeen, $total->currency);
        } catch (InvalidDecimalAmount) {
            $seen = null;
        }

        if ($seen === null || ! $seen->equals($part)) {
            throw CheckoutRefused::walletChanged();
        }

        return $part;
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
