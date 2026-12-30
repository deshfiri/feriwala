<?php

use App\Domain\Account\Actions\ChangeOwnerMobileByCode;
use App\Domain\Account\Actions\SendMobileVerificationCode;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\VerificationCodes;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\SmsEventSwitch;
use App\Http\Controllers\Erp\MobileVerificationController;
use App\Integrations\Sms\Contracts\SmsProvider;
use App\Integrations\Sms\Data\SmsResult;
use App\Integrations\Sms\Exceptions\SmsProviderUnavailable;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * An owner at the start of the funnel: email confirmed, mobile not.
 */
function mobileScreenOwner(): User
{
    $account = testBusinessAccount(AccountStatus::Registered);

    $account->owner->forceFill([
        'mobile' => '+8801712345678',
        'mobile_verified_at' => null,
        'email_verified_at' => now(),
    ])->save();

    return $account->owner->fresh();
}

function mobileScreenCodePending(User $user): bool
{
    return app(VerificationCodes::class)->isPending(SendMobileVerificationCode::PURPOSE, (string) $user->mobile);
}

it('is closed to guests', function () {
    $this->get(route('verification.mobile'))->assertRedirect(route('login'));
});

it('opens for an account waiting on its mobile, showing the number masked', function () {
    // Where the stepper's "Verify your mobile number" leads — once a 404.
    $this->actingAs($owner = mobileScreenOwner())
        ->get(route('verification.mobile'))
        ->assertRedirect(route('verification.show'));

    $this->actingAs($owner)
        ->get(route('verification.show'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/verify')
            ->where('step', 'mobile')
            ->where('contact', '+88017•••••678')
            ->where('code_pending', false),
        );
});

it('sends nothing just because the page was opened', function () {
    // A reload or a prefetch must not text somebody.
    $user = mobileScreenOwner();

    $this->actingAs($user)->get(route('verification.show'))->assertOk();

    expect(mobileScreenCodePending($user))->toBeFalse();
});

it('sends a code when asked', function () {
    $user = mobileScreenOwner();

    $this->actingAs($user)
        ->post(route('verification.mobile.send'))
        ->assertRedirect(route('verification.show'));

    expect(mobileScreenCodePending($user))->toBeTrue();
});

it('says no code can be sent while an administrator has these codes switched off', function () {
    app(SmsEventSwitch::class)->set(SmsEvent::MobileVerification->value, false);
    $user = mobileScreenOwner();

    $this->actingAs($user)
        ->post(route('verification.mobile.send'))
        ->assertSessionHasErrors(['resend' => __('sms.event_switch.code_off')]);

    // No code issued, so no cooldown spent either.
    expect(mobileScreenCodePending($user))->toBeFalse();
});

it('asks for a wait rather than sending again straight away', function () {
    $user = mobileScreenOwner();

    $this->actingAs($user)->post(route('verification.mobile.send'));

    $this->actingAs($user)
        ->post(route('verification.mobile.send'))
        ->assertSessionHasErrors([
            'resend' => 'A code was sent a moment ago. Wait a minute before asking for another.',
        ]);
});

it('stops a script asking for code after code, or guessing on and on', function () {
    $user = mobileScreenOwner();

    foreach (range(1, 3) as $ask) {
        $this->actingAs($user)->post(route('verification.mobile.send'))->assertRedirect();
    }

    $this->actingAs($user)->post(route('verification.mobile.send'))->assertTooManyRequests();

    // Guessing has a limit of its own, so asking for codes never spends it.
    foreach (range(1, 10) as $guess) {
        $this->actingAs($user)->post(route('verification.mobile.verify'), ['code' => '000000'])->assertRedirect();
    }

    $this->actingAs($user)->post(route('verification.mobile.verify'), ['code' => '000000'])->assertTooManyRequests();
});

it('confirms the number and moves the account on', function () {
    $user = mobileScreenOwner();
    $code = app(VerificationCodes::class)->issue(SendMobileVerificationCode::PURPOSE, $user->mobile);

    $this->actingAs($user)
        ->post(route('verification.mobile.verify'), ['code' => $code])
        ->assertRedirect(route('packages.index', absolute: false));

    expect($user->fresh()->mobile_verified_at)->not->toBeNull()
        // Package selection is next (D39).
        ->and($user->businessAccount->fresh()->status)->toBe(AccountStatus::PackageSelectionPending);
});

it('refuses a wrong code and confirms nothing', function () {
    $user = mobileScreenOwner();
    $code = app(VerificationCodes::class)->issue(SendMobileVerificationCode::PURPOSE, $user->mobile);

    $this->actingAs($user)
        ->post(route('verification.mobile.verify'), ['code' => $code === '000000' ? '111111' : '000000'])
        ->assertSessionHasErrors([
            'code' => 'That code is not right, or it has expired. Check it, or send a new one.',
        ]);

    expect($user->fresh()->mobile_verified_at)->toBeNull()
        ->and($user->businessAccount->fresh()->status)->toBe(AccountStatus::Registered);
});

it('asks for a six-digit code', function (string $code, string $message) {
    $this->actingAs(mobileScreenOwner())
        ->post(route('verification.mobile.verify'), ['code' => $code])
        ->assertSessionHasErrors(['code' => $message]);
})->with([
    'missing' => ['', 'The code field is required.'],
    'too short' => ['12345', 'The code field must be 6 digits.'],
    'not digits' => ['abcdef', 'The code field must be 6 digits.'],
]);

it('sends a number already confirmed on to the next step without texting it', function () {
    $user = mobileScreenOwner();
    $user->forceFill(['mobile_verified_at' => now()])->save();

    $this->actingAs($user)
        ->get(route('verification.mobile'))
        ->assertRedirect(route('packages.index', absolute: false));

    $this->actingAs($user)
        ->post(route('verification.mobile.send'))
        ->assertRedirect(route('packages.index', absolute: false));

    expect(mobileScreenCodePending($user))->toBeFalse();
});

describe('a number typed wrong at registration (D152)', function () {
    it('sends the code to the new number, and takes it only once the code comes back', function () {
        $user = mobileScreenOwner();

        $this->actingAs($user)
            ->post(route('verification.mobile.send'), ['mobile' => '01812345678', 'mobile_country' => 'BD'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('verification.show'));

        expect($user->fresh()->mobile)->toBe('+8801712345678')
            ->and(mobileScreenCodePending($user))->toBeFalse();
        $this->get(route('verification.show'))->assertInertia(fn (Assert $page) => $page
            ->where('contact', '+88018•••••678')
            ->where('code_pending', true));

        $code = app(VerificationCodes::class)->issue(ChangeOwnerMobileByCode::PURPOSE, $user->id.':+8801812345678');
        $this->post(route('verification.mobile.verify'), ['code' => $code === '000000' ? '111111' : '000000'])->assertSessionHasErrors('code');
        $this->post(route('verification.mobile.verify'), ['code' => $code])->assertRedirect(route('packages.index', absolute: false));

        expect($user->fresh()->mobile)->toBe('+8801812345678')
            ->and($user->fresh()->mobile_verified_at)->not->toBeNull()
            ->and($user->businessAccount->fresh()->status)->toBe(AccountStatus::PackageSelectionPending);
    });

    it('refuses a number that has an account, or is not a mobile, and stays with the first', function (string $number) {
        User::factory()->create(['mobile' => '+8801912345678']);
        $user = mobileScreenOwner();

        $this->actingAs($user)
            ->post(route('verification.mobile.send'), ['mobile' => $number, 'mobile_country' => 'BD'])
            ->assertSessionHasErrors('mobile');

        $this->get(route('verification.show'))->assertInertia(fn (Assert $page) => $page->where('contact', '+88017•••••678'));
    })->with(['taken' => '01912345678', 'not a mobile' => '12345']);

    it('goes back to the first number when it is typed again', function () {
        $user = mobileScreenOwner();
        $this->actingAs($user)->post(route('verification.mobile.send'), ['mobile' => '01812345678', 'mobile_country' => 'BD']);

        $this->post(route('verification.mobile.send'), ['mobile' => '01712345678', 'mobile_country' => 'BD'])->assertSessionHasNoErrors();

        expect(mobileScreenCodePending($user))->toBeTrue();
        $this->get(route('verification.show'))->assertInertia(fn (Assert $page) => $page->where('contact', '+88017•••••678'));
    });
});

it('texts one person six times an hour at most, whatever number they give', function () {
    $user = mobileScreenOwner();

    foreach (range(1, MobileVerificationController::PER_HOUR) as $time) {
        $this->actingAs($user)
            ->post(route('verification.mobile.send'), ['mobile' => "0181234567{$time}", 'mobile_country' => 'BD'])
            ->assertSessionHasNoErrors();
        $this->travel(61)->seconds();
    }

    $this->actingAs($user)
        ->post(route('verification.mobile.send'), ['mobile' => '01812345679', 'mobile_country' => 'BD'])
        ->assertSessionHasErrors('resend');
});

it('says so when the text cannot go out, and lets another be asked for at once', function (Closure $answer, array $number) {
    $user = mobileScreenOwner();
    $sms = $this->mock(SmsProvider::class);
    $answer($sms->shouldReceive('send')->once());

    $this->actingAs($user)
        ->post(route('verification.mobile.send'), $number)
        ->assertSessionHasErrors(['resend' => __('auth.verify.text_not_sent')]);

    $this->get(route('verification.show'))->assertInertia(fn (Assert $page) => $page
        ->where('step', 'mobile')
        ->where('code_pending', false)
        ->where('resend_in', 0));

    $sms->shouldReceive('send')->once()->andReturn(SmsResult::accepted());
    $this->post(route('verification.mobile.send'), $number)->assertSessionHasNoErrors();
    $this->get(route('verification.show'))->assertInertia(fn (Assert $page) => $page->where('code_pending', true));
})->with([
    'nothing to sign in with' => [fn ($send) => $send->andThrow(SmsProviderUnavailable::missingCredentials('gennet'))],
    'refused by the provider' => [fn ($send) => $send->andReturn(SmsResult::rejected('No balance'))],
])->with([
    'the number on file' => [[]],
    'another number' => [['mobile' => '01812345678', 'mobile_country' => 'BD']],
]);
