<?php

namespace App\Http\Middleware;

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\OnboardingStep;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingProgress;
use App\Domain\Account\OnboardingState;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps each onboarding step shut until the steps before it are done (D109).
 *
 * `onboarding.step:kyc` on the identity pages and their API, so documents
 * cannot be sent before the package is paid for (or Banij waived it);
 * `onboarding.step:package` on choosing a package, shut once it is paid for
 * or Banij assigned it; `onboarding.step:payment` on the checkout, shut once
 * there is nothing left to pay. The same {@see OnboardingState} answers the
 * stepper, so the page a partner is sent to is the one the stepper shows.
 *
 * Only an account still being set up is held. An activated account passes,
 * because re-verification and renewal use the same pages, and so does anybody
 * with no business account: `business.activated` and `mobile.activated`
 * answer for them.
 *
 * A browser is sent to the step to do next with a word on why; the app gets a
 * 403 with `code` `onboarding_step_locked` and the `current_step` to open.
 */
class EnsureOnboardingStepIsOpen
{
    public function __construct(
        protected OnboardingState $state,
        protected OnboardingProgress $progress,
    ) {}

    public function handle(Request $request, Closure $next, string $step): Response
    {
        $guarded = OnboardingStep::tryFrom($step)
            ?? throw new InvalidArgumentException("[{$step}] is not an onboarding step.");

        $user = $request->user();
        $account = $user instanceof User ? $user->businessAccount : null;

        if ($account === null || $account->isActivated() || $this->verifiesAgainWhileSuspended($account, $guarded)) {
            return $next($request);
        }

        $facts = $this->state->facts($account);

        if ($facts->isOpen($guarded)) {
            return $next($request);
        }

        $message = __("onboarding.locked.{$guarded->value}");

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return new JsonResponse([
                'code' => 'onboarding_step_locked',
                'step' => $guarded->value,
                'current_step' => $facts->currentStep()->value,
                'message' => $message,
            ], Response::HTTP_FORBIDDEN);
        }

        return redirect()
            ->to($this->progress->nextUrl($account))
            ->with('info', $message);
    }

    /**
     * An account suspended after it was activated is not being set up either, and
     * sending the verification it owes is how the suspension ends (D147).
     */
    protected function verifiesAgainWhileSuspended(BusinessAccount $account, OnboardingStep $step): bool
    {
        return $step === OnboardingStep::Kyc
            && $account->status === AccountStatus::Suspended
            && $account->activated_at !== null;
    }
}
