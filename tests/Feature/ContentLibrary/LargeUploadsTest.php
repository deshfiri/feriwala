<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\DirectUploads;
use App\Domain\Storage\LargeUploads;
use App\Domain\Storage\Models\StoredFile;
use App\Domain\Storage\R2StorageSettings;
use App\Integrations\Storage\R2Manager;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/*
 * Large files of the Content Library, sent to Cloudflare R2 in parts (D92): what
 * is kept is what arrived whole, is of a kind that is taken, and is judged by its
 * own bytes.
 */

/** The bucket, and the parts it holds, in memory and a folder. */
class LargeUploadsFakeR2 extends R2Manager
{
    /** @var array<string, array{key: string, parts: array<int, string>}> */
    public array $sendings = [];

    /** @var list<array{number: int, bytes: int}> */
    public array $asked = [];

    public function disk(array $credentials): Filesystem
    {
        return Storage::disk('r2_test');
    }

    public function beginParts(array $credentials, string $key, string $type): string
    {
        $this->sendings[$id = 'sending-'.count($this->sendings)] = ['key' => $key, 'parts' => []];

        return $id;
    }

    public function partAddress(array $credentials, string $key, string $sending, int $number, int $bytes, DateTimeInterface $until): string
    {
        $this->asked[] = ['number' => $number, 'bytes' => $bytes];

        return "https://r2.test/{$sending}/{$number}";
    }

    public function partsThere(array $credentials, string $key, string $sending): array
    {
        return array_map(fn (string $part) => ['version' => md5($part), 'bytes' => strlen($part)], $this->sendings[$sending]['parts'] ?? throw new RuntimeException('NoSuchUpload'));
    }

    public function joinParts(array $credentials, string $key, string $sending, array $parts): string
    {
        $whole = implode('', $this->sendings[$sending]['parts']);
        unset($this->sendings[$sending]);
        Storage::disk('r2_test')->put($key, $whole);

        return md5($whole);
    }

    public function firstBytes(array $credentials, string $key, int $bytes): string
    {
        return substr((string) Storage::disk('r2_test')->get($key), 0, $bytes);
    }

    public function copyVersion(array $credentials, string $from, string $version, string $to, string $type): bool
    {
        return md5((string) Storage::disk('r2_test')->get($from)) === $version && Storage::disk('r2_test')->copy($from, $to);
    }

    public function dropParts(array $credentials, string $key, string $sending): void
    {
        unset($this->sendings[$sending]);
    }

    public function partsLeft(array $credentials, string $folder, DateTimeInterface $before): array
    {
        return array_values(array_map(fn (string $id) => ['key' => $this->sendings[$id]['key'], 'sending' => $id], array_keys($this->sendings)));
    }
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('r2_test');
    config(['content_library.parts.megabytes' => 1]);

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

    app()->instance(R2Manager::class, $this->r2 = new LargeUploadsFakeR2);
    $settings->define(DirectUploads::SETTING, 'storage', SettingType::Json);
    $settings->set(DirectUploads::SETTING, ['for' => app(DirectUploads::class)->subject(), 'ok' => true, 'sized' => true, 'reason' => null, 'checked_at' => now()->toIso8601String()]);

    // An MP4 of a little over two parts, by its first bytes.
    $this->video = "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41".str_repeat('v', 2200000 - 32);
    $this->actingAs(testPlatformStaff(PlatformRole::ContentManager))->withSession(['_token' => 'this-page']);
});

function largeBegin(string $name = 'film.mp4', ?int $size = null, array $more = []): array
{
    return test()->postJson(route('admin.content-library.uploads.large.begin'), ['name' => $name, 'type' => 'video/mp4', 'size' => $size ?? strlen(test()->video), ...$more])->json();
}

/** The browser's part of it: these bytes, cut as they were agreed. */
function largeSend(string $bytes, ?int $only = null): void
{
    $id = array_key_last(test()->r2->sendings);

    foreach (str_split($bytes, 1024 * 1024) as $index => $part) {
        if ($only === null || $only === $index + 1) {
            test()->r2->sendings[$id]['parts'][$index + 1] = $part;
        }
    }
}

it('keeps a large file that arrived whole, without its bytes passing here', function () {
    $begun = largeBegin();
    expect($begun)->toMatchArray(['parts' => 3, 'there' => []]);

    $this->postJson(route('admin.content-library.uploads.large.parts'), ['ticket' => $begun['ticket'], 'numbers' => [1, 3]])
        ->assertOk()->assertJsonPath('addresses.3', 'https://r2.test/sending-0/3');
    expect($this->r2->asked)->toBe([['number' => 1, 'bytes' => 1024 * 1024], ['number' => 3, 'bytes' => 2200000 - 2 * 1024 * 1024]]);

    largeSend($this->video);
    $kept = $this->postJson(route('admin.content-library.uploads.large.finish'), ['ticket' => $begun['ticket'], 'name' => 'film.mp4'])->assertCreated()->json();

    $file = StoredFile::query()->where('public_id', $kept['id'])->sole();
    expect($file->purpose)->toBe(ContentFiles::PURPOSE)->and($file->mime_type)->toBe('video/mp4')->and($file->disk)->toBe('r2')
        ->and($file->size_bytes)->toBe(strlen($this->video))
        ->and(Storage::disk('r2_test')->get($file->path) === $this->video)->toBeTrue()
        // The copy that waited is gone.
        ->and(Storage::disk('r2_test')->allFiles(DirectUploads::folder()))->toBe([]);
});

it('goes on from the parts that arrived', function () {
    $begun = largeBegin();
    largeSend($this->video, 2);

    expect(largeBegin(more: ['ticket' => $begun['ticket']])['there'])->toBe([2]);
});

it('refuses a file with a part missing, one of another kind, and one that is too large', function () {
    $begun = largeBegin();
    largeSend($this->video, 1);
    $this->postJson(route('admin.content-library.uploads.large.finish'), ['ticket' => $begun['ticket'], 'name' => 'film.mp4'])->assertUnprocessable();

    $script = '<?php echo 1; ?>'.str_repeat("\n", strlen($this->video) - 16);
    $begun = largeBegin();
    largeSend($script);
    $this->postJson(route('admin.content-library.uploads.large.finish'), ['ticket' => $begun['ticket'], 'name' => 'film.mp4'])->assertUnprocessable();

    $this->postJson(route('admin.content-library.uploads.large.begin'), ['name' => 'film.mp4', 'type' => 'video/mp4', 'size' => ContentFiles::maxBytes() + 1])->assertUnprocessable();
    $this->postJson(route('admin.content-library.uploads.large.begin'), ['name' => 'page.html', 'type' => 'text/html', 'size' => 100])->assertUnprocessable();

    expect(StoredFile::query()->count())->toBe(0);
});

it('takes a ticket only from the sign-in it was given to, and none made up', function () {
    $begun = largeBegin();

    foreach (['made-up', substr($begun['ticket'], 0, -4).'AAAA'] as $ticket) {
        $this->postJson(route('admin.content-library.uploads.large.parts'), ['ticket' => $ticket, 'numbers' => [1]])->assertUnprocessable();
    }

    $this->withSession(['_token' => 'another-page'])
        ->postJson(route('admin.content-library.uploads.large.parts'), ['ticket' => $begun['ticket'], 'numbers' => [1]])->assertUnprocessable();
});

it('drops what was called off or never finished, and says when parts cannot be used', function () {
    $begun = largeBegin();
    $this->postJson(route('admin.content-library.uploads.large.abandon'), ['ticket' => $begun['ticket']])->assertOk();
    expect($this->r2->sendings)->toBe([]);

    largeBegin();
    expect(app(LargeUploads::class)->sweep())->toBe(1)->and($this->r2->sendings)->toBe([]);

    app(SettingsRepository::class)->set(R2StorageSettings::ENABLED, false);
    expect(largeBegin())->toBe(['parts' => false]);
});
