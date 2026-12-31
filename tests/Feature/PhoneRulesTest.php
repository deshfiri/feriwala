<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Models\User;
use App\Support\Localization\Countries;
use App\Support\Localization\InternationalMobile;
use App\Support\Localization\PhoneRules;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

function phoneRegistration(array $with): array
{
    return [
        'name' => 'Karim Uddin',
        'email' => 'karim@example.com',
        'password' => testStrongPassword(),
        'password_confirmation' => testStrongPassword(),
        'terms_accepted' => '1',
        'privacy_accepted' => '1',
        ...$with,
    ];
}

describe('every country', function () {
    it('has a name, a calling code, a number rule and a flag', function () {
        $codes = app(InternationalMobile::class)->codes();
        $rules = app(PhoneRules::class)->countries();

        expect(count($codes))->toBeGreaterThan(240)
            ->and(array_keys($codes))->toEqualCanonicalizing(array_keys($rules))
            ->and(app(Countries::class)->codes())->toEqualCanonicalizing(array_keys($codes));

        foreach ($codes as $iso => [$code]) {
            expect($rules[$iso]['code'])->toBe($code)
                ->and(is_file(public_path('flags/'.strtolower($iso).'.svg')))->toBeTrue("No flag for {$iso}");
        }
    });

    it('takes its own mobile however it is written, and none far too long or short', function () {
        $mobiles = app(InternationalMobile::class);

        foreach (app(PhoneRules::class)->countries() as $iso => $rule) {
            $full = '+'.$rule['code'].$rule['example'];

            expect($mobiles->normalise($iso, $rule['example']))->toBe($full, $iso)
                ->and($mobiles->normalise($iso, $full))->toBe($full, $iso)
                ->and($mobiles->normalise($iso, '00'.$rule['code'].' '.$rule['example']))->toBe($full, $iso)
                ->and($mobiles->normalise($iso, $full.'0000000'))->toBeNull($iso)
                ->and($mobiles->normalise($iso, $full[0].$rule['code'].substr($rule['example'], 0, 3)))->toBeNull($iso);
        }
    });
});

it('reads a number as its country writes it', function (string $country, string $typed, ?string $expected) {
    expect(app(InternationalMobile::class)->normalise($country, $typed))->toBe($expected);
})->with([
    'national' => ['BD', '01712-345678', '+8801712345678'],
    'without the zero' => ['BD', '1712345678', '+8801712345678'],
    'with the code' => ['BD', '8801712345678', '+8801712345678'],
    'in Bangla digits' => ['BD', '০১৭১২৩৪৫৬৭৮', '+8801712345678'],
    'no such operator' => ['BD', '01212345678', null],
    'a digit short' => ['BD', '0171234567', null],
    'a digit too many' => ['BD', '017123456789', null],
    'letters' => ['BD', '01712abc678', null],
    'the number of another country' => ['BD', '+447400123456', null],
    'a landline' => ['GB', '020 7946 0958', null],
    'the zero in brackets' => ['GB', '+44 (0)7400 123456', '+447400123456'],
    'a neighbour sharing the code' => ['US', '(506) 234-5678', '+15062345678'],
    'an area code nobody has' => ['US', '(111) 234-5678', null],
    'two digits in front' => ['HU', '06 20 123 4567', '+36201234567'],
    'a zero that stays' => ['CI', '01 23 45 67 89', '+2250123456789'],
]);

it('fills the picker back in from a stored number', function () {
    $mobiles = app(InternationalMobile::class);

    expect($mobiles->split('+12015550123', 'BD'))->toBe(['country' => 'US', 'national' => '2015550123'])
        ->and($mobiles->split('+15062345678', 'US'))->toBe(['country' => 'CA', 'national' => '5062345678'])
        ->and($mobiles->split('+8801712345678'))->toBe(['country' => 'BD', 'national' => '1712345678']);
});

describe('registration', function () {
    it('offers every country and every calling code', function () {
        $this->get(route('register'))->assertInertia(fn (Assert $page) => $page
            ->where('countries.0.value', 'BD')
            ->has('countries', count(app(Countries::class)->codes()))
            ->where('diallingCodes.0', ['value' => 'BD', 'label' => 'Bangladesh (+880)', 'name' => 'Bangladesh', 'code' => '880'])
            ->has('diallingCodes', count(app(InternationalMobile::class)->codes())));
    });

    it('keeps the country of residence apart from the country of the number', function () {
        $this->post(route('register.store'), phoneRegistration(['country' => 'NG', 'mobile_country' => 'BD', 'mobile' => '1712-345678']))
            ->assertSessionHasNoErrors();
        testVerifyRegistration('karim@example.com');

        $user = User::query()->where('email', 'karim@example.com')->firstOrFail();

        expect($user->country)->toBe('NG')->and($user->mobile)->toBe('+8801712345678');
    });

    it('refuses a number that does not belong to the chosen code', function () {
        $this->post(route('register.store'), phoneRegistration(['country' => 'BD', 'mobile_country' => 'AE', 'mobile' => '01712345678']))
            ->assertSessionHasErrors('mobile');

        expect(User::query()->where('email', 'karim@example.com')->exists())->toBeFalse();
    });
});

describe('customer details in the panel', function () {
    beforeEach(function () {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
        $this->account = testBusinessAccount();
        $this->details = [
            'business_name' => $this->account->name,
            'name' => $this->account->owner->name,
            'email' => $this->account->owner->email,
            'mobile' => $this->account->owner->mobile,
            'country' => 'BD',
            'reason' => 'Owner asked by phone.',
        ];
        $this->save = fn (array $with) => $this->actingAs($this->admin)
            ->put(route('admin.accounts.details.update', $this->account), [...$this->details, ...$with]);
    });

    it('opens an account with a mobile of the chosen code', function () {
        $new = ['name' => 'Rahim Uddin', 'business_name' => 'Rahim Traders', 'email' => 'rahim@example.com', 'country' => 'BD', 'reason' => 'Walked in.'];

        $this->actingAs($this->admin)
            ->post(route('admin.accounts.store'), [...$new, 'mobile_country' => 'AE', 'mobile' => '01712345678'])
            ->assertSessionHasErrors('mobile');

        $this->post(route('admin.accounts.store'), [...$new, 'mobile_country' => 'AE', 'mobile' => '50 123 4567'])
            ->assertSessionHasNoErrors();

        expect(User::query()->where('email', 'rahim@example.com')->value('mobile'))->toBe('+971501234567');
    });

    it('changes a number to one of the chosen code, and refuses a wrong one', function () {
        ($this->save)(['mobile_country' => 'GB', 'mobile' => '07400 123456', 'country' => 'GH'])->assertSessionHasNoErrors();

        expect($this->account->owner->fresh()->mobile)->toBe('+447400123456')
            ->and($this->account->owner->fresh()->country)->toBe('GH');

        ($this->save)(['mobile_country' => 'GB', 'mobile' => '01712345678'])->assertSessionHasErrors('mobile');
    });

    it('refuses a number another person has, however it is written', function () {
        User::factory()->create(['mobile' => '+8801999999999']);

        ($this->save)(['mobile_country' => 'BD', 'mobile' => '01999-999999'])->assertSessionHasErrors('mobile');
    });

    it('leaves a number saved long ago in an old shape alone', function () {
        $this->account->owner->forceFill(['mobile' => '0123456'])->save();

        ($this->save)(['mobile' => '0123456', 'name' => 'New Name'])->assertSessionHasNoErrors();

        expect($this->account->owner->fresh()->only(['mobile', 'name']))->toBe(['mobile' => '0123456', 'name' => 'New Name']);
    });
});
