<?php

namespace App\Domain\Account\Registration;

use App\Domain\Account\Actions\AdvanceAccountPastVerification;
use App\Domain\Account\Actions\SkipMobileVerificationIfNotRequired;
use App\Domain\Account\MobileVerificationRequirement;
use App\Domain\Account\OnboardingProgress;
use App\Models\User;
use App\Support\Navigation\HomeRoute;

/**
 * What somebody with a login still has to verify, and where they go once there
 * is nothing left (D152): an owner straight to the next step of setting up the
 * business, which after registering is choosing a package.
 */
class VerificationSteps
{
    public function __construct(
        protected MobileVerificationRequirement $mobile,
        protected SkipMobileVerificationIfNotRequired $skip,
        protected AdvanceAccountPastVerification $advance,
        protected OnboardingProgress $progress,
        protected HomeRoute $home,
    ) {}

    public function next(User $user): ?string
    {
        return match (true) {
            ! $user->hasVerifiedEmail() => 'email',
            $this->mobile->holdsBack($user) => 'mobile',
            default => null,
        };
    }

    public function urlAfter(User $user): string
    {
        $account = $user->businessAccount;

        if ($account === null || $account->owner_id !== $user->id || ! $account->status->isOnboarding()) {
            return $this->home->urlFor($user);
        }

        $this->skip->handle($account);
        $this->advance->handle($account, 'Contacts verified.');

        return $this->progress->nextUrl($account->refresh());
    }
}
