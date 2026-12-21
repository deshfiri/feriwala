<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Website\Actions\ManageWebhookEndpoint;
use App\Domain\Website\Actions\PublishWebsiteEvent;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Queries\HostingTrouble;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * A store whose hosting Banij cannot connect to is named to staff, on evidence
 * only, with a message for the partner's host (D93).
 */
beforeEach(function () {
    Notification::fake();
    $this->freezeSecond();

    $account = websiteTestAccount(extra: [PackageFeature::DropshippingEnabled->value => '1']);
    $this->website = Website::factory()->forAccount($account)->active()->create(['domain' => 'shop.example.com']);
    $this->other = Website::factory()->forAccount($account)->active()->create(['domain' => 'other.example.com']);
    app(ManageWebhookEndpoint::class)->configure($this->website, $account->owner, 'https://shop.example.com/webhooks/banij-api');

    $this->answer = null;
    Http::fake(fn () => is_string($this->answer) ? throw new ConnectionException($this->answer) : $this->answer);
});

const HOSTING_TROUBLE_NO_CONNECTION = 'cURL error 28: Failed to connect to shop.example.com port 443 after 5002 ms: Timeout was reached (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)';

/** One update sent to the store, and how its hosting took it. */
function hostingTroubleSend(mixed $answer): void
{
    static $subject = 0;

    test()->answer = $answer;
    app(PublishWebsiteEvent::class)->handle(test()->website, WebhookEvent::WebsiteUpdated, ['id' => 'X'], 'website', ++$subject);
}

/** @return array{since: string, silent: bool, message: string}|null */
function hostingTroubleNow(): ?array
{
    return app(HostingTrouble::class)->of(test()->website->refresh());
}

function hostingTroubleOthersReached(): void
{
    test()->other->forceFill(['last_delivery_at' => now()])->save();
}

it('is named once no connection has opened for an hour while another store is reached', function (string $error) {
    $since = now();
    hostingTroubleSend($error);
    $this->travel(59)->minutes();
    hostingTroubleSend($error);
    hostingTroubleOthersReached();

    expect(hostingTroubleNow())->toBeNull();

    $this->travel(1)->minutes();
    hostingTroubleSend($error);

    expect(hostingTroubleNow())->since->toBe($since->toIso8601String())->silent->toBeTrue();
})->with([
    'no answer to the connection' => [HOSTING_TROUBLE_NO_CONNECTION],
    'timed out connecting' => ['cURL error 28: Connection timed out after 5001 milliseconds'],
    'refused' => ['cURL error 7: Failed to connect to shop.example.com port 443 after 80 ms: Connection refused'],
]);

it('is not named when Banij reaches no other store either', function () {
    hostingTroubleOthersReached();
    $this->travel(1)->minutes();
    hostingTroubleSend(HOSTING_TROUBLE_NO_CONNECTION);
    $this->travel(2)->hours();
    hostingTroubleSend(HOSTING_TROUBLE_NO_CONNECTION);

    expect(hostingTroubleNow())->toBeNull();
});

it('is not named for a store that was reached, however it answered', function (Closure $answer) {
    hostingTroubleSend(HOSTING_TROUBLE_NO_CONNECTION);
    $this->travel(2)->hours();
    hostingTroubleSend(HOSTING_TROUBLE_NO_CONNECTION);
    hostingTroubleOthersReached();
    expect(hostingTroubleNow())->not->toBeNull();

    $this->travel(1)->minutes();
    hostingTroubleSend($answer());

    expect(hostingTroubleNow())->toBeNull();
})->with([
    'took it' => [fn () => Http::response(['status' => 'ok'])],
    'its own error' => [fn () => Http::response(['message' => 'Server Error'], 500)],
    'too slow' => [fn () => 'cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received'],
]);

it('goes away once a signed test lands, on a new address, and while the website is not open', function () {
    $named = function () {
        hostingTroubleSend(HOSTING_TROUBLE_NO_CONNECTION);
        $this->travel(2)->hours();
        hostingTroubleSend(HOSTING_TROUBLE_NO_CONNECTION);
        hostingTroubleOthersReached();
        expect(hostingTroubleNow())->not->toBeNull();
        $this->travel(1)->minutes();
    };

    $named();
    $this->website->forceFill(['last_delivery_at' => now()])->save();
    expect(hostingTroubleNow())->toBeNull();

    $this->travel(1)->minutes();
    $named();
    $this->website->forceFill(['status' => WebsiteStatus::Suspended])->save();
    expect(hostingTroubleNow())->toBeNull();

    $this->website->forceFill(['status' => WebsiteStatus::Active])->save();
    expect(hostingTroubleNow())->not->toBeNull();
    app(ManageWebhookEndpoint::class)->configure($this->website, $this->website->businessAccount->owner, 'https://www.shop.example.com/webhooks/banij-api');
    expect(hostingTroubleNow())->toBeNull();
});

it('gives staff a message that asks about calling out only when the store is silent too', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    hostingTroubleSend(HOSTING_TROUBLE_NO_CONNECTION);
    $this->travel(2)->hours();
    hostingTroubleSend(HOSTING_TROUBLE_NO_CONNECTION);
    hostingTroubleOthersReached();

    $hub = parse_url(url('/'), PHP_URL_HOST);
    $outgoing = __('website.connection.hosting.message.outgoing', ['hub' => $hub]);

    $this->actingAs(testPlatformStaff(PlatformRole::Admin))
        ->get(route('admin.websites.integration.show', $this->website->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('hosting_trouble.silent', true)
            ->where('hosting_trouble.message', fn (string $message) => str_contains($message, 'shop.example.com')
                && str_contains($message, $outgoing) && preg_match('/:(store|hub|since)\b/', $message) === 0));

    $this->website->forceFill(['last_api_seen_at' => now()])->save();

    expect(hostingTroubleNow())
        ->silent->toBeFalse()
        ->message->not->toContain($outgoing);

    expect(array_keys(Lang::get('website.connection.hosting.message', [], 'bn')))
        ->toBe(array_keys(Lang::get('website.connection.hosting.message', [], 'en')));
});
