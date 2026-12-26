<?php

namespace App\Domain\Package\Actions;

use App\Domain\Account\Actions\AdvanceOnboarding;
use App\Domain\Account\ActivationRequirements;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\UserPackage;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Banij takes away the package of a partner still being set up (D109), so
 * another can be assigned, or the partner chooses one themselves.
 *
 * Only before activation: an activated partner's package is their trading
 * entitlement and is changed through the subscription screens, never here.
 * And never once money was received for it, or may be on its way: that
 * payment belongs to the package it was made for.
 *
 * Nothing is deleted. A package awaiting payment is superseded, a granted one
 * cancelled. A waiver goes with it, so the next package starts from "the
 * partner pays" unless Banij decides otherwise again. Money the partner paid
 * Banij outside the platform stays (owner, 2026-12-26: allow removing it,
 * keep the payment): the partner is not asked to pay twice, and waits for
 * Banij to assign the next package
 * ({@see ActivationRequirements::awaitsPackageFromBanij()}). Recorded in the
 * audit log with the reason.
 */
class RemoveOnboardingPackage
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
    public function handle(BusinessAccount $account, User $actor, string $reason): BusinessAccount
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Removing a package requires a recorded reason.');
        }

        $this->database->transaction(function () use ($account, $actor, $reason): void {
            /** @var BusinessAccount $locked */
            $locked = BusinessAccount::query()->lockForUpdate()->findOrFail($account->id);

            if (! $locked->status->isOnboarding()) {
                throw new InvalidArgumentException((string) __('package.remove.not_onboarding'));
            }

            if ($this->requirements->activationPaymentSettled($locked) || $this->paymentInFlight($locked)) {
                throw new InvalidArgumentException((string) __('package.remove.paid'));
            }

            $terms = UserPackage::query()
                ->where('business_account_id', $locked->id)
                ->whereIn('status', [UserPackageStatus::PendingPayment, ...UserPackageStatus::entitling()])
                ->lockForUpdate()
                ->get();

            if ($terms->isEmpty()) {
                throw new InvalidArgumentException((string) __('package.remove.none'));
            }

            foreach ($terms as $term) {
                if ($term->status === UserPackageStatus::PendingPayment) {
                    // As when a partner chooses again: superseded, kept.
                    UserPackage::query()->whereKey($term->id)->update(['status' => UserPackageStatus::Superseded]);

                    continue;
                }

                if ($term->canTransitionTo(UserPackageStatus::Cancelled)) {
                    $term->transitionTo(UserPackageStatus::Cancelled);
                    $term->forceFill(['cancelled_at' => now()])->save();
                }
            }

            $keepsPayment = $locked->activationPaidOutsidePlatform();

            $before = [
                'packages' => $terms->map(fn (UserPackage $term) => $term->terms()?->name)->filter()->values()->all(),
                'payment_waived' => $locked->activationPaymentIsWaived(),
                'paid_outside' => $keepsPayment,
            ];

            $locked->forceFill(['current_user_package_id' => null])->save();

            if (! $keepsPayment) {
                $locked->forceFill([
                    'activation_payment_waived_at' => null,
                    'activation_payment_waived_by' => null,
                    'activation_payment_waiver_reason' => null,
                ])->save();
            }

            $this->audit->handle(new AuditEntry(
                action: 'package.removed_for_onboarding',
                actorId: $actor->id,
                auditableType: BusinessAccount::class,
                auditableId: $locked->id,
                before: $before,
                after: ['packages' => [], 'payment_waived' => $keepsPayment, 'paid_outside' => $keepsPayment],
                reason: $reason,
                accountId: $locked->id,
                module: 'package',
                isSensitive: true,
            ));

            $account->setRawAttributes($locked->getAttributes(), sync: true);
        });

        // Back to choosing a package: the status follows the records.
        $this->onboarding->handle($account, 'Package removed by Banij.');

        return $account->refresh();
    }

    protected function paymentInFlight(BusinessAccount $account): bool
    {
        return Payment::query()
            ->where('business_account_id', $account->id)
            ->where('purpose', PaymentPurpose::Activation)
            ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::ReconciliationRequired])
            ->exists();
    }
}
