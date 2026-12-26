<?php

namespace App\Domain\Account;

use App\Domain\Account\Data\OnboardingFacts;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\UserPackage;

/**
 * Reads an account's onboarding from its records, not from a stored step (D109).
 *
 * Each fact comes from what actually happened: the owner's verified contacts,
 * the subscription awaiting payment, a settled payment or Banij's waiver, the
 * identity rounds, the application's own timestamps. Whoever made it happen,
 * the partner or Banij, the step is done.
 *
 * The status is read only as evidence for accounts that reached the approval
 * gate before the application was recorded (D39), and for identity documents
 * reviewed under it. It never holds a partner back that the records say has
 * moved on: {@see Actions\AdvanceOnboarding} then brings the status up to them.
 */
class OnboardingState
{
    public function __construct(
        protected ActivationRequirements $requirements,
    ) {}

    public function facts(BusinessAccount $account): OnboardingFacts
    {
        $status = $account->status;
        $atGate = $status === AccountStatus::ApprovalPending;

        $pending = $this->pendingSubscription($account);
        $granted = $pending === null ? $this->onboardingGrant($account) : null;
        $package = $pending ?? $granted ?? $account->currentPackage;

        $paid = $atGate || $this->requirements->activationPaid($account);
        $kycApproved = $this->requirements->kycApproved($account);
        $kycNeedsCorrection = in_array($status, [AccountStatus::KycRejected, AccountStatus::KycResubmissionRequired], true);

        $submitted = $atGate || $account->hasSubmittedApplication();
        $awaitingPackage = $this->requirements->awaitsPackageFromBanij($account);

        return new OnboardingFacts(
            activated: $account->isActivated(),
            emailVerified: $account->owner?->email_verified_at !== null,
            verified: $this->requirements->ownerVerified($account),
            // By the records alone: a status still at payment whose package has
            // gone (superseded, expired) is asked to choose again.
            // A payment kept after Banij removed its package (owner,
            // 2026-12-26) is not a package: Banij still has to choose one.
            packageChosen: ($pending !== null || $granted !== null || $paid) && ! $awaitingPackage,
            packageName: $package?->terms()->name ?? $package?->package?->name,
            packageAssignedByBanij: $pending?->assigned_by !== null || $granted !== null,
            hasPendingSubscription: $pending !== null,
            paid: $paid,
            // Waived by a recorded decision, or the package was given free.
            paymentWaived: $account->activationPaymentIsWaived() || $this->requirements->givenFreeByBanij($account),
            // Recorded by Banij like a waiver, on a package that was sold.
            paidOutside: $account->activationPaymentIsWaived() && $pending?->source === SubscriptionSource::Purchase,
            kycSubmitted: ! $kycNeedsCorrection && ($kycApproved || $this->kycInReview($account) || in_array($status, [
                AccountStatus::KycSubmitted,
                AccountStatus::KycUnderReview,
                AccountStatus::KycApproved,
                AccountStatus::ApprovalPending,
            ], true)),
            kycApproved: $kycApproved,
            kycNeedsCorrection: $kycNeedsCorrection,
            businessComplete: $submitted || $account->business_setup_completed_at !== null,
            applicationSubmitted: $submitted,
            awaitingPackageFromBanij: $awaitingPackage,
        );
    }

    /** The package chosen or assigned, waiting on the activation payment. */
    public function pendingSubscription(BusinessAccount $account): ?UserPackage
    {
        /** @var UserPackage|null $subscription */
        $subscription = UserPackage::query()
            ->where('business_account_id', $account->id)
            ->where('status', UserPackageStatus::PendingPayment)
            ->latest('id')
            ->first();

        return $subscription;
    }

    /**
     * A package an administrator granted live while the account was still
     * being set up (the path before D109): the package is decided, and as it was
     * given for nothing the payment counts as done too
     * ({@see ActivationRequirements::givenFreeByBanij()}). The partner is asked
     * for neither.
     */
    public function onboardingGrant(BusinessAccount $account): ?UserPackage
    {
        if ($account->isActivated()) {
            return null;
        }

        /** @var UserPackage|null $grant */
        $grant = UserPackage::query()
            ->where('business_account_id', $account->id)
            ->whereIn('status', UserPackageStatus::entitling())
            ->latest('id')
            ->first();

        return $grant;
    }

    /** The latest identity round is with the reviewers. */
    protected function kycInReview(BusinessAccount $account): bool
    {
        $latest = KycSubmission::query()
            ->where('business_account_id', $account->id)
            ->orderByDesc('round')
            ->value('status');

        $status = $latest instanceof KycStatus ? $latest : KycStatus::tryFrom((string) $latest);

        return $status?->awaitsReview() ?? false;
    }
}
