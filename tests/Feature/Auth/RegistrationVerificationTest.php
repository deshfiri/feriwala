<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\CompleteRegistration;
use App\Domain\Account\Actions\ConfigureMobileVerificationRequirement;
use App\Domain\Account\Actions\SendMobileVerificationCode;
use App\Domain\Account\ContactVerification\ContactMethod;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\AccountInvitation;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Models\ContactVerificationEvent;
use App\Domain\Account\Models\PendingRegistration;
use App\Domain\Account\Registration\RegistrationEmail;
use App\Domain\Account\Registration\VerificationEmail;
use App\Domain\Account\VerificationCodes;
use App\Domain\Audit\Models\AuditLog;
use App\Models\User;
use App\Notifications\Account\VerifyEmailAddress;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Registering on the website (D152): the form, then the email address, then the
 * mobile number, on one screen, then choosing a package. There is no account
 * until the address is verified, and no way past either step.
 */

/** @param array<string, string> $over */
function signUpForm(array $over = []): array
{
    return [
        'name' => 'Rahima Akter',
        'email' => 'rahima@example.com',
        'mobile' => '+8801712345678',
        'mobile_country' => 'BD',
        'country' => 'BD',
        'password' => testStrongPassword(),
        'password_confirmation' => testStrongPassword(),
        'terms_accepted' => '1',
        'privacy_accepted' => '1',
        ...$over,
    ];
}

/** The newest verification email sent to an address, as its reader has it. */
function signUpEmail(string $to = 'rahima@example.com'): VerifyEmailAddress
{
    $last = null;

    Notification::assertSentOnDemand(VerifyEmailAddress::class, function (VerifyEmailAddress $email, array $channels, object $reader) use ($to, &$last) {
        if ($reader->routes['mail'] === $to) {
            $last = $email;
        }

        return true;
    });

    return $last;
}

/** The address of the link, without the host it is on. */
function signUpLink(VerifyEmailAddress $email): string
{
    return Str::after($email->link, rtrim((string) config('app.url'), '/'));
}

/** Another browser: nobody signed in, and nothing filled in there. */
function signUpElsewhere(): void
{
    Auth::guard('web')->logout();
    session()->flush();
}

function signUpWrong(string $code): string
{
    return $code === '000000' ? '111111' : '000000';
}

beforeEach(function () {
    Notification::fake();
});

describe('the form', function () {
    it('makes no account and signs nobody in, and sends one email with a code and a link', function () {
        $this->post(route('register.store'), signUpForm(['email' => ' Rahima@Example.com ']))
            ->assertRedirect(route('verification.show'));

        $this->assertGuest();
        expect(User::query()->count())->toBe(0)
            ->and(BusinessAccount::query()->count())->toBe(0)
            ->and(PendingRegistration::query()->sole()->email)->toBe('rahima@example.com');

        Notification::assertSentOnDemandTimes(VerifyEmailAddress::class, 1);
        $email = signUpEmail();

        expect($email->code)->toMatch('/^\d{6}$/')
            ->and($email->link)->toStartWith(rtrim((string) config('app.url'), '/').'/verify/email/');
    });

    it('keeps the password only as a hash', function () {
        $this->post(route('register.store'), signUpForm());

        $kept = PendingRegistration::query()->sole();

        expect($kept->password)->not->toBe(testStrongPassword())
            ->and(password_verify(testStrongPassword(), $kept->password))->toBeTrue()
            ->and($kept->toArray())->not->toHaveKey('password');
    });

    it('refuses an address or a number that has an account', function () {
        User::factory()->create(['email' => 'rahima@example.com', 'mobile' => '+8801712345678']);

        $this->post(route('register.store'), signUpForm())->assertSessionHasErrors(['email', 'mobile']);

        expect(PendingRegistration::query()->count())->toBe(0);
        Notification::assertNothingSent();
    });

    it('takes the place of the form sent before it from the same browser', function () {
        $this->post(route('register.store'), signUpForm());
        $this->post(route('register.store'), signUpForm(['email' => 'right@example.com']));

        expect(PendingRegistration::query()->sole()->email)->toBe('right@example.com');
    });

    it('stops writing to one address after eight emails in an hour', function () {
        foreach (range(1, VerificationEmail::PER_HOUR) as $time) {
            signUpElsewhere();
            $this->travel(7)->seconds();
            $this->post(route('register.store'), signUpForm())->assertRedirect(route('verification.show'));
        }

        signUpElsewhere();
        $kept = PendingRegistration::query()->count();
        $this->travel(1)->minutes();

        $this->post(route('register.store'), signUpForm())->assertSessionHasErrors('email');

        expect(PendingRegistration::query()->count())->toBe($kept);
        Notification::assertSentOnDemandTimes(VerifyEmailAddress::class, VerificationEmail::PER_HOUR);
    });
});

describe('the email step', function () {
    it('shows the address masked, with the mobile step to come', function () {
        $this->post(route('register.store'), signUpForm());

        $this->get(route('verification.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/verify')
                ->where('step', 'email')
                ->where('steps', ['email', 'mobile'])
                ->where('contact', 'ra•••@example.com')
                ->where('code_pending', true)
                ->where('send_now', false)
                ->where('way_out', 'start_over'),
            );
    });

    it('is for somebody who has registered', function () {
        $this->get(route('verification.show'))->assertRedirect(route('login'));
    });

    it('makes the account from the code, signs them in and goes on to the mobile', function () {
        app()->setLocale('en');
        $this->post(route('register.store'), signUpForm());

        $this->post(route('verification.email.verify'), ['code' => signUpEmail()->code])
            ->assertRedirect(route('verification.show'));

        $user = User::query()->sole();
        $this->assertAuthenticatedAs($user);

        expect($user->hasVerifiedEmail())->toBeTrue()
            ->and($user->mobile)->toBe('+8801712345678')
            ->and($user->mobile_verified_at)->toBeNull()
            ->and($user->terms_accepted_at)->not->toBeNull()
            ->and($user->businessAccount->owner_id)->toBe($user->id)
            ->and($user->businessAccount->status)->toBe(AccountStatus::Registered)
            ->and(password_verify(testStrongPassword(), $user->password))->toBeTrue()
            ->and(AuditLog::query()->where('action', 'identity.email_verified')->count())->toBe(1)
            ->and(ContactVerificationEvent::query()->where('event', ContactVerificationEvent::VERIFIED)->oldest('id')->first()?->method)->toBe(ContactMethod::EmailOtp->value);

        $this->get(route('verification.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/verify')
                ->where('step', 'mobile')
                ->where('contact', '+88017•••••678')
                // The page asks for the first text itself, once it is open.
                ->where('send_now', true)
                ->where('way_out', 'change_number'),
            );
    });

    it('keeps the language they registered in', function () {
        $this->withSession(['locale' => 'bn'])->post(route('register.store'), signUpForm());

        expect(PendingRegistration::query()->sole()->locale)->toBe('bn')
            ->and(signUpEmail()->locale)->toBe('bn');

        $this->post(route('verification.email.verify'), ['code' => signUpEmail()->code]);

        expect(User::query()->sole()->locale)->toBe('bn');
    });

    it('refuses a wrong code and makes nothing', function () {
        $this->post(route('register.store'), signUpForm());

        $this->post(route('verification.email.verify'), ['code' => signUpWrong(signUpEmail()->code)])
            ->assertSessionHasErrors(['code' => __('common.verify_mobile.invalid')]);
        $this->post(route('verification.email.verify'), ['code' => 'abc'])->assertSessionHasErrors('code');

        $this->assertGuest();
        expect(User::query()->count())->toBe(0);
    });

    it('ends the code after five wrong tries, and the link still works', function () {
        $this->post(route('register.store'), signUpForm());
        $email = signUpEmail();

        foreach (range(1, VerificationCodes::MAX_ATTEMPTS) as $try) {
            $this->post(route('verification.email.verify'), ['code' => signUpWrong($email->code)]);
        }

        $this->post(route('verification.email.verify'), ['code' => $email->code])->assertSessionHasErrors('code');
        $this->get(signUpLink($email))->assertRedirect(route('verification.show'));

        expect(User::query()->count())->toBe(1);
    });

    it('stops somebody guessing on and on', function () {
        $this->post(route('register.store'), signUpForm());

        foreach (range(1, 10) as $guess) {
            $this->post(route('verification.email.verify'), ['code' => '000000']);
        }

        $this->post(route('verification.email.verify'), ['code' => '000000'])->assertTooManyRequests();
    });

    it('lets both the code and the link run out after an hour', function () {
        $this->post(route('register.store'), signUpForm());
        $email = signUpEmail();

        $this->travel(VerificationEmail::MINUTES - 1)->minutes();
        $this->get(route('verification.show'))->assertInertia(fn (Assert $page) => $page->where('code_pending', true));

        $this->travel(2)->minutes();
        $this->post(route('verification.email.verify'), ['code' => $email->code])->assertSessionHasErrors('code');
        $this->get(signUpLink($email))
            ->assertRedirect(route('verification.show'))
            ->assertSessionHas('info', __('auth.verify.link_expired'));

        expect(User::query()->count())->toBe(0);
    });

    it('sends another after a minute: its code counts, and links already sent go on working', function () {
        $this->post(route('register.store'), signUpForm());
        $first = signUpEmail();

        $this->post(route('verification.email.send'))->assertSessionHasErrors('resend');

        $this->travel(61)->seconds();
        $this->post(route('verification.email.send'))->assertSessionHasNoErrors()->assertRedirect(route('verification.show'));
        $second = signUpEmail();

        Notification::assertSentOnDemandTimes(VerifyEmailAddress::class, 2);

        if ($first->code !== $second->code) {
            $this->post(route('verification.email.verify'), ['code' => $first->code])->assertSessionHasErrors('code');
        }

        $this->get(signUpLink($first))->assertRedirect(route('verification.show'));
        expect(User::query()->count())->toBe(1);
    });

    it('says so when the email could not be sent, and offers another at once', function () {
        Notification::swap(new ChannelManager(app()));
        Mail::shouldReceive('mailer')->andThrow(new RuntimeException('The mail server is down.'));

        $this->post(route('register.store'), signUpForm())->assertRedirect(route('verification.show'));

        $this->get(route('verification.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('undelivered', true)
                ->where('code_pending', false)
                ->where('resend_in', 0)
                ->where('send_now', false),
            );
    });
});

describe('the link', function () {
    it('makes the account at once in the browser that filled in the form', function () {
        $this->post(route('register.store'), signUpForm());

        $this->get(signUpLink(signUpEmail()))->assertRedirect(route('verification.show'));

        $this->assertAuthenticatedAs(User::query()->sole());
        expect(ContactVerificationEvent::query()->where('event', ContactVerificationEvent::VERIFIED)->oldest('id')->first()?->method)->toBe(ContactMethod::EmailLink->value);
    });

    it('is verified by the page anywhere else, so a mail program that only opens it verifies nobody', function () {
        $this->post(route('register.store'), signUpForm());
        $link = signUpLink(signUpEmail());
        signUpElsewhere();

        $this->get($link)
            ->assertOk()
            // Nothing of whose it is, for whoever opened it.
            ->assertDontSee([signUpForm()['name'], signUpForm()['email'], ltrim(signUpForm()['mobile'], '0')])
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/verify')
                ->where('step', 'confirm')
                ->where('confirm_url', $link),
            );
        expect(User::query()->count())->toBe(0);

        $this->post($link)->assertRedirect(route('verification.show'));
        $this->assertAuthenticatedAs(User::query()->sole());
    });

    it('takes the first browser on too, once', function () {
        $this->post(route('register.store'), signUpForm());
        $link = signUpLink(signUpEmail());
        $first = session()->all();

        signUpElsewhere();
        $this->post($link);
        signUpElsewhere();

        // The page there looks for itself, and is on the mobile step.
        $this->withSession($first)->get(route('verification.show'))
            ->assertInertia(fn (Assert $page) => $page->where('step', 'mobile'));
        $this->assertAuthenticatedAs(User::query()->sole());
        expect(session()->has('registration.in_progress'))->toBeFalse();
    });

    it('does not take the first browser on once the password has been changed', function () {
        $this->post(route('register.store'), signUpForm());
        $link = signUpLink(signUpEmail());
        $first = session()->all();

        signUpElsewhere();
        $this->post($link);
        User::query()->sole()->forceFill(['password' => 'Another-Passw0rd!'])->save();
        signUpElsewhere();

        $this->withSession($first)->get(route('verification.show'))->assertRedirect(route('login'));
        $this->assertGuest();
    });

    it('does nothing twice: neither works once the other has been used', function () {
        $this->post(route('register.store'), signUpForm());
        $email = signUpEmail();
        $this->post(route('verification.email.verify'), ['code' => $email->code]);
        signUpElsewhere();

        $this->get(signUpLink($email))
            ->assertRedirect(route('login'))
            ->assertSessionHas('info', __('auth.verify.link_used'));
        $this->post(signUpLink($email))->assertRedirect(route('login'));

        $this->assertGuest();
        expect(User::query()->count())->toBe(1)
            ->and(app(VerificationCodes::class)->isPending(RegistrationEmail::PURPOSE, PendingRegistration::query()->sole()->public_id))->toBeFalse();
    });

    it('is refused with anything in it changed', function () {
        $this->post(route('register.store'), signUpForm());
        $link = signUpLink(signUpEmail());
        signUpElsewhere();

        $this->get($link.'&more=1')->assertRedirect(route('login'));
        $this->post(Str::replace('signature=', 'signature=0', $link))->assertRedirect(route('login'));

        expect(User::query()->count())->toBe(0);
    });

    it('carries nothing over from somebody else signed in there', function () {
        $this->post(route('register.store'), signUpForm());
        $link = signUpLink(signUpEmail());
        signUpElsewhere();

        $this->actingAs(User::factory()->create())->withSession(['left' => 'behind'])->post($link);

        $this->assertAuthenticatedAs(User::query()->where('email', 'rahima@example.com')->sole());
        expect(session()->has('left'))->toBeFalse();
    });
});

describe('one account, whoever else types the address', function () {
    it('gives each registration its own code, and the first one verified wins', function () {
        $this->post(route('register.store'), signUpForm(['name' => 'Somebody Else', 'mobile' => '+8801812345678']));
        $theirs = signUpEmail();
        signUpElsewhere();

        $this->post(route('register.store'), signUpForm());
        $mine = signUpEmail();

        if ($theirs->code !== $mine->code) {
            $this->post(route('verification.email.verify'), ['code' => $theirs->code])->assertSessionHasErrors('code');
        }

        $this->post(route('verification.email.verify'), ['code' => $mine->code])->assertRedirect(route('verification.show'));
        signUpElsewhere();
        $this->post(signUpLink($theirs))->assertRedirect(route('login'));

        expect(User::query()->sole()->name)->toBe('Rahima Akter')
            ->and(PendingRegistration::query()->count())->toBe(1);
    });

    it('answers with the account already made when asked twice', function () {
        $registration = PendingRegistration::factory()->create();

        $first = app(CompleteRegistration::class)->handle($registration, ContactMethod::EmailOtp);
        $second = app(CompleteRegistration::class)->handle($registration, ContactMethod::EmailLink);

        expect($second->is($first))->toBeTrue()
            ->and(User::query()->count())->toBe(1)
            ->and(BusinessAccount::query()->count())->toBe(1)
            ->and(AuditLog::query()->where('action', 'identity.email_verified')->count())->toBe(1);
    });

    it('goes back to the form, filled in, when the number was registered meanwhile', function () {
        $this->post(route('register.store'), signUpForm());
        User::factory()->create(['mobile' => '+8801712345678']);

        $this->post(route('verification.email.verify'), ['code' => signUpEmail()->code])
            ->assertRedirect(route('register'))
            ->assertInertiaFlash('toast.message', __('auth.verify.refused.mobile_taken'));

        $this->assertGuest();
        $this->get(route('register'))->assertInertia(fn (Assert $page) => $page
            ->where('prefill.email', 'rahima@example.com')
            ->where('prefill.mobile', '1712345678'));
    });
});

describe('leaving and coming back', function () {
    it('leads from the registration page back to the step they were on', function () {
        $this->post(route('register.store'), signUpForm());

        $this->get(route('register'))->assertRedirect(route('verification.show'));
    });

    it('carries on from the sign-in page with the same email and password', function () {
        $this->post(route('register.store'), signUpForm());
        signUpElsewhere();

        $this->post(route('login.store'), ['email' => 'rahima@example.com', 'password' => testStrongPassword()])
            ->assertRedirect(route('verification.show'));

        $this->assertGuest();
        $this->get(route('verification.show'))->assertInertia(fn (Assert $page) => $page->where('step', 'email'));
        expect(PendingRegistration::query()->count())->toBe(1);
    });

    it('says no more to a wrong password than to an address nobody registered', function () {
        $this->post(route('register.store'), signUpForm());
        signUpElsewhere();

        foreach (['rahima@example.com', 'nobody@example.com'] as $email) {
            $this->post(route('login.store'), ['email' => $email, 'password' => 'Wrong-Passw0rd!'])
                ->assertSessionHasErrors(['email' => __('auth.failed')]);
        }

        $this->get(route('verification.show'))->assertRedirect(route('login'));
    });

    it('has nothing to carry on from on the staff sign-in page', function () {
        $this->post(route('register.store'), signUpForm());
        signUpElsewhere();

        $this->post(route('admin.login.store'), ['email' => 'rahima@example.com', 'password' => testStrongPassword()])
            ->assertSessionHasErrors('email');
    });

    it('goes to the mobile step when only that is left', function () {
        $this->post(route('register.store'), signUpForm());
        $this->post(route('verification.email.verify'), ['code' => signUpEmail()->code]);
        signUpElsewhere();

        $this->post(route('login.store'), ['email' => 'rahima@example.com', 'password' => testStrongPassword()])
            ->assertRedirect(route('verification.show', absolute: false));

        $this->get(route('verification.show'))->assertInertia(fn (Assert $page) => $page->where('step', 'mobile'));
        expect(User::query()->count())->toBe(1);
    });

    it('goes back to the form to correct the address, filled in but for the password', function () {
        $this->post(route('register.store'), signUpForm(['referral_code' => 'ABC123']));

        $this->post(route('verification.start-over'))->assertRedirect(route('register', ['ref' => 'ABC123']));

        expect(PendingRegistration::query()->count())->toBe(0);
        $this->get(route('register', ['ref' => 'ABC123']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('referralCode', 'ABC123')
                ->where('prefill', [
                    'name' => 'Rahima Akter',
                    'email' => 'rahima@example.com',
                    'country' => 'BD',
                    'mobile' => '1712345678',
                    'mobile_country' => 'BD',
                ]));
    });

    it('asks to register again after a week, and forgets what was typed', function () {
        $this->post(route('register.store'), signUpForm());
        $this->travel(PendingRegistration::DAYS)->days();
        $this->travel(1)->minutes();

        $this->get(route('verification.show'))
            ->assertRedirect(route('register'))
            ->assertSessionHas('info', __('auth.verify.refused.expired'));

        $this->artisan('model:prune', ['--model' => [PendingRegistration::class]]);
        expect(PendingRegistration::query()->count())->toBe(0);
    });

    it('forgets a finished registration after a day and keeps one still waiting', function () {
        $waiting = PendingRegistration::factory()->create();
        app(CompleteRegistration::class)->handle(PendingRegistration::factory()->create(), ContactMethod::EmailOtp);
        $this->travel(25)->hours();

        $this->artisan('model:prune', ['--model' => [PendingRegistration::class]]);

        expect(PendingRegistration::query()->pluck('id')->all())->toBe([$waiting->id])
            ->and(User::query()->count())->toBe(1);
    });
});

describe('from both verified to choosing a package', function () {
    it('lets nobody at the packages before both are verified', function () {
        $this->post(route('register.store'), signUpForm());
        $this->get(route('packages.index'))->assertRedirect(route('login'));

        $this->post(route('verification.email.verify'), ['code' => signUpEmail()->code]);

        // Wherever they go, they come back to the step that was left.
        foreach (['dashboard', 'onboarding.status', 'verification.mobile', 'packages.index', 'kyc.create', 'onboarding.business.edit', 'onboarding.review.show', 'checkout.show'] as $page) {
            $at = route($page);

            for ($hops = 0; $hops < 4 && ($answer = $this->get($at))->isRedirect(); $hops++) {
                $at = $answer->headers->get('Location');
            }

            expect(parse_url((string) $at, PHP_URL_PATH))->toBe('/verify', $page);
            $answer->assertInertia(fn (Assert $screen) => $screen->component('auth/verify')->where('step', 'mobile'));
        }
    });

    it('opens the packages straight after the mobile is verified', function () {
        $this->post(route('register.store'), signUpForm());
        $this->post(route('verification.email.verify'), ['code' => signUpEmail()->code]);
        $user = User::query()->sole();

        $this->post(route('verification.mobile.send'))->assertRedirect(route('verification.show'));
        $code = app(VerificationCodes::class)->issue(SendMobileVerificationCode::PURPOSE, (string) $user->mobile);

        $this->post(route('verification.mobile.verify'), ['code' => $code])
            ->assertRedirect(route('packages.index', absolute: false));

        expect($user->fresh()->mobile_verified_at)->not->toBeNull()
            ->and($user->businessAccount->fresh()->status)->toBe(AccountStatus::PackageSelectionPending);
        $this->get(route('packages.index'))->assertOk();
    });

    it('goes straight to the packages while the mobile is not asked for', function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        app(ConfigureMobileVerificationRequirement::class)->handle(testPlatformStaff(PlatformRole::Admin), false);
        $this->post(route('register.store'), signUpForm());

        $this->get(route('verification.show'))->assertInertia(fn (Assert $page) => $page->where('steps', ['email']));
        $this->post(route('verification.email.verify'), ['code' => signUpEmail()->code]);

        $this->get(route('verification.show'))->assertRedirect(route('packages.index', absolute: false));
        expect(BusinessAccount::query()->where('owner_id', User::query()->where('email', 'rahima@example.com')->sole()->id)->sole()->status)
            ->toBe(AccountStatus::PackageSelectionPending);
    });

    it('takes somebody invited into the business that invited them', function () {
        $business = testAccountWithStaffLimit(5);
        $invitation = AccountInvitation::factory()->to('rahima@example.com')->create(['business_account_id' => $business->id]);

        $this->post(route('register.store'), signUpForm(['invitation' => $invitation->token]));
        $this->get(route('verification.show'))->assertInertia(fn (Assert $page) => $page->where('steps', ['email']));
        $this->post(route('verification.email.verify'), ['code' => signUpEmail()->code]);

        $this->get(route('verification.show'))->assertRedirect(route('dashboard', absolute: false));
        expect(User::query()->where('email', 'rahima@example.com')->sole()->businessAccount->id)->toBe($business->id)
            ->and(BusinessAccount::query()->count())->toBe(1);
    });
});
