<?php

namespace App\Domain\Account\Data;

use App\Domain\Account\Enums\OnboardingStep;
use App\Domain\Account\OnboardingState;

/**
 * What is true of one account's onboarding, read from its records (D109).
 *
 * The single answer to "where is this partner": the stepper, the guards on
 * each step's pages, the mobile app and the admin dossier all read it, so a
 * step Banij completed on the partner's behalf is done everywhere at once.
 * Built by {@see OnboardingState}.
 *
 * Submitting, verifying and approving stay different facts: identity
 * documents that are in count as the Identity step done, and only an approved
 * round lets the account be approved.
 */
final readonly class OnboardingFacts
{
    public function __construct(
        public bool $activated,
        public bool $emailVerified,
        public bool $verified,
        public bool $packageChosen,
        public ?string $packageName,
        public bool $packageAssignedByBanij,
        public bool $hasPendingSubscription,
        public bool $paid,
        public bool $paymentWaived,
        /** Banij recorded the activation payment as made outside the platform. */
        public bool $paidOutside,
        public bool $kycSubmitted,
        public bool $kycApproved,
        public bool $kycNeedsCorrection,
        public bool $businessComplete,
        public bool $applicationSubmitted,
        /**
         * Banij removed a package the partner had paid for outside the
         * platform: the payment is kept and Banij chooses the next package.
         */
        public bool $awaitingPackageFromBanij = false,
    ) {}

    public function isDone(OnboardingStep $step): bool
    {
        if ($this->activated) {
            return true;
        }

        return match ($step) {
            OnboardingStep::Registration => true,
            OnboardingStep::Verification => $this->verified,
            OnboardingStep::Package => $this->packageChosen,
            OnboardingStep::Payment => $this->paid,
            OnboardingStep::Kyc => $this->kycSubmitted && ! $this->kycNeedsCorrection,
            OnboardingStep::Business => $this->businessComplete,
            OnboardingStep::Review => $this->applicationSubmitted,
            OnboardingStep::Approval => false,
        };
    }

    /**
     * The first step not done, in the order of D39. Verification by Banij once
     * everything else is.
     */
    public function currentStep(): OnboardingStep
    {
        if ($this->activated) {
            return OnboardingStep::Approval;
        }

        foreach (OnboardingStep::ordered() as $step) {
            if (! $this->isDone($step)) {
                return $step;
            }
        }

        return OnboardingStep::Approval;
    }

    /**
     * Whether the partner may work on a step now: its address opens, its form
     * saves. Everything stays open to an activated account, which re-verifies
     * and renews through the same pages.
     *
     * - The package is chosen once verified, and changed only until it is paid
     *   for, and never when Banij assigned it.
     * - Payment opens once a package awaits it, and closes once it is paid or
     *   Banij waived it, so nothing is paid twice.
     * - Identity documents open only after payment (or Banij's waiver).
     */
    public function isOpen(OnboardingStep $step): bool
    {
        if ($this->activated) {
            return true;
        }

        return match ($step) {
            OnboardingStep::Package => $this->verified && ! $this->paid && ! $this->packageAssignedByBanij,
            OnboardingStep::Payment => $this->verified && $this->hasPendingSubscription && ! $this->paid,
            OnboardingStep::Kyc, OnboardingStep::Business, OnboardingStep::Review => $this->paid,
            default => true,
        };
    }
}
