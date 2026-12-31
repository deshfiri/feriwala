<?php

namespace App\Http\Controllers;

use App\Domain\Account\ContactVerification\ContactVerificationLog;
use App\Domain\Account\ContactVerification\ContactVerifications;
use App\Domain\Account\Exceptions\CodeNotSent;
use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Account\VerificationCodes;
use App\Domain\Notification\Exceptions\SmsEventSwitchedOff;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The page a partner or Supplier verifies an email address or mobile number
 * on, from a link in an email: no sign-in needed, because the account may not
 * be usable yet. The link is signed, time-limited, and good for one identity
 * and one channel only; the code itself is checked exactly as everywhere else.
 */
class ContactVerificationPageController extends Controller
{
    public function __construct(protected ContactVerifications $verifications) {}

    public function show(Request $request, string $type, string $identity, string $channel): Response
    {
        // An old link gets a page saying so, not a bare "forbidden".
        if (! $request->hasValidSignature()) {
            return Inertia::render('auth/verify-contact', ['expired' => true, 'channel' => $channel]);
        }

        $person = $this->resolve($type, $identity, $channel);
        $contact = (string) ($channel === 'email' ? $person->email : $person->mobile);

        return Inertia::render('auth/verify-contact', [
            'channel' => $channel,
            'contact' => ContactVerificationLog::hint($channel, $contact),
            'expired' => false,
            'verified' => $this->verifications->isVerified($person, $channel),
            'code_length' => VerificationCodes::LENGTH,
            'resend_in' => $this->verifications->secondsUntilResend($person, $channel),
            'verify_url' => $this->signed('contact-verification.verify', $request, $type, $identity, $channel),
            'resend_url' => $this->signed('contact-verification.resend', $request, $type, $identity, $channel),
        ]);
    }

    public function verify(Request $request, string $type, string $identity, string $channel): RedirectResponse
    {
        $person = $this->resolve($type, $identity, $channel);

        $validated = $request->validate(['code' => ['required', 'string', 'digits:'.VerificationCodes::LENGTH]]);

        if (! $this->verifications->confirm($person, $channel, $validated['code'])) {
            throw ValidationException::withMessages(['code' => __('contact_verification.errors.wrong_code')]);
        }

        return back();
    }

    public function resend(Request $request, string $type, string $identity, string $channel): RedirectResponse
    {
        $person = $this->resolve($type, $identity, $channel);

        try {
            $this->verifications->send($person, $channel);
        } catch (ResendTooSoon $wait) {
            throw ValidationException::withMessages(['resend' => __('contact_verification.errors.too_soon', ['seconds' => $wait->secondsRemaining])]);
        } catch (SmsEventSwitchedOff) {
            throw ValidationException::withMessages(['resend' => __('contact_verification.errors.sms_off')]);
        } catch (CodeNotSent) {
            throw ValidationException::withMessages(['resend' => __('auth.verify.text_not_sent')]);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['resend' => $refused->getMessage()]);
        }

        return back()->with('success', __('contact_verification.page.sent'));
    }

    /**
     * @return User|Supplier
     */
    protected function resolve(string $type, string $identity, string $channel): Model
    {
        abort_unless(in_array($channel, ['email', 'mobile'], true), 404);

        $person = match ($type) {
            'supplier' => Supplier::query()->where('public_id', $identity)->first(),
            'user' => User::query()->where('public_id', $identity)->first(),
            default => null,
        };

        abort_if($person === null, 404);

        return $person;
    }

    /**
     * The form's own address, signed to expire with the link that opened it.
     */
    protected function signed(string $route, Request $request, string $type, string $identity, string $channel): string
    {
        $expires = Carbon::createFromTimestamp((int) $request->query('expires', (string) now()->addMinutes(ContactVerifications::LINK_MINUTES)->timestamp));

        return URL::temporarySignedRoute($route, $expires, compact('type', 'identity', 'channel'));
    }
}
