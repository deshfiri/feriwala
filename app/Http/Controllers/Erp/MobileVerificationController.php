<?php

namespace App\Http\Controllers\Erp;

use App\Domain\Account\Actions\ChangeOwnerMobileByCode;
use App\Domain\Account\Actions\SendMobileVerificationCode;
use App\Domain\Account\Actions\VerifyMobile;
use App\Domain\Account\ContactVerification\ContactVerificationLog;
use App\Domain\Account\Exceptions\CodeNotSent;
use App\Domain\Account\Exceptions\OnboardingRefused;
use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Account\Exceptions\TooManyCodes;
use App\Domain\Account\MobileVerificationRequirement;
use App\Domain\Account\Registration\VerificationSteps;
use App\Domain\Account\VerificationCodes;
use App\Domain\Notification\Exceptions\SmsEventSwitchedOff;
use App\Http\Controllers\Controller;
use App\Http\Responses\VerificationScreen;
use App\Models\User;
use App\Support\Localization\InternationalMobile;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Response;

/**
 * Confirming the mobile number an account registered with (§5.1, P1-9), as the
 * second step of the one verification screen (D152).
 *
 * The codes and their limits live in {@see VerificationCodes}; this only carries
 * them to and from the person. Nothing is sent on opening the page: a GET that
 * texts somebody is one a prefetch or a reload fires again, at Banij's cost.
 *
 * A number typed wrong at registration can be put right here. The code goes to
 * the new number, and the account takes it only once the code comes back
 * ({@see ChangeOwnerMobileByCode}).
 */
class MobileVerificationController extends Controller
{
    /** Codes one person may have texted in an hour, and one number may be sent. */
    public const PER_HOUR = 6;

    private const NEW_NUMBER = 'verification.new_mobile';

    public function __construct(
        protected VerificationCodes $codes,
        protected MobileVerificationRequirement $requirement,
        protected VerificationSteps $steps,
        protected VerificationScreen $screen,
        protected RateLimiter $limiter,
    ) {}

    public function show(Request $request): Response|RedirectResponse
    {
        $user = $this->userFor($request);

        // One address for whoever is held back, with whatever brought them here.
        if ($this->steps->next($user) !== null) {
            $request->session()->reflash();

            return to_route('verification.show');
        }

        return $this->requirement->isOpenFor($user) ? $this->screenFor($user) : $this->onward($user);
    }

    public function screenFor(User $user): Response
    {
        return $this->screen->forMobileOf($user, ...$this->target($user));
    }

    public function send(Request $request, SendMobileVerificationCode $send, ChangeOwnerMobileByCode $change): RedirectResponse
    {
        $user = $this->userFor($request);

        if (! $this->requirement->isOpenFor($user)) {
            return $this->onward($user);
        }

        $this->chooseNumber($request, $user);
        [$mobile, $purpose, $identifier] = $this->target($user);
        $isNew = $purpose === ChangeOwnerMobileByCode::PURPOSE;

        try {
            $this->assertWithinBudget($user, $mobile);
            $isNew ? $change->sendCode($user, $mobile) : $send->handle($user);
        } catch (OnboardingRefused $refused) {
            session()->forget(self::NEW_NUMBER);

            throw ValidationException::withMessages(['mobile' => $refused->getMessage()]);
        } catch (ResendTooSoon) {
            // A wait, not a failure — they have done nothing wrong.
            throw ValidationException::withMessages(['resend' => __('common.verify_mobile.wait')]);
        } catch (TooManyCodes $refused) {
            throw ValidationException::withMessages(['resend' => $refused->getMessage()]);
        } catch (SmsEventSwitchedOff) {
            // Said plainly rather than claiming a code is on its way.
            throw ValidationException::withMessages(['resend' => __('sms.event_switch.code_off')]);
        } catch (CodeNotSent) {
            throw ValidationException::withMessages(['resend' => __('auth.verify.text_not_sent')]);
        }

        foreach ($this->budgets($user, $mobile) as $budget) {
            $this->limiter->hit($budget, 3600);
        }

        $this->screen->noteSent($purpose, $identifier);

        return $this->back($user);
    }

    public function verify(Request $request, VerifyMobile $verify, ChangeOwnerMobileByCode $change, ContactVerificationLog $log): RedirectResponse
    {
        $user = $this->userFor($request);

        if (! $this->requirement->isOpenFor($user)) {
            return $this->onward($user);
        }

        $code = (string) $request->validate(['code' => ['required', 'digits:'.VerificationCodes::LENGTH]])['code'];
        [$mobile, $purpose] = $this->target($user);

        if ($purpose === ChangeOwnerMobileByCode::PURPOSE && $user->ownedAccount !== null) {
            try {
                $change->confirm($user->ownedAccount, $user, $mobile, $code);
            } catch (OnboardingRefused $refused) {
                throw ValidationException::withMessages(['code' => $refused->refusal === 'code_wrong' ? __('common.verify_mobile.invalid') : $refused->getMessage()]);
            }

            session()->forget(self::NEW_NUMBER);

            return $this->onward($user);
        }

        /*
         * One message for wrong, expired, used up, and never sent alike —
         * {@see VerificationCodes::verify()} does not tell them apart either,
         * so the screen cannot leak which it was.
         */
        if (! $verify->handle($user, $code)) {
            throw ValidationException::withMessages(['code' => __('common.verify_mobile.invalid')]);
        }

        return $this->onward($user);
    }

    protected function userFor(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * The number the code goes to, and what its code is kept under.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    protected function target(User $user): array
    {
        $new = session(self::NEW_NUMBER);

        return is_string($new) && $new !== $user->mobile && $user->ownsBusinessAccount()
            ? [$new, ChangeOwnerMobileByCode::PURPOSE, $user->id.':'.$new]
            : [(string) $user->mobile, SendMobileVerificationCode::PURPOSE, (string) $user->mobile];
    }

    /** Another number typed on the screen, or the one on file again. */
    protected function chooseNumber(Request $request, User $user): void
    {
        if (! $request->filled('mobile') || ! $user->ownsBusinessAccount()) {
            return;
        }

        $mobiles = app(InternationalMobile::class);
        $validated = $request->validate([
            'mobile' => ['string', 'max:20'],
            'mobile_country' => ['required', 'string', 'size:2', Rule::in(array_keys($mobiles->codes()))],
        ]);

        $mobile = $mobiles->normalise($validated['mobile_country'], $validated['mobile'])
            ?? throw ValidationException::withMessages(['mobile' => __('onboarding.refused.mobile_invalid')]);

        session()->put(self::NEW_NUMBER, $mobile);
    }

    /**
     * @throws TooManyCodes
     */
    protected function assertWithinBudget(User $user, string $mobile): void
    {
        foreach ($this->budgets($user, $mobile) as $budget) {
            if ($this->limiter->tooManyAttempts($budget, self::PER_HOUR)) {
                throw new TooManyCodes($this->limiter->availableIn($budget));
            }
        }
    }

    /**
     * By person as well as by number: with the number free to change, a limit on
     * the number alone would let one login text any number of strangers.
     *
     * @return list<string>
     */
    protected function budgets(User $user, string $mobile): array
    {
        return ['mobile-codes:user:'.$user->id, 'mobile-codes:number:'.hash('sha256', $mobile)];
    }

    /** The page the code was asked for on. */
    protected function back(User $user): RedirectResponse
    {
        return to_route($this->steps->next($user) === 'mobile' ? 'verification.show' : 'verification.mobile');
    }

    /** The next step of setting up for an owner, the usual landing otherwise. */
    protected function onward(User $user): RedirectResponse
    {
        return redirect()->to($this->steps->urlAfter($user->refresh()));
    }
}
