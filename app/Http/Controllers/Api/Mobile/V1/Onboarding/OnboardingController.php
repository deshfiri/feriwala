<?php

namespace App\Http\Controllers\Api\Mobile\V1\Onboarding;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Actions\AdvanceOnboarding;
use App\Domain\Account\OnboardingProgress;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Resources\Mobile\Onboarding\OnboardingProgressResource;
use Illuminate\Http\Request;

/**
 * The activation status (§33.4, §5.4).
 */
class OnboardingController extends MobileController
{
    use ResolvesBusinessAccount;

    /**
     * Activation status
     *
     * The stepper: which step the account is on, which are done, the one thing to
     * do next, and the reviewer's feedback when KYC was sent back. Reachable
     * before and after activation. A login with no business account (platform
     * staff, an invitee) gets `403` `This area is for business accounts.`
     * Fetching it also brings the account up to its records: a step Banij
     * completed on its behalf is passed, and a mobile-verification step an
     * administrator has since switched off is skipped.
     */
    public function status(Request $request, OnboardingProgress $progress, AdvanceOnboarding $advance): OnboardingProgressResource
    {
        $account = $this->businessAccountFor($request);

        // The status brought up to the account's records (D109), as on the web.
        $advance->handle($account, 'Onboarding brought up to date with its records.');

        return new OnboardingProgressResource($progress->for($account->fresh() ?? $account));
    }
}
