<?php

namespace App\Domain\Package\Actions;

use App\Domain\Account\Actions\ActivateAccount;
use App\Domain\Account\Actions\AdvanceOnboarding;
use App\Domain\Account\Actions\CompleteAccountManually;
use App\Domain\Account\ActivationRequirements;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Package\Data\SubscriptionTerms;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Models\User;
use App\Notifications\Account\OnboardingPackageAssigned;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Banij chooses the package for a partner still being set up (D109).
 *
 * The partner is then not asked to choose one, and cannot swap it. What it
 * costs is a separate decision, made here and recorded:
 *
 * - **Payment due.** The package waits on the activation payment exactly as
 *   if the partner had chosen it: same captured terms, same checkout, same
 *   idempotent payment. Assigning it pays for nothing.
 * - **Payment waived.** Banij waives the activation payment, by the same
 *   recorded waiver {@see CompleteAccountManually}
 *   uses: who, when and why on the account, no payment invented, and the term
 *   recorded as given rather than sold so no revenue report counts it.
 *
 * Either way the term does not start until the account is approved:
 * {@see ActivateAccount} starts it then, as for a
 * package the partner bought, so a wait for approval costs them no days.
 *
 * A package already paid for is not swapped: the payment belongs to it. A
 * choice still unpaid is superseded, never deleted, and a package granted
 * before this existed is cancelled, so only one package awaits activation.
 */
class AssignOnboardingPackage
{
    /** The partner is asked to pay the activation payment for it. */
    public const PAYMENT_DUE = 'due';

    /** The partner already paid Banij outside the platform: nothing is asked. */
    public const PAYMENT_PAID = 'paid';

    /** Banij gives it for nothing: nothing is asked. */
    public const PAYMENT_WAIVED = 'waived';

    public const PAYMENTS = [self::PAYMENT_DUE, self::PAYMENT_PAID, self::PAYMENT_WAIVED];

    public function __construct(
        protected ActivationRequirements $requirements,
        protected AdvanceOnboarding $onboarding,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public function handle(
        BusinessAccount $account,
        Package $package,
        User $actor,
        string $reason,
        string $payment,
        bool $promotional = false,
    ): UserPackage {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Assigning a package requires a recorded reason.');
        }

        if (! in_array($payment, self::PAYMENTS, true)) {
            throw new InvalidArgumentException('Say whether the partner pays, has already paid, or pays nothing.');
        }

        $assigned = $this->database->transaction(function () use ($account, $package, $actor, $reason, $payment, $promotional): UserPackage {
            /** @var BusinessAccount $locked */
            $locked = BusinessAccount::query()->lockForUpdate()->findOrFail($account->id);

            if (! $locked->status->isOnboarding()) {
                throw new InvalidArgumentException((string) __('package.assign.onboarding.not_onboarding'));
            }

            // Only money actually received ties the package down: a waiver or
            // a package given free can be replaced.
            if ($this->requirements->activationPaymentSettled($locked)) {
                throw new InvalidArgumentException((string) __('package.assign.onboarding.already_paid'));
            }

            // Money that may be on its way belongs to the package it was sent for.
            $inFlight = Payment::query()
                ->where('business_account_id', $locked->id)
                ->where('purpose', PaymentPurpose::Activation)
                ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::ReconciliationRequired])
                ->exists();

            if ($inFlight) {
                throw new InvalidArgumentException((string) __('package.assign.onboarding.payment_in_flight'));
            }

            // Paid outside the platform for a package Banij then removed: the
            // money is kept (owner, 2026-12-26), so this package is paid by it,
            // and the record of who took it, when and why stays as it was.
            $paymentKept = $this->requirements->awaitsPackageFromBanij($locked);

            if ($paymentKept && $payment !== self::PAYMENT_PAID) {
                throw new InvalidArgumentException((string) __('package.assign.onboarding.payment_kept_only_paid'));
            }

            $replaced = $this->replaceEarlierChoices($locked);

            $terms = SubscriptionTerms::capture($package->load(['features', 'charges']));
            // Sold (to be paid, or paid outside), or given: a revenue report
            // tells them apart by the source.
            $source = match (true) {
                $payment !== self::PAYMENT_WAIVED => SubscriptionSource::Purchase,
                $promotional => SubscriptionSource::Promotional,
                default => SubscriptionSource::Manual,
            };

            $subscription = UserPackage::create([
                'business_account_id' => $locked->id,
                'package_id' => $package->id,
                'status' => UserPackageStatus::PendingPayment,
                'source' => $source,
                'currency_code' => $terms->currencyCode,
                // The price the partner pays or paid, or nothing when Banij
                // gives it: the record never carries a price nobody paid.
                'paid_fee' => $payment === self::PAYMENT_WAIVED ? Money::zero(Currency::from($terms->currencyCode)) : $package->fee,
                'terms' => $terms->toArray(),
                'terms_captured_at' => now(),
                'assigned_by' => $actor->id,
            ]);

            if (! $paymentKept) {
                $this->recordPaymentDecision($locked, $actor, $payment, $reason);
            }

            $this->audit->handle(new AuditEntry(
                action: 'package.assigned_for_onboarding',
                actorId: $actor->id,
                auditableType: UserPackage::class,
                auditableId: $subscription->id,
                after: [
                    'package' => $terms->name,
                    'payment' => $payment,
                    'source' => $source->value,
                    'replaced' => $replaced,
                    'payment_kept' => $paymentKept,
                ],
                reason: $reason,
                accountId: $locked->id,
                module: 'package',
                // Money Banij chose not to take, or says it took elsewhere.
                isSensitive: true,
            ));

            $account->setRawAttributes($locked->getAttributes(), sync: true);

            return $subscription;
        });

        // Skips the package and, when waived, the payment: the partner lands on
        // whatever is left to do.
        $this->onboarding->handle($account, match ($payment) {
            self::PAYMENT_WAIVED => 'Package assigned and activation payment waived by Banij.',
            self::PAYMENT_PAID => 'Package assigned; activation payment received outside the platform.',
            default => 'Package assigned by Banij.',
        });

        $account->owner?->notify(new OnboardingPackageAssigned((string) $assigned->terms()?->name, $payment !== self::PAYMENT_DUE));

        return $assigned;
    }

    /**
     * The payment decision that goes with this package, replacing any earlier
     * one: a package Banij now says the partner pays for is not left standing
     * on a waiver given for another.
     *
     * Paid outside the platform is recorded like a waiver, with who, when and
     * why: no payment and no ledger entry is invented for money Banij did not
     * take through the platform, as when an account is completed by hand.
     */
    protected function recordPaymentDecision(BusinessAccount $account, User $actor, string $payment, string $reason): void
    {
        if ($payment === self::PAYMENT_DUE) {
            $account->forceFill([
                'activation_payment_waived_at' => null,
                'activation_payment_waived_by' => null,
                'activation_payment_waiver_reason' => null,
            ])->save();

            return;
        }

        $account->forceFill([
            'activation_payment_waived_at' => now(),
            'activation_payment_waived_by' => $actor->id,
            'activation_payment_waiver_reason' => $payment === self::PAYMENT_PAID ? 'Paid outside the platform: '.$reason : $reason,
        ])->save();
    }

    /**
     * Supersede an unpaid choice and cancel an earlier grant.
     *
     * @return list<string> the public ids of what was replaced, for the audit entry
     */
    protected function replaceEarlierChoices(BusinessAccount $account): array
    {
        $replaced = [];

        $earlier = UserPackage::query()
            ->where('business_account_id', $account->id)
            ->whereIn('status', [UserPackageStatus::PendingPayment, ...UserPackageStatus::entitling()])
            ->lockForUpdate()
            ->get();

        foreach ($earlier as $term) {
            $replaced[] = $term->public_id;

            if ($term->status === UserPackageStatus::PendingPayment) {
                // The same supersession as a partner choosing again.
                UserPackage::query()->whereKey($term->id)->update(['status' => UserPackageStatus::Superseded]);

                continue;
            }

            if ($term->canTransitionTo(UserPackageStatus::Cancelled)) {
                $term->transitionTo(UserPackageStatus::Cancelled);
                $term->forceFill(['cancelled_at' => now()])->save();
            }
        }

        if ($account->current_user_package_id !== null) {
            $account->forceFill(['current_user_package_id' => null])->save();
        }

        return $replaced;
    }
}
