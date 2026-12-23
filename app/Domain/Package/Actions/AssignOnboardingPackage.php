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
        bool $waivePayment,
        bool $promotional = false,
    ): UserPackage {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Assigning a package requires a recorded reason.');
        }

        $assigned = $this->database->transaction(function () use ($account, $package, $actor, $reason, $waivePayment, $promotional): UserPackage {
            /** @var BusinessAccount $locked */
            $locked = BusinessAccount::query()->lockForUpdate()->findOrFail($account->id);

            if (! $locked->status->isOnboarding()) {
                throw new InvalidArgumentException((string) __('package.assign.onboarding.not_onboarding'));
            }

            $waivedBefore = $locked->activationPaymentIsWaived();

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

            $replaced = $this->replaceEarlierChoices($locked);

            $terms = SubscriptionTerms::capture($package->load(['features', 'charges']));
            $source = match (true) {
                ! $waivePayment => SubscriptionSource::Purchase,
                $promotional => SubscriptionSource::Promotional,
                default => SubscriptionSource::Manual,
            };

            $subscription = UserPackage::create([
                'business_account_id' => $locked->id,
                'package_id' => $package->id,
                'status' => UserPackageStatus::PendingPayment,
                'source' => $source,
                'currency_code' => $terms->currencyCode,
                // The price the partner is asked to pay, or nothing when Banij
                // waived it: the record never carries a price nobody paid.
                'paid_fee' => $waivePayment ? Money::zero(Currency::from($terms->currencyCode)) : $package->fee,
                'terms' => $terms->toArray(),
                'terms_captured_at' => now(),
                'assigned_by' => $actor->id,
            ]);

            if ($waivePayment && ! $waivedBefore) {
                $locked->forceFill([
                    'activation_payment_waived_at' => now(),
                    'activation_payment_waived_by' => $actor->id,
                    'activation_payment_waiver_reason' => $reason,
                ])->save();
            }

            $this->audit->handle(new AuditEntry(
                action: 'package.assigned_for_onboarding',
                actorId: $actor->id,
                auditableType: UserPackage::class,
                auditableId: $subscription->id,
                after: [
                    'package' => $terms->name,
                    'payment' => $waivePayment ? 'waived' : 'due',
                    'source' => $source->value,
                    'replaced' => $replaced,
                ],
                reason: $reason,
                accountId: $locked->id,
                module: 'package',
                // A payment waived is money Banij chose not to take.
                isSensitive: true,
            ));

            $account->setRawAttributes($locked->getAttributes(), sync: true);

            return $subscription;
        });

        // Skips the package and, when waived, the payment: the partner lands on
        // whatever is left to do.
        $this->onboarding->handle($account, $waivePayment
            ? 'Package assigned and activation payment waived by Banij.'
            : 'Package assigned by Banij.');

        $account->owner?->notify(new OnboardingPackageAssigned((string) $assigned->terms()?->name, $waivePayment));

        return $assigned;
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
