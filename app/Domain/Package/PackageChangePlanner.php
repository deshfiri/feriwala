<?php

namespace App\Domain\Package;

use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Package\Data\DowngradeAssessment;
use App\Domain\Package\Data\PackageChangePlan;
use App\Domain\Package\Data\SubscriptionTerms;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Settings\SettingsRepository;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Works out what moving to another package costs and when it applies (§8.3).
 *
 * §8.3 asks for prorated charges, additional deposit requirements, minimum
 * balance changes, feature transition rules and an effective date. All of them
 * are answered here, once, from the terms the account **holds** and the terms it
 * would be moving **to** — never from a live package row on one side and a
 * snapshot on the other, which is how two halves of the same sum come to
 * disagree.
 *
 * The two directions are deliberately not symmetrical, because the risk is not
 * symmetrical:
 *
 *   - **An upgrade applies at once.** Somebody paying for more capacity needs it
 *     now, and the billing cycle is left alone: the new term ends when the old
 *     one would have, so a change of package does not quietly become a change of
 *     renewal date.
 *   - **A downgrade applies at the end of the term.** The account has already
 *     paid for what it holds, and taking capacity away mid-term would remove
 *     something already bought. It also gives whoever is over a limit the rest
 *     of the term to get under it (D16).
 */
class PackageChangePlanner
{
    /** Whether the unused part of the current term is credited (§8.3). */
    public const PRORATION = 'package.prorate_upgrades';

    /**
     * Working precision for the proration ratio, well past the currency's own
     * scale, so truncating to it can only ever discard digits that were
     * genuinely insignificant.
     */
    private const RATIO_GUARD_SCALE = 20;

    public function __construct(
        protected DowngradeGuard $guard,
        protected SettingsRepository $settings,
    ) {}

    /**
     * @param  array<string, int>  $currentCounts  what the account holds today,
     *                                             keyed by PackageFeature value
     */
    public function plan(
        UserPackage $current,
        Package $target,
        array $currentCounts = [],
        ?CarbonImmutable $at = null,
    ): PackageChangePlan {
        $at ??= CarbonImmutable::instance(now());

        $held = $current->terms();
        $terms = SubscriptionTerms::capture($target->load(['features', 'charges']));

        $currency = Currency::from($terms->currencyCode);

        $direction = $this->directionFor($held, $terms);

        $effectiveFrom = $direction === SubscriptionSource::Upgrade
            ? $at
            : ($current->expires_at ?? $at);

        $credit = $direction === SubscriptionSource::Upgrade
            ? $this->unusedValue($current, $at, $currency, $held, $terms)
            : Money::zero($currency);

        /*
         * An offer comes off what is left to pay after the credit, never off the
         * whole package (owner, 2026-12-31, D156). Off the whole, a big enough
         * offer cost less than the package held, and moving up was free. A move
         * down is charged like a renewal, which takes no offer.
         */
        $price = $direction === SubscriptionSource::Upgrade
            ? $target->price(CouponPurchase::Upgrade, $at, $credit->greaterThan($terms->fee) ? Money::zero($currency) : $terms->fee->minus($credit))
            : null;

        if ($price?->isOnOffer() === true) {
            $terms = SubscriptionTerms::capture($target, $credit->plus($price->payable));
        }

        return new PackageChangePlan(
            direction: $direction,
            effectiveFrom: $effectiveFrom,

            /*
             * An upgrade keeps the cycle: it ends when the current term would
             * have. A downgrade begins where the current term ends and runs a
             * full term of its own, because there is nothing left of the old
             * one to keep.
             */
            expiresAt: $direction === SubscriptionSource::Upgrade
                // A lifetime package never ends, whatever the term it replaces
                // had left (D136).
                ? ($terms->validityDays === null ? null : $current->expires_at)
                : $this->termEnd($effectiveFrom, $terms->validityDays),

            credit: $credit,
            grossFee: $this->grossFee($direction, $terms, $currency),
            additionalDeposit: $this->additionalDeposit($held, $terms, $currency),

            downgrade: $direction === SubscriptionSource::Upgrade
                ? DowngradeAssessment::allowed()
                : $this->guard->assess($target, $currentCounts),

            terms: $terms,

            price: $price,
        );
    }

    /**
     * Which way this move goes.
     *
     * By regular fee, because that is what an account is agreeing to pay and what §8.3
     * prorates. Comparing entitlements instead would need a ranking that no
     * package declares, and a plan with more staff but fewer products is not
     * bigger or smaller — it is different, and it is priced. Offer prices are left
     * out (D156): a sale on a bigger package does not make it a smaller one.
     *
     * Equal fees count as a downgrade, so the conservative path applies: the
     * change waits for the end of the term rather than taking capacity away
     * today.
     */
    protected function directionFor(?SubscriptionTerms $held, SubscriptionTerms $target): SubscriptionSource
    {
        // UserPackage::terms() is genuinely nullable; ?-> is what makes the
        // fallback below safe for an account with no held terms.
        // @phpstan-ignore nullsafe.neverNull
        $heldFee = $held?->fee ?? Money::zero($target->fee->currency);

        return $target->fee->greaterThan($heldFee)
            ? SubscriptionSource::Upgrade
            : SubscriptionSource::Downgrade;
    }

    /**
     * The unused value of the current term (§8.3 prorated charges).
     *
     * The share of what was actually paid that covers days not yet used,
     * rounded **down** so the credit is never more than the account is owed. A
     * lifetime term is credited at its package's price (D136); a term already
     * over has none left.
     *
     * Turned off by setting, because §8.3 makes proration something an
     * administrator configures rather than a rule of the platform.
     */
    protected function unusedValue(
        UserPackage $current,
        CarbonImmutable $at,
        Currency $currency,
        ?SubscriptionTerms $held = null,
        ?SubscriptionTerms $target = null,
    ): Money {
        if (! $this->proratesUpgrades()) {
            return Money::zero($currency);
        }

        /*
         * A lifetime package is never used up, so moving up from one costs the
         * difference between the two packages (D136): the price of the one
         * held comes off, never more than the new one costs. The price it was
         * sold at (D156): one bought on offer never gives back the regular price.
         */
        if ($current->expires_at === null && $held !== null && $held->validityDays === null) {
            $heldFee = $held->soldAt()->currency === $currency ? $held->soldAt() : Money::zero($currency);
            $cap = $target !== null ? $target->fee : $heldFee;

            return $heldFee->greaterThan($cap) ? $cap : $heldFee;
        }

        $paid = $current->paid_fee;
        $start = $current->started_at;
        $end = $current->expires_at;

        if ($paid === null || $start === null || $end === null || ! $end->isAfter($at)) {
            return Money::zero($currency);
        }

        $totalDays = $start->diffInDays($end);
        $remainingDays = $at->diffInDays($end);

        if ($totalDays <= 0 || $remainingDays <= 0) {
            return Money::zero($currency);
        }

        // Exact decimal Taka throughout, floored: a credit rounded up would
        // pay an account for a day it still has.
        $credit = $this->flooredShare($paid, (int) floor($remainingDays), (int) ceil($totalDays));

        return $credit->greaterThan($paid) ? $paid : $credit;
    }

    /**
     * `$paid × $numeratorDays ÷ $denominatorDays`, floored to the currency's
     * own scale by computing the exact quotient at guard precision and
     * truncating — bcmath's own truncation is exactly a floor for a
     * non-negative value.
     */
    private function flooredShare(Money $paid, int $numeratorDays, int $denominatorDays): Money
    {
        $currency = $paid->currency;
        $scale = $currency->scale();

        $product = bcmul($paid->toDecimal(), (string) $numeratorDays, self::RATIO_GUARD_SCALE);
        $exact = bcdiv($product, (string) $denominatorDays, self::RATIO_GUARD_SCALE);
        $floored = bcadd($exact, '0', $scale);

        return Money::fromDecimal($floored, $currency);
    }

    /**
     * What the new package charges for this move.
     *
     * An upgrade is charged at the package fee: the account is buying the
     * larger plan, and the credit for what it already holds comes off it. A
     * downgrade starts a fresh term at the end of this one, which is a renewal
     * in everything but name, so it is charged like one (§8.1).
     */
    protected function grossFee(SubscriptionSource $direction, SubscriptionTerms $terms, Currency $currency): Money
    {
        return $direction === SubscriptionSource::Upgrade
            ? $terms->fee
            : ($terms->renewalFee ?? $terms->fee);
    }

    /**
     * The extra deposit a larger package asks for (§8.3).
     *
     * Only the difference. An account that has already lodged the smaller
     * package's deposit is not asked for it twice, and a package requiring less
     * does not generate a refund here — releasing a deposit is its own decision
     * with its own approval.
     */
    protected function additionalDeposit(?SubscriptionTerms $held, SubscriptionTerms $target, Currency $currency): Money
    {
        // Same reasoning as directionFor() above.
        // @phpstan-ignore nullsafe.neverNull
        $lodged = $held?->requiredDeposit ?? Money::zero($currency);

        return $target->requiredDeposit->greaterThan($lodged)
            ? $target->requiredDeposit->minus($lodged)
            : Money::zero($currency);
    }

    protected function termEnd(CarbonImmutable $from, ?int $validityDays): ?CarbonImmutable
    {
        return $validityDays === null ? null : $from->addDays($validityDays);
    }

    protected function proratesUpgrades(): bool
    {
        try {
            $setting = $this->settings->get(self::PRORATION);
        } catch (Throwable) {
            return true;
        }

        return $setting === null ? true : (bool) $setting;
    }
}
