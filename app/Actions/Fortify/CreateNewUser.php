<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Domain\Account\Actions\OpenPartnerAccount;
use App\Domain\Account\Enums\Gender;
use App\Models\User;
use App\Support\Localization\Countries;
use App\Support\Localization\InternationalMobile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

/**
 * Checks what somebody registering typed (§5.1 step one, §5.2), and opens the
 * account from it.
 *
 * The website only asks for the checking: there the account is opened once the
 * email address is verified (D152). The mobile app still opens it at once.
 */
class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(
        private OpenPartnerAccount $open,
    ) {}

    /**
     * Validate and create a newly registered user.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        return $this->open->handle($this->validate($input), null);
    }

    /**
     * What the form asks for, checked, with the mobile as it will be kept.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(array $input): array
    {
        $details = Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
            'mobile' => ['required', 'string', 'max:20', Rule::unique(User::class, 'mobile')],
            // The country the number belongs to (D39): any country, so a partner
            // living abroad can register. Defaults to the country of residence.
            'mobile_country' => ['nullable', 'string', 'size:2', Rule::in(array_keys(app(InternationalMobile::class)->codes()))],
            /*
             * A date of birth in the future is a typo, and one from the 1800s
             * is a slipped century. Bounded on both sides so the mistake is
             * caught at the form rather than found later in a report.
             */
            'date_of_birth' => ['nullable', 'date', 'before:today', 'after:1900-01-01'],

            // Closed sets, not free text. A column that accepts anything
            // accumulates four spellings of one answer and no report can group
            // them again afterwards.
            'gender' => ['nullable', Rule::in(Gender::values())],
            'country' => ['nullable', Rule::in(app(Countries::class)->codes())],

            'nationality' => ['nullable', 'string', 'max:64'],
            'referral_code' => ['nullable', 'string', 'max:16'],

            // Carried through from the invitation link. Not validated against
            // the database here: an unusable token means "register normally",
            // not "refuse the registration".
            'invitation' => ['nullable', 'string', 'max:64'],

            // §5.2 requires both acceptances, so they are validated rather than
            // assumed from the presence of a form.
            'terms_accepted' => ['accepted'],
            'privacy_accepted' => ['accepted'],
        ], [
            'terms_accepted.accepted' => 'You must accept the terms and conditions.',
            'privacy_accepted.accepted' => 'You must accept the privacy policy.',
        ])->validate();

        $details['mobile'] = $this->internationalMobile($details);

        return $details;
    }

    /**
     * The mobile in E.164, from the chosen country and the number as typed
     * (D39). Refused when it cannot be read as a number of that country, or when
     * the same number is already registered in any form.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    private function internationalMobile(array $input): string
    {
        $country = $input['mobile_country'] ?? $input['country'] ?? app(Countries::class)->default();
        $mobile = app(InternationalMobile::class)->normalise((string) $country, (string) $input['mobile']);

        if ($mobile === null) {
            throw ValidationException::withMessages(['mobile' => __('onboarding.refused.mobile_invalid')]);
        }

        if (User::query()->where('mobile', $mobile)->exists()) {
            throw ValidationException::withMessages(['mobile' => __('validation.unique', ['attribute' => 'mobile'])]);
        }

        return $mobile;
    }
}
