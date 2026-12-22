<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Actions\AdvanceOnboarding;
use App\Domain\Account\OnboardingProgress;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The activation status screen (§33.4, §5.4).
 *
 * Reachable throughout onboarding. Once the account is activated it leads to
 * the Dashboard instead (D103): there is nothing left to set up.
 */
class OnboardingController extends Controller
{
    use ResolvesBusinessAccount;

    public function status(Request $request, OnboardingProgress $progress, AdvanceOnboarding $advance): Response|RedirectResponse
    {
        $account = $this->businessAccountFor($request);

        // Activated: the whole panel is open, and the Dashboard is home (D103).
        if ($account->isActivated()) {
            return to_route('dashboard')->with('info', __('onboarding.status.already_active'));
        }

        /*
         * Every unactivated account is redirected back to this exact page
         * (§5.4's middleware), which makes it the one reliable place to bring
         * the account's status up to its records (D103): a step Banij did on
         * the partner's behalf, a mobile-verification step switched off since.
         * A no-op for an account already where its records say.
         */
        $advance->handle($account, 'Onboarding brought up to date with its records.');

        return Inertia::render('onboarding/status', [
            'progress' => $progress->for($account->fresh() ?? $account),
        ]);
    }
}
