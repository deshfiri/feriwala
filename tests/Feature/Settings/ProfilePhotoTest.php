<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Storage\Models\StoredFile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A person's own profile photo, for partners and platform staff alike: set,
 * replaced, removed, refused when it is not a small image, and shown in the
 * shell through `auth.user.avatar`.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('public');
});

it('lets a partner set a photo that the shell then shows', function () {
    $partner = testBusinessAccount()->owner;

    $this->actingAs($partner)
        ->post(route('profile.photo.update'), ['photo' => UploadedFile::fake()->image('me.png', 200, 200)])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasNoErrors();

    $file = StoredFile::query()->findOrFail($partner->fresh()->avatar_stored_file_id);

    expect($file->path)->toStartWith('profile-photos/')
        ->and($file->mime_type)->toBe('image/png');
    Storage::disk('public')->assertExists($file->path);

    $this->actingAs($partner->fresh())
        ->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('auth.user.avatar', fn ($url) => is_string($url) && str_contains($url, $file->path)));
});

it('lets platform staff set one too', function () {
    $admin = testPlatformStaff(PlatformRole::Admin);

    $this->actingAs($admin)
        ->post(route('profile.photo.update'), ['photo' => UploadedFile::fake()->image('admin.jpg', 120, 120)])
        ->assertSessionHasNoErrors();

    expect($admin->fresh()->avatar_stored_file_id)->not->toBeNull();
});

it('removes the old file when the photo is replaced or removed', function () {
    $partner = testBusinessAccount()->owner;

    $this->actingAs($partner)->post(route('profile.photo.update'), ['photo' => UploadedFile::fake()->image('one.png', 50, 50)]);
    $first = StoredFile::query()->findOrFail($partner->fresh()->avatar_stored_file_id);

    $this->actingAs($partner)->post(route('profile.photo.update'), ['photo' => UploadedFile::fake()->image('two.png', 50, 50)]);
    $second = StoredFile::query()->findOrFail($partner->fresh()->avatar_stored_file_id);

    Storage::disk('public')->assertMissing($first->path);
    expect(StoredFile::query()->find($first->id))->toBeNull();

    $this->actingAs($partner)->delete(route('profile.photo.destroy'))->assertRedirect(route('profile.edit'));

    expect($partner->fresh()->avatar_stored_file_id)->toBeNull();
    Storage::disk('public')->assertMissing($second->path);

    $this->actingAs($partner->fresh())
        ->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('auth.user.avatar', null));
});

it('refuses anything but a small JPG, PNG or WebP image', function () {
    $partner = testBusinessAccount()->owner;

    $this->actingAs($partner)
        ->post(route('profile.photo.update'), ['photo' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])
        ->assertSessionHasErrors('photo');

    $this->actingAs($partner)
        ->post(route('profile.photo.update'), ['photo' => UploadedFile::fake()->image('huge.png')->size(3000)])
        ->assertSessionHasErrors('photo');

    expect($partner->fresh()->avatar_stored_file_id)->toBeNull();
});

it('needs a signed-in person', function () {
    $this->post(route('profile.photo.update'), ['photo' => UploadedFile::fake()->image('me.png')])->assertRedirect(route('login'));
});
