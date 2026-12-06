<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountRole;
use App\Domain\Storage\Models\StoredFile;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A business's logo: set and removed by whoever may change the business (the
 * owner by default), shown to everyone working in it, refused to anyone else.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('public');
});

it('lets the owner set a logo that everyone in the business then sees', function () {
    $account = testBusinessAccount();
    $manager = User::factory()->staffOf($account, AccountRole::Manager)->create();

    $this->actingAs($account->owner)
        ->post(route('profile.business-logo.update'), ['logo' => UploadedFile::fake()->image('logo.png', 120, 120)])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasNoErrors();

    $file = StoredFile::query()->findOrFail($account->fresh()->logo_stored_file_id);
    Storage::disk('public')->assertExists($file->path);

    $this->actingAs($manager)
        ->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('account.logoUrl', fn ($url) => is_string($url) && str_contains($url, $file->path))
            ->where('account.editsBusiness', false));
});

it('removes the logo, and its file', function () {
    $account = testBusinessAccount();

    $this->actingAs($account->owner)->post(route('profile.business-logo.update'), ['logo' => UploadedFile::fake()->image('logo.png', 60, 60)]);
    $file = StoredFile::query()->findOrFail($account->fresh()->logo_stored_file_id);

    $this->actingAs($account->owner)->delete(route('profile.business-logo.destroy'))->assertRedirect(route('profile.edit'));

    expect($account->fresh()->logo_stored_file_id)->toBeNull();
    Storage::disk('public')->assertMissing($file->path);
});

it('refuses members who may not change the business, and platform staff', function () {
    $account = testBusinessAccount();
    $manager = User::factory()->staffOf($account, AccountRole::Manager)->create();

    $this->actingAs($manager)
        ->post(route('profile.business-logo.update'), ['logo' => UploadedFile::fake()->image('logo.png')])
        ->assertForbidden();
    $this->actingAs(testPlatformStaff(PlatformRole::Admin))
        ->post(route('profile.business-logo.update'), ['logo' => UploadedFile::fake()->image('logo.png')])
        ->assertForbidden();

    expect($account->fresh()->logo_stored_file_id)->toBeNull();
});

it('refuses a file that is not a small image', function () {
    $account = testBusinessAccount();

    $this->actingAs($account->owner)
        ->post(route('profile.business-logo.update'), ['logo' => UploadedFile::fake()->create('logo.svg', 5, 'image/svg+xml')])
        ->assertSessionHasErrors('logo');
});
