<?php

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycSubmission;
use App\Integrations\Sms\Contracts\SmsProvider;
use App\Integrations\Sms\Data\SmsMessage;
use App\Integrations\Sms\Data\SmsResult;
use App\Notifications\Account\BusinessEmailConfirmation;
use App\Support\Money\Money;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;

/*
 * A mobile or email is proved before onboarding takes it (D113): the owner's
 * new mobile by a code to it, a business mobile of its own by a code, and a
 * business email of its own by a link.
 */

function contactProofApplicant(AccountStatus $status = AccountStatus::KycSubmitted): BusinessAccount
{
    $account = testBusinessAccount($status);
    $account->owner->forceFill(['mobile' => '+8801711111111', 'mobile_verified_at' => now(), 'email_verified_at' => now()])->save();

    Payment::create([
        'business_account_id' => $account->id,
        'purpose' => PaymentPurpose::Activation,
        'status' => PaymentStatus::Paid,
        'amount' => Money::fromDecimal('6000.00'),
        'currency_code' => 'BDT',
        'completed_at' => now(),
    ]);

    KycSubmission::create(['business_account_id' => $account->id, 'status' => KycStatus::Submitted, 'round' => 1]);

    $account->forceFill(['personal_details_completed_at' => now()])->save();

    return $account->refresh();
}

/** The code in the last SMS sent. */
function contactProofCode(Collection $sent): string
{
    preg_match('/\\d{6}/', $sent->last()->body, $match);

    return $match[0] ?? '';
}

beforeEach(function () {
    Notification::fake();
    $this->sent = collect();
    $this->app->instance(SmsProvider::class, new class($this->sent) implements SmsProvider
    {
        public function __construct(private $sent) {}

        public function send(SmsMessage $message): SmsResult
        {
            $this->sent->push($message);

            return SmsResult::accepted('test-'.$this->sent->count());
        }

        public function name(): string
        {
            return 'spy';
        }

        public function balance(): ?string
        {
            return null;
        }

        public function isConfigured(): bool
        {
            return true;
        }

        public function requiredConfiguration(): array
        {
            return [];
        }

        public function missingConfiguration(): array
        {
            return [];
        }
    });
});

describe("the owner's mobile", function () {
    it('changes an unverified mobile only once the code sent to the new number comes back, and is verified then', function () {
        $account = contactProofApplicant();
        $owner = $account->owner;
        $owner->forceFill(['mobile_verified_at' => null])->save();
        $number = ['mobile_country' => 'BD', 'mobile_number' => '01822223333'];

        $this->actingAs($owner)->postJson(route('onboarding.details.mobile.code'), $number)
            ->assertOk()->assertJsonPath('mobile', '+8801822223333');

        expect($this->sent->last()->to)->toBe('+8801822223333')
            ->and($owner->fresh()->mobile)->toBe('+8801711111111');

        $this->actingAs($owner)->put(route('onboarding.details.mobile.update'), [...$number, 'code' => '000000'])
            ->assertSessionHasErrors('code');
        expect($owner->fresh()->mobile)->toBe('+8801711111111');

        $this->actingAs($owner)->postJson(route('onboarding.details.mobile.code'), $number)->assertStatus(422);
        $this->travel(61)->seconds();
        $this->actingAs($owner)->postJson(route('onboarding.details.mobile.code'), $number)->assertOk();

        $this->actingAs($owner)->put(route('onboarding.details.mobile.update'), [...$number, 'code' => contactProofCode($this->sent)])
            ->assertSessionHasNoErrors();

        expect($owner->fresh()->mobile)->toBe('+8801822223333')
            ->and($owner->fresh()->mobile_verified_at)->not->toBeNull();
    });

    it('keeps a verified mobile as it is while the account is set up', function () {
        $account = contactProofApplicant();
        $owner = $account->owner;
        $number = ['mobile_country' => 'BD', 'mobile_number' => '01822223333'];

        $this->actingAs($owner)->postJson(route('onboarding.details.mobile.code'), $number)
            ->assertStatus(422)->assertJsonValidationErrors('mobile_number');
        $this->actingAs($owner)->put(route('onboarding.details.mobile.update'), [...$number, 'code' => '123456'])
            ->assertSessionHasErrors('mobile_number');

        expect($this->sent)->toBeEmpty()
            ->and($owner->fresh()->mobile)->toBe('+8801711111111');
    });

    it('refuses a number somebody else signs in with', function () {
        $account = contactProofApplicant();
        $account->owner->forceFill(['mobile_verified_at' => null])->save();
        testBusinessAccount()->owner->forceFill(['mobile' => '+8801822223333'])->save();

        $this->actingAs($account->owner)
            ->postJson(route('onboarding.details.mobile.code'), ['mobile_country' => 'BD', 'mobile_number' => '01822223333'])
            ->assertStatus(422)->assertJsonValidationErrors('mobile_number');

        expect($this->sent)->toBeEmpty();
    });
});

describe('a business mobile of its own', function () {
    it('is proved by a code, and only that number counts', function () {
        $account = contactProofApplicant();
        $number = ['mobile_country' => 'BD', 'mobile_number' => '01944445555'];

        $this->actingAs($account->owner)->postJson(route('onboarding.business.mobile.code'), $number)->assertOk();
        $this->actingAs($account->owner)->postJson(route('onboarding.business.mobile.confirm'), [...$number, 'code' => contactProofCode($this->sent)])
            ->assertOk()->assertJsonPath('verified', true);

        $account->refresh();
        expect($account->business_mobile)->toBe('+8801944445555')
            ->and($account->business_mobile_verified_at)->not->toBeNull();

        $this->actingAs($account->owner)->get(route('onboarding.business.edit'))
            ->assertInertia(fn ($page) => $page->where('proved.mobile', '+8801944445555'));
    });

    it('is proved the same way from the app', function () {
        $account = contactProofApplicant();
        Sanctum::actingAs($account->owner, ['*']);
        $number = ['mobile_country' => 'BD', 'mobile_number' => '01944445555'];

        $this->postJson(route('mobile.v1.onboarding.application.business.mobile.code'), $number)->assertOk();
        $this->postJson(route('mobile.v1.onboarding.application.business.mobile.confirm'), [...$number, 'code' => '111111'])->assertStatus(422);
        $this->postJson(route('mobile.v1.onboarding.application.business.mobile.confirm'), [...$number, 'code' => contactProofCode($this->sent)])->assertOk();

        expect($account->fresh()->business_mobile_verified_at)->not->toBeNull();
    });
});

describe('a business email of its own', function () {
    it('does not use up the mobile code or the next link by waiting for the link to be opened', function () {
        $this->freezeTime();
        $owner = contactProofApplicant()->owner;

        $this->actingAs($owner)->postJson(route('onboarding.business.email.link'), ['email' => 'shop@example.com'])->assertOk();

        // The page asks every four seconds.
        foreach (range(1, 15) as $time) {
            $this->actingAs($owner)->getJson(route('onboarding.business.contact'))->assertOk();
        }

        $this->actingAs($owner)->postJson(route('onboarding.business.mobile.code'), ['mobile_country' => 'BD', 'mobile_number' => '01944445555'])->assertOk();
        $this->actingAs($owner)->postJson(route('onboarding.business.mobile.confirm'), ['mobile_country' => 'BD', 'mobile_number' => '01944445555', 'code' => contactProofCode($this->sent)])->assertOk();
        $this->actingAs($owner)->postJson(route('onboarding.business.email.link'), ['email' => 'other@example.com'])->assertOk();
    });

    it('is proved by opening the link sent to it, signed in or not', function () {
        $account = contactProofApplicant();

        $this->actingAs($account->owner)->postJson(route('onboarding.business.email.link'), ['email' => 'Shop@Example.com'])->assertOk();

        $link = null;
        Notification::assertSentTo(new AnonymousNotifiable, BusinessEmailConfirmation::class, function (BusinessEmailConfirmation $mail, array $channels, AnonymousNotifiable $to) use (&$link) {
            $link = $mail->link;

            return $to->routes['mail'] === 'shop@example.com';
        });

        $this->actingAs($account->owner)->getJson(route('onboarding.business.contact'))->assertJsonPath('email', null);

        auth()->logout();
        $this->get($link)->assertRedirect(route('login'));

        expect($account->fresh()->business_email)->toBe('shop@example.com')
            ->and($account->fresh()->business_email_verified_at)->not->toBeNull();

        $this->actingAs($account->owner)
            ->put(route('onboarding.business.update'), [
                'name' => 'Shop',
                'use_personal_mobile' => true, 'use_personal_email' => false, 'email' => 'shop@example.com', 'has_address' => false,
            ])
            ->assertSessionHasNoErrors();
    });

    it('refuses a link that was changed or has run out', function () {
        $account = contactProofApplicant();
        $link = URL::temporarySignedRoute('onboarding.business.email.confirm', now()->addHour(), ['business' => $account->public_id, 'email' => 'shop@example.com']);

        $this->get(str_replace('shop%40example.com', 'other%40example.com', $link))->assertForbidden();
        $this->travel(2)->hours();
        $this->get($link)->assertForbidden();

        expect($account->fresh()->business_email_verified_at)->toBeNull();
    });

    it('will not save an email that was not proved', function () {
        $account = contactProofApplicant();

        $this->actingAs($account->owner)
            ->put(route('onboarding.business.update'), [
                'name' => 'Shop',
                'use_personal_mobile' => true, 'use_personal_email' => false, 'email' => 'shop@example.com', 'has_address' => false,
            ])
            ->assertSessionHasErrors('email');

        expect($account->fresh()->business_setup_completed_at)->toBeNull();
    });
});
