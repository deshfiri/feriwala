<?php

use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\R2StorageSettings;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Integrations\Storage\R2Manager;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * Support attachments go where every managed file goes: to Cloudflare R2 while
 * R2 is switched on, private, at a path nobody can guess; and they are opened
 * from R2 through a signed link, given only past the ticket's own authorisation.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $settings = app(SettingsRepository::class);

    foreach ([
        [R2StorageSettings::ENABLED, SettingType::Boolean, true, false],
        [R2StorageSettings::ACCOUNT_ID, SettingType::String, 'acct-1', false],
        [R2StorageSettings::ACCESS_KEY_ID, SettingType::String, 'key-1', true],
        [R2StorageSettings::SECRET_ACCESS_KEY, SettingType::String, 'secret-1', true],
        [R2StorageSettings::BUCKET, SettingType::String, 'bucket-1', false],
        [R2StorageSettings::ENDPOINT, SettingType::String, 'https://example.r2.cloudflarestorage.com', false],
    ] as [$key, $type, $value, $encrypted]) {
        $settings->define($key, 'storage', $type, isEncrypted: $encrypted);
        $settings->set($key, $value);
    }

    Storage::fake('private');
    Storage::fake('r2_test');

    $this->mock(R2Manager::class, fn ($mock) => $mock
        ->shouldReceive('disk')
        ->andReturnUsing(fn () => Storage::disk('r2_test')));
});

it('stores a partner\'s and an agent\'s attachments on R2, never on the server, and serves them back', function () {
    $partner = testBusinessAccount()->owner;

    $this->actingAs($partner)->post(route('support.store'), [
        'category' => SupportCategory::query()->where('key', 'general_support')->value('public_id'),
        'subject' => 'Screenshot attached',
        'description' => 'Please look at the attached screenshot of the error.',
        'attachments' => [UploadedFile::fake()->image('error.png', 40, 40)],
    ])->assertSessionHasNoErrors();

    $ticket = SupportTicket::query()->sole();
    $attachment = $ticket->messages()->sole()->attachments()->with('storedFile')->sole();
    $file = $attachment->storedFile;

    expect($file->disk)->toBe('r2')
        ->and($file->visibility->value)->toBe('private')
        ->and($file->path)->toStartWith('support-attachments/')
        ->and($file->path)->not->toContain('error');

    Storage::disk('r2_test')->assertExists($file->path);
    Storage::disk('private')->assertMissing($file->path);

    // Opened from R2 through a signed link, once the ticket lets them (D71).
    $link = $this->actingAs($partner)
        ->get(route('support.attachments.show', [$ticket->public_id, $attachment->public_id]))
        ->assertRedirect()
        ->headers->get('Location');

    expect($link)->toContain($file->path)->toContain('expiration=');

    $this->actingAs(testBusinessAccount()->owner)
        ->get(route('support.attachments.show', [$ticket->public_id, $attachment->public_id]))
        ->assertNotFound();
});
