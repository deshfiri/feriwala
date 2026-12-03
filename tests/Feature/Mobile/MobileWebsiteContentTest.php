<?php

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Website\Models\Website;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/*
 * The storefront content kept in Banij, from the app: social links, favicon, category pictures and the contact-page inbox — the same as
 * the web screens, and only ever for the signed-in person's own website.
 */

beforeEach(function () {
    Storage::fake('public');

    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->website = Website::factory()->forAccount($this->account)->active()->create();

    Sanctum::actingAs($this->account->owner);
});

it('saves social links and returns them', function () {
    $this->putJson(route('mobile.v1.websites.settings.social.update', $this->website->public_id), [
        'social_links' => ['instagram' => 'http://insecure.example'],
    ])->assertUnprocessable()->assertJsonValidationErrors('social_links.instagram');

    $this->putJson(route('mobile.v1.websites.settings.social.update', $this->website->public_id), [
        'social_links' => ['instagram' => 'https://instagram.com/mitu', 'whatsapp' => '01712345678'],
    ])->assertOk()
        ->assertJsonPath('data.social_links.instagram', 'https://instagram.com/mitu')
        ->assertJsonPath('data.social_links.whatsapp', 'https://wa.me/8801712345678');

    $this->getJson(route('mobile.v1.websites.settings.show', $this->website->public_id))
        ->assertOk()
        ->assertJsonPath('social_networks.0', 'facebook')
        ->assertJsonPath('data.unread_messages', 0);
});

it('takes a favicon, and has nothing to change about categories', function () {
    $this->post(route('mobile.v1.websites.settings.image.update', [$this->website->public_id, 'favicon']), [
        'image' => UploadedFile::fake()->image('icon.png', 64, 64),
    ], ['Accept' => 'application/json'])->assertOk();

    expect($this->getJson(route('mobile.v1.websites.settings.show', $this->website->public_id))->json('data.favicon_url'))->toBeString();

    // Read only: they come with the products.
    $this->getJson(route('mobile.v1.websites.categories.index', $this->website->public_id))->assertOk()->assertJsonPath('data', []);
    $this->postJson('/api/mobile/v1/websites/'.$this->website->public_id.'/categories', ['name' => 'Saree'])->assertStatus(405);
});

it('reads, marks and removes contact messages, and only its own', function () {
    $message = $this->website->contactMessages()->create(['name' => 'Rahim', 'email' => 'rahim@example.com', 'subject' => 'Size question', 'message' => 'XL please']);

    $this->getJson(route('mobile.v1.websites.messages.index', $this->website->public_id))
        ->assertOk()
        ->assertJsonPath('data.0.subject', 'Size question')
        ->assertJsonPath('meta.unread', 1);

    $this->patchJson(route('mobile.v1.websites.messages.update', [$this->website->public_id, $message->public_id]), ['read' => true])
        ->assertOk()->assertJsonPath('data.read', true);

    $theirs = Website::factory()->forAccount(testBusinessAccount(AccountStatus::Active))->active()->create();
    $this->getJson(route('mobile.v1.websites.messages.index', $theirs->public_id))->assertNotFound();

    $this->deleteJson(route('mobile.v1.websites.messages.destroy', [$this->website->public_id, $message->public_id]))->assertNoContent();
    expect($this->website->contactMessages()->count())->toBe(0);
});
