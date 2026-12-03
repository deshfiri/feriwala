<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Website\Actions\ManageWebsiteSlides;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteSlide;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * The storefront's home page slider: the partner (or staff for them) adds,
 * changes, arranges and removes pictures; the storefront reads the shown ones,
 * in order, from the site endpoint, and is told when they change.
 */
beforeEach(function () {
    Storage::fake('public');
    Http::fake();

    $this->account = websiteTestAccount();
    $this->website = Website::factory()->forAccount($this->account)->active()->create();
});

function slideUpload(string $name = 'slide.jpg', int $width = 1280, int $height = 480): UploadedFile
{
    return UploadedFile::fake()->image($name, $width, $height);
}

function addSlide(mixed $test, Website $website, array $fields = []): WebsiteSlide
{
    $test->actingAs($website->businessAccount->owner)
        ->post(route('websites.settings.slides.store', $website->public_id), ['image' => slideUpload(), ...$fields])
        ->assertRedirect(route('websites.settings.edit', $website->public_id))
        ->assertSessionHasNoErrors();

    return $website->slides()->latest('id')->firstOrFail();
}

it('adds slides with a caption and link, and lists them in order on the settings page', function () {
    $first = addSlide($this, $this->website, ['title' => '  Eid sale  ', 'link_url' => '/category/eid']);
    $second = addSlide($this, $this->website, ['link_url' => 'https://example.com/offer']);

    expect($first->title)->toBe('Eid sale')
        ->and($first->link_url)->toBe('/category/eid')
        ->and($first->position)->toBe(1)
        ->and($second->position)->toBe(2);

    Storage::disk('public')->assertExists([$first->image_path, $second->image_path]);

    $this->actingAs($this->account->owner)
        ->get(route('websites.settings.edit', $this->website->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('slide_limit', ManageWebsiteSlides::MAX_SLIDES)
            ->has('website.slides', 2)
            ->where('website.slides.0.id', $first->public_id)
            ->where('website.slides.0.title', 'Eid sale')
            ->where('slide_size', ['width' => 1280, 'height' => 400])
            ->missing('website.slides.0.mobile_image_url')
            ->where('website.slides.1.link_url', 'https://example.com/offer'));
});

it('refuses a file that is not a picture, a picture too large, and a link that is not safe', function () {
    $this->actingAs($this->account->owner)
        ->post(route('websites.settings.slides.store', $this->website->public_id), ['image' => UploadedFile::fake()->create('slide.svg', 10, 'image/svg+xml')])
        ->assertSessionHasErrors('image');

    $this->actingAs($this->account->owner)
        ->post(route('websites.settings.slides.store', $this->website->public_id), ['image' => UploadedFile::fake()->create('big.jpg', 3000, 'image/jpeg')])
        ->assertSessionHasErrors('image');

    $this->actingAs($this->account->owner)
        ->post(route('websites.settings.slides.store', $this->website->public_id), ['image' => slideUpload(), 'link_url' => 'javascript:alert(1)'])
        ->assertSessionHasErrors('link_url');

    $this->actingAs($this->account->owner)
        ->post(route('websites.settings.slides.store', $this->website->public_id), [])
        ->assertSessionHasErrors('image');

    expect($this->website->slides()->count())->toBe(0);
});

it('holds ten pictures at most', function () {
    foreach (range(1, ManageWebsiteSlides::MAX_SLIDES) as $n) {
        WebsiteSlide::query()->create(['website_id' => $this->website->id, 'image_path' => "websites/x/slide-{$n}.jpg", 'position' => $n]);
    }

    $this->actingAs($this->account->owner)
        ->post(route('websites.settings.slides.store', $this->website->public_id), ['image' => slideUpload()])
        ->assertSessionHasErrors('image');

    expect($this->website->slides()->count())->toBe(ManageWebsiteSlides::MAX_SLIDES)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('changes a caption, link and picture, and deletes the file it replaced', function () {
    $slide = addSlide($this, $this->website, ['title' => 'Old']);
    $oldImage = $slide->image_path;

    $this->actingAs($this->account->owner)
        ->post(route('websites.settings.slides.update', [$this->website->public_id, $slide->public_id]), [
            'image' => slideUpload('new.jpg'),
            'title' => 'New caption',
            'link_url' => '',
        ])
        ->assertSessionHasNoErrors();

    $slide->refresh();

    expect($slide->title)->toBe('New caption')
        ->and($slide->link_url)->toBeNull()
        ->and($slide->image_path)->not->toBe($oldImage);

    Storage::disk('public')->assertExists($slide->image_path);
    Storage::disk('public')->assertMissing($oldImage);
});

it('hides and shows a slide without touching anything else', function () {
    $slide = addSlide($this, $this->website, ['title' => 'Keep me']);

    $this->actingAs($this->account->owner)
        ->post(route('websites.settings.slides.update', [$this->website->public_id, $slide->public_id]), ['is_active' => '0'])
        ->assertSessionHasNoErrors();

    expect($slide->refresh()->is_active)->toBeFalse()->and($slide->title)->toBe('Keep me');
});

it('arranges the slides, and refuses an order that is not exactly the shop\'s slides', function () {
    $a = addSlide($this, $this->website);
    $b = addSlide($this, $this->website);
    $c = addSlide($this, $this->website);

    $this->actingAs($this->account->owner)
        ->post(route('websites.settings.slides.reorder', $this->website->public_id), ['slides' => [$c->public_id, $a->public_id, $b->public_id]])
        ->assertSessionHasNoErrors();

    expect($this->website->slides()->arranged()->pluck('public_id')->all())->toBe([$c->public_id, $a->public_id, $b->public_id]);

    $theirs = WebsiteSlide::query()->create(['website_id' => Website::factory()->forAccount(websiteTestAccount())->active()->create()->id, 'image_path' => 'websites/y/s.jpg']);

    foreach ([[$a->public_id, $b->public_id], [$a->public_id, $a->public_id, $b->public_id], [$a->public_id, $b->public_id, $theirs->public_id]] as $order) {
        $this->actingAs($this->account->owner)
            ->post(route('websites.settings.slides.reorder', $this->website->public_id), ['slides' => $order])
            ->assertSessionHasErrors('slides');
    }

    expect($this->website->slides()->arranged()->pluck('public_id')->all())->toBe([$c->public_id, $a->public_id, $b->public_id]);
});

it('removes a slide and its files', function () {
    $slide = addSlide($this, $this->website, []);
    $paths = [$slide->image_path];

    $this->actingAs($this->account->owner)
        ->delete(route('websites.settings.slides.destroy', [$this->website->public_id, $slide->public_id]))
        ->assertRedirect();

    expect(WebsiteSlide::query()->count())->toBe(0);
    Storage::disk('public')->assertMissing($paths);
});

it('keeps another account\'s slides out of reach, and a closed shop unchanged', function () {
    $other = Website::factory()->forAccount(websiteTestAccount())->active()->create();
    $theirs = WebsiteSlide::query()->create(['website_id' => $other->id, 'image_path' => 'websites/y/s.jpg']);

    $this->actingAs($this->account->owner)
        ->delete(route('websites.settings.slides.destroy', [$other->public_id, $theirs->public_id]))
        ->assertNotFound();

    // Their slide, through my website's address: not mine to find.
    $this->actingAs($this->account->owner)
        ->delete(route('websites.settings.slides.destroy', [$this->website->public_id, $theirs->public_id]))
        ->assertNotFound();

    expect($theirs->fresh())->not->toBeNull();

    $mine = WebsiteSlide::query()->create(['website_id' => $this->website->id, 'image_path' => 'websites/x/s.jpg']);
    $this->website->forceFill(['status' => WebsiteStatus::Closed, 'closed_at' => now()])->save();

    expect(fn () => app(ManageWebsiteSlides::class)->remove($mine, $this->account->owner))->toThrow(WebsiteRefused::class);
    expect($mine->fresh())->not->toBeNull();
});

it('lets platform staff manage a partner\'s slides, and refuses the admin routes to the partner', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $staff = testPlatformStaff(PlatformRole::SuperAdmin);

    $this->actingAs($staff)
        ->post(route('admin.websites.settings.slides.store', $this->website->public_id), ['image' => slideUpload(), 'title' => 'By staff'])
        ->assertRedirect(route('admin.websites.settings.edit', $this->website->public_id))
        ->assertSessionHasNoErrors();

    expect($this->website->slides()->sole()->title)->toBe('By staff');

    $this->actingAs($this->account->owner)
        ->post(route('admin.websites.settings.slides.store', $this->website->public_id), ['image' => slideUpload()])
        ->assertForbidden();

    expect($this->website->slides()->count())->toBe(1);
});

it('gives the storefront the shown slides in order, and tells it when they change', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    [$credential, $secret] = storefrontCredential($this->website, [CredentialScope::CatalogRead]);
    WebsiteWebhookEndpoint::query()->create(['website_id' => $this->website->id, 'url' => 'https://shop.example/webhooks/banij-api', 'secret' => 'secret-for-tests-123456', 'secret_hint' => '3456', 'is_active' => true]);

    storefrontCall($credential, $secret, 'site')->assertOk()->assertJsonPath('data.branding.slides', []);

    $first = addSlide($this, $this->website, ['title' => 'First', 'link_url' => '/category/eid']);
    $hidden = addSlide($this, $this->website, ['title' => 'Hidden']);
    $third = addSlide($this, $this->website, ['title' => 'Third']);
    $hidden->forceFill(['is_active' => false])->save();

    $this->actingAs($this->account->owner)
        ->post(route('websites.settings.slides.reorder', $this->website->public_id), ['slides' => [$third->public_id, $hidden->public_id, $first->public_id]])
        ->assertSessionHasNoErrors();

    $slides = storefrontCall($credential, $secret, 'site')->assertOk()->json('data.branding.slides');

    expect($slides)->toHaveCount(2)
        ->and(array_column($slides, 'title'))->toBe(['Third', 'First'])
        ->and($slides[1]['link_url'])->toBe('/category/eid')
        ->and($slides[1]['image_url'])->toContain('/storage/websites/')
        ->and(array_keys($slides[0]))->toBe(['image_url', 'link_url', 'title']);

    // Each add and the reorder told the storefront to read its site again.
    expect(DB::table('webhook_deliveries')->where('website_id', $this->website->id)->where('event_type', 'website.updated')->count())->toBeGreaterThanOrEqual(1);
});
