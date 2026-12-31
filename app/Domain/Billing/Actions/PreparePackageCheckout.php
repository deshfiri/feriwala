<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Data\PaymentQuote;
use App\Domain\Billing\Data\QuoteLine;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentAllocation;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * Makes sure a new partner's chosen package is paid for at today's price (D156).
 *
 * One checkout keeps one payment, found again by its idempotency key, so that
 * pressing Pay twice never charges twice. Left at that, an offer that ended
 * could still be bought at its old price through a payment opened while it
 * ran. So when somebody presses Pay:
 *
 * - **an unpaid attempt at fees that are no longer today's** is closed, giving
 *   back its coupon and wallet money, and a new one is made. So is one asking
 *   for more than the page shows;
 * - **a failed or cancelled attempt** lets go of the key, so trying again
 *   makes a new payment rather than reviving one that can no longer be paid;
 * - **the choice** takes today's price, so what the account is recorded as
 *   having bought is what it paid.
 *
 * Any other unpaid attempt is kept: that is the double submit the key exists
 * for. Only pressing Pay closes one, so a gateway page opened while an offer
 * ran can still be paid at its price. Money that arrives for a closed attempt
 * is not lost: it goes to reconciliation, as for any checkout that closed
 * (§26.4). Nothing already paid is ever touched.
 */
class PreparePackageCheckout
{
    public function __construct(
        protected ExpireUnpaidPayments $checkouts,
        protected DatabaseManager $database,
    ) {}

    /**
     * Close the unpaid attempt when its fees are not today's. Before the coupon
     * is worked out, so one it was holding can be used again.
     *
     * @param  PaymentQuote  $today  what the purchase costs now, before any coupon
     *
     * @throws RuntimeException when money for it is still being confirmed
     */
    public function closeOutdated(string $idempotencyKey, PaymentQuote $today): void
    {
        $this->closeWhen($idempotencyKey, fn (Payment $payment) => $this->feesOf($payment) !== $this->feesIn($today));
    }

    /**
     * Just before the payment is recorded.
     *
     * @param  CarbonImmutable  $at  the moment `$quote` was worked out at
     *
     * @throws RuntimeException when money for another total is still being confirmed
     */
    public function handle(UserPackage $subscription, Package $package, PaymentQuote $quote, string $idempotencyKey, CarbonImmutable $at): void
    {
        $this->closeWhen($idempotencyKey, fn (Payment $payment) => $payment->amount->greaterThan($quote->total()));

        $this->database->transaction(function () use ($subscription, $package, $at) {
            /** @var UserPackage $locked */
            $locked = UserPackage::query()->lockForUpdate()->findOrFail($subscription->id);

            if ($locked->status === UserPackageStatus::PendingPayment) {
                $this->reprice($locked, $package, $at);
                $subscription->setRawAttributes($locked->getAttributes(), sync: true);
            }
        });
    }

    /**
     * @param  callable(Payment): bool  $outdated
     */
    protected function closeWhen(string $idempotencyKey, callable $outdated): void
    {
        $earlier = Payment::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($earlier === null || $this->checkouts->close($earlier, $outdated)) {
            return;
        }

        $this->database->transaction(function () use ($earlier, $outdated) {
            /** @var Payment $locked */
            $locked = Payment::query()->lockForUpdate()->findOrFail($earlier->id);

            if (in_array($locked->status, [PaymentStatus::Failed, PaymentStatus::Cancelled], true)) {
                $locked->forceFill(['idempotency_key' => null])->save();
            }

            // Money on its way at the old total: taking another payment now
            // could take it twice.
            if ($locked->status === PaymentStatus::Pending && $outdated($locked)) {
                throw new RuntimeException((string) __('payment.checkout.confirming'));
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function feesOf(Payment $payment): array
    {
        return $this->fees($payment->allocations
            ->map(fn (PaymentAllocation $part) => [$part->type, $part->amount])
            ->all());
    }

    /**
     * @return array<string, string>
     */
    protected function feesIn(PaymentQuote $quote): array
    {
        return $this->fees(array_map(fn (QuoteLine $line) => [$line->type, $line->amount], $quote->paymentLines()));
    }

    /**
     * What the package and its registration cost, by kind.
     *
     * @param  array<int, array{0: AllocationType, 1: Money}>  $parts
     * @return array<string, string>
     */
    protected function fees(array $parts): array
    {
        $fees = [];

        foreach ($parts as [$type, $amount]) {
            if (in_array($type, [AllocationType::RegistrationFee, AllocationType::PackageFee], true)) {
                $fees[$type->value] = $amount->toDecimal();
            }
        }

        ksort($fees);

        return $fees;
    }

    /**
     * The price only: every feature, length and other figure stays as it was
     * when the package was chosen (§8.3).
     */
    protected function reprice(UserPackage $subscription, Package $package, CarbonImmutable $at): void
    {
        $price = $package->price(CouponPurchase::Activation, $at);
        $terms = $subscription->terms;

        $subscription->paid_fee = $price->payable;

        if (is_array($terms)) {
            unset($terms['offer_fee']);
            $terms['fee'] = $price->regular->toDecimal();

            if ($price->isOnOffer()) {
                $terms['offer_fee'] = $price->payable->toDecimal();
            }

            $subscription->terms = $terms;
        }

        $subscription->save();
    }
}
