<?php

namespace App\Domain\Account\Enums;

use App\Domain\Account\ActivationRequirements;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingState;

/**
 * The steps of the onboarding stepper (§33.4), in the order of D39: register,
 * verify, choose a package, pay, verify identity, business setup, submit,
 * then verification by Banij. There is no personal details step (D121): the
 * name and country are given at registration and the document's country in
 * the identity step, and nothing is asked twice.
 *
 * Deliberately fewer than the 22 account statuses. A user does not need to know
 * the difference between "KYC submitted" and "KYC under review" — both mean
 * "we have your documents". Statuses drive the system; these drive what a
 * person sees.
 */
enum OnboardingStep: string
{
    case Registration = 'registration';
    case Verification = 'verification';
    case Package = 'package';
    case Payment = 'payment';
    case Kyc = 'kyc';
    case Business = 'business';
    case Review = 'review';
    case Approval = 'approval';

    public function label(): string
    {
        return __('onboarding.steps.'.$this->value);
    }

    /**
     * Position in the sequence, from 1.
     */
    public function position(): int
    {
        return match ($this) {
            self::Registration => 1,
            self::Verification => 2,
            self::Package => 3,
            self::Payment => 4,
            self::Kyc => 5,
            self::Business => 6,
            self::Review => 7,
            self::Approval => 8,
        };
    }

    /**
     * @return array<int, self>
     */
    public static function ordered(): array
    {
        $steps = self::cases();

        usort($steps, fn (self $a, self $b) => $a->position() <=> $b->position());

        return $steps;
    }

    /**
     * The step an account is on: the first one its records do not show as done
     * (D109). Read from what happened rather than from the status, so a step
     * Banij completed on the partner's behalf is passed straight away.
     */
    public static function forAccount(BusinessAccount $account, ?ActivationRequirements $requirements = null): self
    {
        return app(OnboardingState::class)->facts($account)->currentStep();
    }

    /**
     * The step an account status belongs to, without the account behind it.
     */
    public static function forStatus(AccountStatus $status): self
    {
        return match ($status) {
            AccountStatus::Registered => self::Registration,

            AccountStatus::MobileVerificationPending,
            AccountStatus::EmailVerificationPending => self::Verification,

            AccountStatus::PackageSelectionPending => self::Package,

            AccountStatus::PaymentPending,
            AccountStatus::PaymentVerificationPending => self::Payment,

            AccountStatus::KycPending,
            AccountStatus::KycSubmitted,
            AccountStatus::KycUnderReview,
            AccountStatus::KycResubmissionRequired,
            AccountStatus::KycRejected => self::Kyc,

            // Approved under the earlier order and not yet paid: the package is next.
            AccountStatus::KycApproved => self::Package,

            default => self::Approval,
        };
    }
}
