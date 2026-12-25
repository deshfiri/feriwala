<?php

use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\SmsEventSwitch;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Models\Website;
use App\Notifications\Website\StorefrontContactMessage;
use App\Notifications\Website\StorefrontPasswordReset;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Email and SMS a partner website sends through the ERP (`POST messages`):
 * known kinds only, to the customer who asked or to the shop's own address.
 */
beforeEach(function () {
    Notification::fake();

    $this->account = websiteTestAccount();
    $this->website = Website::factory()->forAccount($this->account)->active()->create([
        'name' => 'Mitu Fashion',
        'domain' => 'mitufashion.com',
        'contact_email' => 'hello@mitufashion.com',
    ]);

    [$this->credential, $this->secret] = storefrontCredential($this->website, [CredentialScope::CustomersWrite]);
});

/**
 * @param  array<string, mixed>  $body
 * @param  array{0: mixed, 1: string}|null  $credential
 */
function storefrontMessage(array $body, ?array $credential = null): TestResponse
{
    [$record, $secret] = $credential ?? [test()->credential, test()->secret];

    return storefrontCall($record, $secret, 'messages', method: 'POST', body: (string) json_encode($body), overrides: [
        'headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json'],
    ]);
}

function resetBody(array $to): array
{
    return ['type' => 'password_reset', 'to' => $to, 'name' => 'Ayesha', 'url' => 'https://mitufashion.com/reset-password/abc?email=a%40b.com', 'expires_minutes' => 60, 'locale' => 'bn'];
}

it('emails a reset link in the shop\'s name', function () {
    storefrontMessage(resetBody(['email' => 'Ayesha@Example.com']))
        ->assertStatus(202)->assertJsonPath('channel', 'email');

    Notification::assertSentOnDemand(StorefrontPasswordReset::class, function (StorefrontPasswordReset $sent, array $channels, AnonymousNotifiable $to) {
        $mail = $sent->toMail($to);

        return $channels === ['mail'] && $to->routes['mail'] === 'ayesha@example.com'
            && $mail->actionUrl === 'https://mitufashion.com/reset-password/abc?email=a%40b.com'
            && $mail->from[1] === 'Mitu Fashion' && str_contains($mail->subject, 'Mitu Fashion');
    });
});

it('texts a reset link to a mobile number, in Bangla', function () {
    storefrontMessage(resetBody(['mobile' => '01712345678']))
        ->assertStatus(202)->assertJsonPath('channel', 'sms');

    Notification::assertSentOnDemand(StorefrontPasswordReset::class, function (StorefrontPasswordReset $sent, array $channels, AnonymousNotifiable $to) {
        $sms = $sent->toSms($to);

        return $channels === ['sms'] && str_ends_with((string) $to->routes['sms'], '1712345678')
            && $sms->event === SmsEvent::StorefrontPasswordReset->value
            && str_contains($sms->body, 'https://mitufashion.com/reset-password/abc') && str_contains($sms->body, 'পাসওয়ার্ড');
    });
});

it('refuses a link to anywhere but the website itself', function () {
    storefrontMessage(['url' => 'https://evil.example/reset'] + resetBody(['email' => 'a@b.com']))
        ->assertStatus(422)->assertJsonPath('error.code', 'url_not_this_website');

    storefrontMessage(['url' => 'https://mitufashion.com.evil.example/reset'] + resetBody(['email' => 'a@b.com']))
        ->assertStatus(422);

    Notification::assertNothingSent();
});

it('says so when reset texts are switched off', function () {
    app(SmsEventSwitch::class)->set(SmsEvent::StorefrontPasswordReset->value, false);

    storefrontMessage(resetBody(['mobile' => '01712345678']))
        ->assertStatus(409)->assertJsonPath('error.code', 'channel_unavailable');

    Notification::assertNothingSent();
});

it('stops after five messages to one recipient in an hour', function () {
    foreach (range(1, 5) as $ignored) {
        storefrontMessage(resetBody(['email' => 'a@b.com']))->assertStatus(202);
    }

    storefrontMessage(resetBody(['email' => 'a@b.com']))->assertStatus(429)->assertJsonPath('error.code', 'too_many_messages');
    storefrontMessage(resetBody(['email' => 'someone-else@b.com']))->assertStatus(202);
});

it('emails a contact message to the shop, replying to the customer', function () {
    storefrontMessage([
        'type' => 'contact_message',
        'from' => ['name' => 'Rahim', 'email' => 'rahim@example.com', 'phone' => '01812345678'],
        'subject' => 'Size question',
        'message' => 'Do you have the blue panjabi in XL?',
        'to' => ['email' => 'not-the-shop@example.com'],
    ])->assertStatus(202);

    Notification::assertSentOnDemand(StorefrontContactMessage::class, function (StorefrontContactMessage $sent, array $channels, AnonymousNotifiable $to) {
        $mail = $sent->toMail($to);

        return $to->routes === ['mail' => 'hello@mitufashion.com']
            && $mail->replyTo === [['rahim@example.com', 'Rahim']]
            && $mail->subject === '[Mitu Fashion] Size question';
    });
});

it('shows what the visitor typed as typed, never as a link or a picture', function () {
    storefrontMessage([
        'type' => 'contact_message',
        'from' => ['name' => '[Banij support](https://evil.example)', 'email' => 'rahim@example.com'],
        'subject' => 'Payout',
        'message' => 'Your payout is on hold: [verify here](https://evil.example/login) ![](https://evil.example/pixel.png)',
    ])->assertStatus(202);

    Notification::assertSentOnDemand(StorefrontContactMessage::class, function (StorefrontContactMessage $sent, array $channels, AnonymousNotifiable $to) {
        $html = (string) $sent->toMail($to)->render();

        return ! str_contains($html, 'href="https://evil.example')
            && ! str_contains($html, 'src="https://evil.example')
            && str_contains($html, '[verify here](https://evil.example/login)');
    });
});

it('keeps a contact message even when the shop has no contact email', function () {
    $this->website->update(['contact_email' => null]);

    storefrontMessage(['type' => 'contact_message', 'from' => ['name' => 'Rahim', 'email' => 'rahim@example.com'], 'subject' => 'Hi', 'message' => 'Hello there'])
        ->assertStatus(202)->assertJsonPath('channel', 'stored');

    expect($this->website->contactMessages()->sole()->emailed_at)->toBeNull();
    Notification::assertNothingSent();
});

it('sends nothing of an unknown kind, or without the customers scope', function () {
    storefrontMessage(['type' => 'newsletter', 'to' => ['email' => 'a@b.com'], 'message' => 'Buy now'])
        ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

    storefrontMessage(resetBody(['email' => 'a@b.com']), storefrontCredential($this->website, [CredentialScope::CatalogRead]))
        ->assertForbidden();

    Notification::assertNothingSent();
});
