<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteContactMessage;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use App\Domain\Website\StorefrontPolicies;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * What a storefront shows that is kept in Banij: its policy pages, social
 * links, favicon and category pictures, and the messages left on its contact
 * page — set here and read by the storefront through its API.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('public');
    Notification::fake();

    $this->account = websiteTestAccount();
    $this->website = Website::factory()->forAccount($this->account)->active()->create(['contact_email' => 'hello@shop.example']);

    [$this->credential, $this->secret] = storefrontCredential($this->website, [CredentialScope::CatalogRead, CredentialScope::CustomersWrite]);
});

it('keeps one set of policy pages for every website and tells every storefront', function () {
    Http::fake();
    $staff = testPlatformStaff(PlatformRole::SuperAdmin);
    $other = Website::factory()->forAccount(websiteTestAccount())->active()->create();
    [$theirCredential, $theirSecret] = storefrontCredential($other, [CredentialScope::CatalogRead]);
    WebsiteWebhookEndpoint::query()->create(['website_id' => $this->website->id, 'url' => 'https://shop.example/webhooks/banij-api', 'secret' => 'secret-for-tests-123456', 'secret_hint' => '3456', 'is_active' => true]);

    $this->actingAs($staff)
        ->put(route('admin.storefront-policies.update'), [
            'privacy_policy' => ['en' => '<h2>Your data</h2><p>:shop keeps your details <strong>safe</strong>.<script>alert(1)</script></p><p onclick="x()">We never <a href="javascript:alert(1)">sell</a> them.</p>', 'bn' => ''],
            'delivery_return_policy' => ['en' => 'Returns within 7 days.', 'bn' => '৭ দিনের মধ্যে ফেরত।'],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    foreach ([[$this->credential, $this->secret], [$theirCredential, $theirSecret]] as [$credential, $secret]) {
        storefrontCall($credential, $secret, 'site')
            ->assertOk()
            // Formatting kept; the script, the handler and the javascript: link gone.
            ->assertJsonPath('data.pages.privacy_policy', ['en' => '<h2>Your data</h2><p>:shop keeps your details <strong>safe</strong>.</p><p>We never sell them.</p>', 'bn' => null])
            ->assertJsonPath('data.pages.terms_of_service', ['en' => null, 'bn' => null])
            ->assertJsonPath('data.pages.delivery_return_policy.bn', '<p>৭ দিনের মধ্যে ফেরত।</p>');
    }

    // The website with a webhook is told at once.
    expect(DB::table('webhook_deliveries')->where('website_id', $this->website->id)->where('event_type', 'website.updated')->count())->toBe(1);
});

it('lets only staff who manage website settings change the policies', function () {
    $this->actingAs($this->account->owner)
        ->put(route('admin.storefront-policies.update'), ['privacy_policy' => ['en' => 'Mine']])
        ->assertForbidden();

    $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
        ->get(route('admin.storefront-policies.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('admin/storefront-policies')->where('pages.0', 'privacy_policy'));
});

it('keeps social links, refusing what is not an https address', function () {
    $this->actingAs($this->account->owner)
        ->put(route('websites.settings.social.update', $this->website->public_id), [
            'social_links' => ['facebook' => 'javascript:alert(1)'],
        ])
        ->assertSessionHasErrors('social_links.facebook');

    $this->actingAs($this->account->owner)
        ->put(route('websites.settings.social.update', $this->website->public_id), [
            'social_links' => ['facebook' => 'https://facebook.com/mitu', 'whatsapp' => '01712-345678', 'youtube' => ''],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($this->website->refresh()->social_links)->toBe([
        'facebook' => 'https://facebook.com/mitu',
        'whatsapp' => 'https://wa.me/8801712345678',
    ]);

    storefrontCall($this->credential, $this->secret, 'site')
        ->assertOk()
        ->assertJsonPath('data.social', ['facebook' => 'https://facebook.com/mitu', 'whatsapp' => 'https://wa.me/8801712345678']);
});

it('takes a favicon and hands the storefront its address', function () {
    $this->actingAs($this->account->owner)
        ->post(route('websites.settings.image.update', [$this->website->public_id, 'favicon']), [
            'image' => UploadedFile::fake()->image('icon.png', 64, 64),
        ])
        ->assertRedirect();

    expect($this->website->refresh()->favicon_path)->not->toBeNull();

    expect(storefrontCall($this->credential, $this->secret, 'site')->json('data.branding.favicon_url'))->toBeString();
});

it('keeps a contact message for the shop to read, mark and remove', function () {
    storefrontCall($this->credential, $this->secret, 'messages', method: 'POST', body: (string) json_encode([
        'type' => 'contact_message',
        'from' => ['name' => 'Rahim', 'email' => 'Rahim@Example.com', 'phone' => '01812345678'],
        'subject' => 'Size question',
        'message' => 'Do you have the blue panjabi in XL?',
    ]), overrides: ['headers' => ['Idempotency-Key' => (string) Str::uuid(), 'Content-Type' => 'application/json']])
        ->assertStatus(202)->assertJsonPath('channel', 'email');

    $message = WebsiteContactMessage::query()->sole();
    expect($message->website_id)->toBe($this->website->id)
        ->and($message->email)->toBe('rahim@example.com')
        ->and($message->emailed_at)->not->toBeNull()
        ->and($message->read_at)->toBeNull();

    $this->actingAs($this->account->owner)
        ->get(route('websites.messages.index', $this->website->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('websites/messages', false)
            ->where('unread', 1)
            ->where('messages.data.0.subject', 'Size question')
            ->where('messages.data.0.read', false));

    $this->actingAs($this->account->owner)
        ->patch(route('websites.messages.update', [$this->website->public_id, $message->public_id]), ['read' => true])
        ->assertRedirect();
    expect($message->refresh()->read_at)->not->toBeNull();

    $this->actingAs($this->account->owner)
        ->delete(route('websites.messages.destroy', [$this->website->public_id, $message->public_id]))
        ->assertRedirect();
    expect(WebsiteContactMessage::query()->count())->toBe(0);
});

it('narrows a shop\'s messages by what was typed and by read or unread', function () {
    $this->website->contactMessages()->create(['name' => 'Rahim', 'email' => 'rahim@example.com', 'subject' => 'Size question', 'message' => 'Blue panjabi in XL?']);
    $this->website->contactMessages()->create(['name' => 'Karim', 'email' => 'karim@example.com', 'subject' => 'Delivery', 'message' => 'When will it arrive?', 'read_at' => now()]);

    $this->actingAs($this->account->owner)
        ->get(route('websites.messages.index', [$this->website->public_id, 'search' => 'panjabi']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('messages.data', 1)
            ->where('messages.data.0.name', 'Rahim')
            ->where('messages.total', 1)
            ->where('filters', ['search' => 'panjabi', 'status' => null]));

    $this->actingAs($this->account->owner)
        ->get(route('websites.messages.index', [$this->website->public_id, 'status' => 'read']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('messages.data', 1)
            ->where('messages.data.0.name', 'Karim'));

    // Nothing matches: an empty page, the filters still there; "%" is searched as itself.
    $this->actingAs($this->account->owner)
        ->get(route('websites.messages.index', [$this->website->public_id, 'search' => '%', 'status' => 'unread']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('messages.data', 0)
            ->where('filters', ['search' => '%', 'status' => 'unread']));
});

it('finds a shop\'s message by the phone number however it is typed, or by words from different fields', function () {
    $this->website->contactMessages()->create(['name' => 'Rahim', 'email' => 'rahim@example.com', 'phone' => '+8801712345678', 'subject' => 'Size question', 'message' => 'Blue panjabi in XL?']);
    $this->website->contactMessages()->create(['name' => 'Karim', 'email' => 'karim@example.com', 'phone' => '+8801898765432', 'subject' => 'Delivery', 'message' => 'When will it arrive?']);

    foreach (['01712-345678', 'xl rahim'] as $search) {
        $this->actingAs($this->account->owner)
            ->get(route('websites.messages.index', [$this->website->public_id, 'search' => $search]))
            ->assertInertia(fn (Assert $page) => $page->has('messages.data', 1)->where('messages.data.0.name', 'Rahim'));
    }
});

it('shows one shop nothing of another shop\'s messages', function () {
    $other = websiteTestAccount();
    $theirs = Website::factory()->forAccount($other)->active()->create();
    $message = $theirs->contactMessages()->create(['name' => 'A', 'email' => 'a@b.com', 'subject' => 'Hi', 'message' => 'Hello there']);

    $this->actingAs($this->account->owner)->get(route('websites.messages.index', $theirs->public_id))->assertNotFound();
    $this->actingAs($this->account->owner)
        ->delete(route('websites.messages.destroy', [$theirs->public_id, $message->public_id]))
        ->assertNotFound();

    expect($message->fresh())->not->toBeNull();
});

it('reads a policy saved as plain text, before the editor, as paragraphs', function () {
    app(SettingsRepository::class)->define(StorefrontPolicies::SETTING, 'website', SettingType::Json);
    app(SettingsRepository::class)->set(StorefrontPolicies::SETTING, ['terms_of_service' => ['en' => "Line one\n\n<b>Line</b> two", 'bn' => null]]);

    expect(app(StorefrontPolicies::class)->all()['terms_of_service']['en'])
        ->toBe('<p>Line one</p><p>&lt;b&gt;Line&lt;/b&gt; two</p>');
});

it('keeps the lines and the bold of a policy typed in the editor', function () {
    Http::fake();

    $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
        ->put(route('admin.storefront-policies.update'), [
            // What Chrome sends: the first line bare, each next line a div, bold as a style.
            'terms_of_service' => ['en' => 'First line<div>Second <span style="font-weight: 700;">bold</span> line</div><div><br></div><div>Third line</div>', 'bn' => ''],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    storefrontCall($this->credential, $this->secret, 'site')
        ->assertOk()
        ->assertJsonPath('data.pages.terms_of_service.en', '<p>First line</p><p>Second <strong>bold</strong> line</p><p>Third line</p>');
});
