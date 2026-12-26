<?php

namespace App\Domain\Account;

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Models\Payment;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Package\Actions\AssignOnboardingPackage;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\UserPackage;
use App\Models\User;

/**
 * Checks the conditions §5.1 and §44 require before activation — and, since
 * D39, that the partner has submitted their application.
 *
 * Payment verification, KYC approval, and administrative approval — all three,
 * every time. They are gathered here rather than checked inline so the same
 * answer serves the approval queue, the activation action, and the owner's own
 * onboarding stepper. A queue that shows an account as ready while the action
 * refuses it is worse than either being wrong alone.
 *
 * Asked of the **business account** (D23). Commercial onboarding is completed
 * once, by the owner: an invited staff member has no KYC, no package and no
 * activation payment of their own, and their unverified mobile has nothing to
 * do with whether the business may trade. Verification is therefore read from
 * the owner rather than from whoever happens to be signed in.
 */
class ActivationRequirements
{
    public function __construct(
        protected MobileVerificationRequirement $mobileVerification,
    ) {}

    /**
     * Reasons this account cannot yet be activated. Empty means it can.
     *
     * @return array<int, string>
     */
    public function unmet(BusinessAccount $account): array
    {
        $reasons = [];

        if ($account->isActivated()) {
            return ['This account is already active.'];
        }

        if ($account->status === AccountStatus::Closed || $account->status === AccountStatus::Suspended) {
            return ['This account is '.$account->status->label().'.'];
        }

        if (! $this->kycApproved($account)) {
            $reasons[] = 'KYC has not been approved.';
        } elseif (in_array($account->status, [AccountStatus::KycResubmissionRequired, AccountStatus::KycRejected], true)) {
            // Sent back after an earlier round was approved (D117): the old
            // approval no longer stands until the partner answers.
            $reasons[] = 'The identity documents were sent back for correction.';
        }

        if (! $this->activationPaid($account)) {
            $reasons[] = 'The activation payment has not been verified.';
        }

        if ($this->awaitsPackageFromBanij($account)) {
            $reasons[] = 'No package is assigned yet.';
        }

        if (! $this->ownerVerified($account)) {
            $reasons[] = 'Email and mobile are not both verified.';
        }

        // D39: the partner completes personal details and business setup and
        // submits the application; a correction request takes it back.
        if (! $account->hasSubmittedApplication()) {
            $reasons[] = 'The application has not been submitted.';
        }

        return $reasons;
    }

    public function areMet(BusinessAccount $account): bool
    {
        return $this->unmet($account) === [];
    }

    /**
     * §5.1: KYC approval is a precondition, not a formality.
     */
    public function kycApproved(BusinessAccount $account): bool
    {
        return KycSubmission::query()
            ->where('business_account_id', $account->id)
            ->where('status', KycStatus::Approved)
            ->exists();
    }

    /**
     * A settled activation payment must exist.
     *
     * Checks the payment's own status rather than the account's, because the
     * account status is what this decides — reading it here would be circular.
     */
    public function activationPaid(BusinessAccount $account): bool
    {
        // Waived by an administrator's recorded decision. No payment exists
        // and none is invented (see `CompleteAccountManually`).
        if ($account->activationPaymentIsWaived()) {
            return true;
        }

        return $this->givenFreeByBanij($account) || $this->activationPaymentSettled($account);
    }

    /**
     * How the activation payment was settled, for a reviewer to see: the
     * payment's reference, Banij's record of a payment outside the platform
     * or a waiver, or a package given for nothing (D109). Null when unpaid.
     */
    public function activationPaymentEvidence(BusinessAccount $account): ?string
    {
        $payment = Payment::query()
            ->where('business_account_id', $account->id)
            ->where('purpose', PaymentPurpose::Activation)
            ->settled()
            ->latest('completed_at')
            ->first();

        if ($payment !== null) {
            return $payment->reference;
        }

        if ($account->activationPaymentIsWaived()) {
            $by = User::query()->whereKey($account->activation_payment_waived_by)->value('name');
            $paidOutside = $account->activationPaidOutsidePlatform();

            return ($paidOutside ? 'Paid to Banij outside the platform' : 'Waived by Banij').($by === null ? '' : ', recorded by '.$by);
        }

        return $this->givenFreeByBanij($account) ? 'Package given by Banij, nothing to pay' : null;
    }

    /**
     * How the activation payment stands, in one word for the reviewer's card
     * (D120): paid, paid outside the platform, waived, a package given for
     * nothing, or null while it is owed. Met exactly when
     * {@see activationPaid()} is.
     *
     * @return 'paid'|'paid_outside'|'waived'|'free'|null
     */
    public function activationPaymentKind(BusinessAccount $account): ?string
    {
        return match (true) {
            $this->activationPaymentSettled($account) => 'paid',
            $account->activationPaymentIsWaived() => $account->activationPaidOutsidePlatform() ? 'paid_outside' : 'waived',
            $this->givenFreeByBanij($account) => 'free',
            default => null,
        };
    }

    /**
     * Money actually received for the activation: a settled payment. Not a
     * waiver and not a package Banij gave for free.
     */
    public function activationPaymentSettled(BusinessAccount $account): bool
    {
        return Payment::query()
            ->where('business_account_id', $account->id)
            ->where('purpose', PaymentPurpose::Activation)
            ->settled()
            ->exists();
    }

    /**
     * The partner paid Banij outside the platform, and Banij then removed the
     * package that payment was for (owner, 2026-12-26: allow it, keep the
     * payment). The money stays on the account, so the partner is not asked
     * to pay again, and as it was Banij that took it, Banij chooses the next
     * package: the partner waits for it and cannot be activated without one.
     */
    public function awaitsPackageFromBanij(BusinessAccount $account): bool
    {
        if (! $account->status->isOnboarding() || ! $account->activationPaidOutsidePlatform()) {
            return false;
        }

        return ! UserPackage::query()
            ->where('business_account_id', $account->id)
            ->whereIn('status', [UserPackageStatus::PendingPayment, ...UserPackageStatus::entitling()])
            ->exists();
    }

    /**
     * A package an administrator gave the account for nothing, manual or
     * promotional, while it was still being set up (D109). Banij decided the
     * partner pays nothing for it, and that recorded grant (audited, with its
     * reason) is the authorisation: the partner is not asked to pay. A package
     * the partner is to pay for is assigned awaiting payment instead
     * ({@see AssignOnboardingPackage}).
     */
    public function givenFreeByBanij(BusinessAccount $account): bool
    {
        if ($account->isActivated()) {
            return false;
        }

        return UserPackage::query()
            ->where('business_account_id', $account->id)
            ->whereIn('status', UserPackageStatus::entitling())
            ->whereIn('source', [SubscriptionSource::Manual, SubscriptionSource::Promotional])
            ->exists();
    }

    /**
     * The owner's email, and mobile when it is required (§5.1).
     *
     * Mobile is read directly rather than through {@see User::isVerified()},
     * which always asks for both -- that method states a fact about the
     * person, while this states what activation currently requires of them,
     * and the two are allowed to differ once an administrator switches
     * mobile verification off.
     */
    public function ownerVerified(BusinessAccount $account): bool
    {
        $owner = $account->owner;

        if ($owner === null || $owner->email_verified_at === null) {
            return false;
        }

        if (! $this->mobileVerification->isRequired()) {
            return true;
        }

        return $owner->mobile_verified_at !== null;
    }
}
