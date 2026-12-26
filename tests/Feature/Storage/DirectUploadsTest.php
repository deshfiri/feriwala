<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\Actions\CheckDirectUploads;
use App\Domain\Storage\DirectUploads;
use App\Domain\Storage\Exceptions\DirectUploadRefused;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\Models\StoredFile;
use App\Domain\Storage\R2StorageSettings;
use App\Domain\Storage\UploadLimit;
use App\Domain\Supplier\Enums\ListingStatus;
use App\Domain\Supplier\Enums\LotStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierListingMedia;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketAttachment;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ReceiveDirectUploads;
use App\Integrations\Storage\R2Manager;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Finder\Finder;

/*
 * Files go from the browser straight to Cloudflare R2 and are kept nowhere else
 * (D73; Project Owner, 2026-12-16: "never upload anything, image, videos or
 * anything, to the server; everything will be directly uploaded to the
 * Cloudflare R2").
 *
 * The bucket has a public address that serves any file whose name is known, so
 * what may wait in it, and whose name is ever shown, matters as much as where the
 * bytes go.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    foreach (['private', 'public', 'kyc', 'supplier-media', 'local', 'r2_test'] as $disk) {
        Storage::fake($disk);
    }

    // Another run on this machine may be reading files back at the same time.
    $this->temporary = directUploadsTemporary();
});

/** @return list<string> */
function directUploadsTemporary(): array
{
    return (array) glob(sys_get_temp_dir().'/banij-r2-*');
}

/** A folder on this machine in the bucket's place. */
class DirectUploadsFakeR2 extends R2Manager
{
    /** @var list<array{key: string, type: string, bytes: int|null}> */
    public array $addresses = [];

    public bool $mayAddRule = false;

    public int $ruleAsked = 0;

    public function disk(array $credentials): Filesystem
    {
        return Storage::disk('r2_test');
    }

    public function uploadAddress(array $credentials, string $key, string $type, ?int $bytes, DateTimeInterface $until): array
    {
        $this->addresses[] = ['key' => $key, 'type' => $type, 'bytes' => $bytes];

        return ['url' => 'https://r2.test/'.$key, 'headers' => ['Content-Type' => $type, 'Content-Disposition' => 'attachment']];
    }

    public function allowUploadsFrom(array $credentials, string $origin): bool
    {
        $this->ruleAsked++;

        return $this->mayAddRule;
    }
}

/** R2 switched on; `browsersMay` as if its check had said yes. */
function directUploadsR2(bool $browsersMay = true): DirectUploadsFakeR2
{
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

    app()->instance(R2Manager::class, $r2 = new DirectUploadsFakeR2);

    if ($browsersMay) {
        $settings->define(DirectUploads::SETTING, 'storage', SettingType::Json);
        $settings->set(DirectUploads::SETTING, ['for' => app(DirectUploads::class)->subject(), 'ok' => true, 'sized' => true, 'reason' => null, 'checked_at' => now()->toIso8601String()]);
    }

    return $r2;
}

/** What the browser does: puts the file in the bucket, and holds its receipt. */
function directUploadSent(string $name, string $bytes, string $type = 'image/png', ?int $size = null, string $token = 'this-page'): string
{
    $receipt = app(DirectUploads::class)->accept($name, $type, $size ?? strlen($bytes), hash('sha256', 'direct-uploads|'.$token))['receipt'];
    Storage::disk('r2_test')->put((string) (app(DirectUploads::class)->describe($receipt)['key'] ?? ''), $bytes);

    return $receipt;
}

function directUploadPhoto(): string
{
    // Held on to while it is read: the picture goes when the object does.
    $picture = UploadedFile::fake()->image('error.png', 40, 40);

    return (string) file_get_contents($picture->getRealPath());
}

/** Sends a ticket from the page the receipts were given to. */
function directUploadTicket(mixed $attachments, array $overrides = []): TestResponse
{
    return test()->withSession(['_token' => 'this-page'])->post(route('support.store'), [
        'category' => SupportCategory::query()->where('key', 'general_support')->value('public_id'),
        'subject' => 'Screenshot attached',
        'description' => 'Please look at the attached screenshot of the error.',
        'attachments' => $attachments,
        ...$overrides,
    ]);
}

/** What is left waiting in the bucket. @return list<string> */
function directUploadsWaiting(): array
{
    return Storage::disk('r2_test')->allFiles(DirectUploads::folder());
}

/** Files left on this server, in any place it has for them. */
function directUploadsOnThisServer(): int
{
    return array_sum(array_map(fn (string $disk) => count(Storage::disk($disk)->allFiles()), ['private', 'public', 'kyc', 'supplier-media', 'local']))
        + count(array_diff(directUploadsTemporary(), test()->temporary));
}

describe('an address to send a file to', function () {
    it('is given for each file of a form that takes them, signed for that file alone', function () {
        $r2 = directUploadsR2();

        $answer = $this->actingAs(testBusinessAccount()->owner)->postJson(route('uploads.store'), [
            'for' => route('support.store'),
            'method' => 'POST',
            'files' => [
                ['name' => 'error.png', 'type' => 'image/png', 'size' => 5000],
                ['name' => 'clip.mp4', 'type' => 'video/mp4', 'size' => 20_000_000],
            ],
        ])->assertOk()->assertJsonPath('direct', true)->assertJsonCount(2, 'uploads')->json('uploads');

        expect($answer[0]['url'])->not->toBe($answer[1]['url'])
            ->and($answer[0]['headers'])->toBe(['Content-Type' => 'image/png', 'Content-Disposition' => 'attachment'])
            ->and($answer[0]['receipt'])->toStartWith(DirectUploads::PREFIX)
            // Sealed: nothing in it can be read or changed.
            ->and($answer[0]['receipt'])->not->toContain('error.png')
            ->and(array_column($r2->addresses, 'type'))->toBe(['image/png', 'video/mp4'])
            ->and(array_column($r2->addresses, 'bytes'))->toBe([5000, 20_000_000]);
    });

    it('is not given where files go another way', function (string $for, array $file = [], int $count = 1) {
        directUploadsR2();

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))->postJson(route('uploads.store'), [
            'for' => $for,
            'method' => 'POST',
            'files' => array_fill(0, $count, ['name' => 'a.png', 'type' => 'image/png', 'size' => 5000, ...$file]),
        ])->assertOk()->assertExactJson(['direct' => false]);
    })->with([
        // Encrypted by Banij before they are kept, so they come to it first.
        'a partner\'s identity document' => ['/kyc/documents'],
        'a vendor\'s identity document' => ['/vendor/kyc/documents'],
        'proof of a contact' => ['/admin/accounts/1/verify-contact'],
        'a form with no files' => ['/support/01ABC/close'],
        'a page that does not exist' => ['/no/such/page'],
        'another site' => ['https://example.com/anything'],
    ]);

    it('sends a file the form would refuse nowhere: the form itself says why', function (string $words, array $files, string $for = 'support.store') {
        $r2 = directUploadsR2();
        $this->actingAs($for === 'support.store' ? testBusinessAccount()->owner : testPlatformStaff(PlatformRole::SuperAdmin));

        $answer = $this->postJson(route('uploads.store'), [
            'for' => route($for), 'method' => 'POST',
            'files' => array_map(fn (array $file) => ['name' => 'a.png', 'type' => 'image/png', 'size' => 5000, ...$file], $files),
        ])->assertOk()->assertJsonPath('direct', false)->assertJsonMissingPath('uploads')->assertJsonCount(count($files), 'refused');

        expect($r2->addresses)->toBe([]);

        if ($for === 'support.store') {
            // The browser puts that in the files' place, and nothing else travels.
            directUploadTicket($answer->json('refused'))->assertSessionHasErrors(['attachments' => $words]);
            expect(SupportTicket::query()->count())->toBe(0);
        }
    })->with([
        'too large' => [fn () => trans_choice('uploads.too_large', 25, ['most' => 25]), [[], ['size' => 40 * 1024 * 1024]]],
        'too many' => [fn () => trans_choice('uploads.too_many', 5, ['most' => 5]), array_fill(0, 6, [])],
        'too much together' => [fn () => '', array_fill(0, 7, ['name' => 'a.mp4', 'type' => 'video/mp4', 'size' => 49 * 1024 * 1024]), 'admin.catalog.products.store'],
        // The bucket's public address would show these to anybody as Banij's own.
        'a web page' => [fn () => __('uploads.wrong_type'), [['name' => 'a.html', 'type' => 'text/html']]],
        'a drawing that can hold a script' => [fn () => __('uploads.wrong_type'), [['name' => 'a.svg', 'type' => 'image/svg+xml']]],
        'a program' => [fn () => __('uploads.wrong_type'), [['name' => 'a.exe', 'type' => 'application/x-msdownload']]],
        // Only a form for staff takes these.
        'a document that can hold a program' => [fn () => __('uploads.wrong_type'), [['name' => 'a.xls', 'type' => 'application/vnd.ms-excel']]],
    ]);

    it('knows a file by its ending where the browser has no good word for it', function (string $name, string $said, ?string $type, bool $staff = false) {
        expect(DirectUploads::typeOf($name, $said, $staff))->toBe($type);
    })->with([
        'a phone\'s own word' => ['photo.jpg', 'image/jpg', 'image/jpeg'],
        'that word without an ending' => ['photo', 'image/pjpeg', 'image/jpeg'],
        'no word at all' => ['Clip.MP4', '', 'video/mp4'],
        'an iPhone video' => ['clip.mov', '', 'video/quicktime'],
        'what it says, over its ending' => ['photo.mp4', 'image/png', 'image/png'],
        'nothing to go by' => ['file', '', null],
        'a document, for staff' => ['prices.xls', 'application/vnd.ms-excel', 'application/vnd.ms-excel', true],
        'a document, for anybody else' => ['prices.xls', 'application/vnd.ms-excel', null],
    ]);

    it('takes a library video in one piece up to a gigabyte, a larger one goes in parts', function () {
        directUploadsR2();

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))->postJson(route('uploads.store'), [
            'for' => route('admin.content-library.uploads.store'), 'method' => 'POST',
            'files' => [['name' => 'clip.mp4', 'type' => 'video/mp4', 'size' => ContentFiles::onePieceMegabytes() * 1024 * 1024]],
        ])->assertJsonPath('direct', true);
    });

    it('is given for a form that says in its address that it changes something', function () {
        directUploadsR2();

        // As the pages send it: a browser cannot send a file with PATCH.
        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))->postJson(route('uploads.store'), [
            'for' => route('admin.catalog.brands.update', ['brand' => 'any', '_method' => 'PATCH']),
            'method' => 'POST',
            'files' => [['name' => 'logo.png', 'type' => 'image/png', 'size' => 5000]],
        ])->assertJsonPath('direct', true);
    });

    it('is not given until the bucket was seen to take files from browsers, nor with R2 off', function () {
        $ask = fn () => $this->actingAs(testBusinessAccount()->owner)->postJson(route('uploads.store'), [
            'for' => route('support.store'), 'method' => 'POST', 'files' => [['name' => 'a.png', 'type' => 'image/png', 'size' => 10]],
        ])->assertOk()->assertExactJson(['direct' => false]);

        $ask();
        directUploadsR2(browsersMay: false);
        $ask();
    });

    it('is given in a person\'s own panel, not for a form in somebody else\'s', function () {
        directUploadsR2();
        $ask = fn (string $for) => $this->postJson(route('uploads.store'), ['for' => $for, 'method' => 'POST', 'files' => [['name' => 'a.png', 'type' => 'image/png', 'size' => 10]]])->assertOk()->json('direct');

        $this->actingAs(testBusinessAccount()->owner);
        expect($ask('/support'))->toBeTrue()
            ->and($ask('/admin/content-library/uploads'))->toBeFalse()
            ->and($ask('/vendor/listings/01ABC/media'))->toBeFalse();

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin));
        expect($ask('/admin/content-library/uploads'))->toBeTrue();

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $vendor = Supplier::factory()->create();
        $this->actingAs($vendor, 'supplier');
        expect($ask('/support'))->toBeFalse()
            // Only while the vendor may trade.
            ->and($ask('/vendor/listings/01ABC/media'))->toBe($vendor->isOperational());
    });

    it('is for signed-in people only', function () {
        directUploadsR2();

        $this->postJson(route('uploads.store'), ['for' => route('support.store'), 'method' => 'POST', 'files' => [['name' => 'a.png', 'type' => 'image/png', 'size' => 10]]])
            ->assertUnauthorized();
    });

    it('is never offered on a form whose files Banij encrypts first', function () {
        $taking = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteDefinition $route) => collect($route->gatherMiddleware())->contains(fn ($name) => is_string($name) && str_starts_with($name, ReceiveDirectUploads::ALIAS)));

        expect($taking->count())->toBeGreaterThan(20)
            ->and($taking->map->getName()->filter(fn (?string $name) => preg_match('/kyc|contact|verif/', (string) $name) === 1)->all())->toBe([]);

        // Each says how large, how many, and in which fields.
        foreach ($taking as $route) {
            $words = collect($route->gatherMiddleware())->first(fn ($name) => is_string($name) && str_starts_with($name, ReceiveDirectUploads::ALIAS));

            expect($words)->toMatch('/^direct-uploads:\d+,\d+(,[a-z]+)+$/');
        }
    });

    it('does not use up a person\'s other limits', function () {
        directUploadsR2();
        $this->actingAs(testBusinessAccount()->owner);

        foreach (range(1, 12) as $ignored) {
            $this->postJson(route('uploads.store'), ['for' => route('support.store'), 'method' => 'POST', 'files' => [['name' => 'a.png', 'type' => 'image/png', 'size' => 10]]])->assertOk();
        }

        // Ten tickets a minute, whatever was asked for before.
        directUploadTicket([])->assertSessionHasNoErrors()->assertRedirect();
    });
});

describe('a form that carries receipts', function () {
    beforeEach(function () {
        $this->r2 = directUploadsR2();
        $this->partner = testBusinessAccount()->owner;
        $this->actingAs($this->partner);
    });

    it('keeps the file in R2 with its own name, type and size, and nothing on the server', function () {
        $photo = directUploadPhoto();

        directUploadTicket([directUploadSent('my error.png', $photo), directUploadSent('second.png', $photo)])->assertSessionHasNoErrors();

        $attachments = SupportTicket::query()->sole()->messages()->sole()->attachments()->with('storedFile')->get();

        expect($attachments)->toHaveCount(2)
            ->and($attachments[0]->display_name)->toBe('my error.png')
            ->and($attachments[0]->storedFile->disk)->toBe('r2')
            ->and($attachments[0]->storedFile->mime_type)->toBe('image/png')
            ->and($attachments[0]->storedFile->size_bytes)->toBe(strlen($photo))
            ->and($attachments[0]->storedFile->checksum)->toBe(hash('sha256', $photo))
            ->and(Storage::disk('r2_test')->get($attachments[1]->storedFile->path))->toBe($photo)
            // Moved to a place of its own: nothing is left waiting, or here.
            ->and(directUploadsWaiting())->toBe([])
            ->and(directUploadsOnThisServer())->toBe(0);
    });

    it('opens the file through Banij, and never shows where it is kept', function () {
        directUploadTicket([directUploadSent('error.png', directUploadPhoto())])->assertSessionHasNoErrors();
        $attachment = SupportTicketAttachment::query()->with('storedFile')->sole();

        // The bucket's public address would open it to anybody who knew its name.
        $this->get(route('support.attachments.show', [SupportTicket::query()->sole()->public_id, $attachment->public_id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeaderMissing('Location');
    });

    it('judges a file by its own bytes, whatever the browser called it', function () {
        directUploadTicket([directUploadSent('photo.png', '<?php echo "hello";', 'image/png')])->assertSessionHasErrors('attachments');

        expect(SupportTicket::query()->count())->toBe(0)->and(StoredFile::query()->count())->toBe(0);
    });

    it('lets a corrected form name the same file again, and a taken one never', function () {
        $receipt = directUploadSent('error.png', directUploadPhoto());

        directUploadTicket([$receipt], ['subject' => ''])->assertSessionHasErrors('subject');
        expect(directUploadsWaiting())->toHaveCount(1);

        $this->flushSession();
        directUploadTicket([$receipt])->assertSessionHasNoErrors();
        expect(SupportTicketAttachment::query()->count())->toBe(1)->and(directUploadsWaiting())->toBe([]);

        $this->flushSession();
        directUploadTicket([$receipt])->assertSessionHasErrors(['attachments.0', 'attachments', 'uploads']);
        expect(SupportTicket::query()->count())->toBe(1);
    });

    it('fetches one file only so many times', function () {
        $receipt = directUploadSent('error.png', directUploadPhoto());

        foreach (range(1, (int) config('uploads.direct.claims')) as $ignored) {
            directUploadTicket([$receipt], ['subject' => ''])->assertSessionHasErrors('subject');
            $this->flushSession();
            RateLimiter::clear(sha1((string) $this->partner->id));
        }

        directUploadTicket([$receipt])->assertSessionHasErrors('attachments.0');
    });

    it('takes nothing on a receipt that is not good', function (Closure $receipt, ?Closure $words = null) {
        directUploadTicket([$receipt()])->assertSessionHasErrors(['attachments.0' => $words === null ? __('uploads.not_received') : $words()]);

        expect(SupportTicket::query()->count())->toBe(0)->and(directUploadsOnThisServer())->toBe(0);
    })->with([
        'given to somebody else' => [fn () => directUploadSent('a.png', directUploadPhoto(), token: 'another-page')],
        'made up' => [fn () => DirectUploads::PREFIX.'eyJpdiI6Im5vIn0='],
        'for a file that never arrived' => [function () {
            $receipt = directUploadSent('a.png', directUploadPhoto());
            Storage::disk('r2_test')->delete(app(DirectUploads::class)->describe($receipt)['key']);

            return $receipt;
        }],
        'for a file larger than it said' => [fn () => directUploadSent('a.png', directUploadPhoto(), size: 10)],
        'for a file smaller than it said' => [fn () => directUploadSent('a.png', directUploadPhoto(), size: 900_000)],
        // Given on a form that takes 1 GB, and carried to one that takes 25 MB.
        'for a file larger than this form takes' => [fn () => directUploadSent('a.png', directUploadPhoto(), size: 26 * 1024 * 1024), fn () => trans_choice('uploads.too_large', 25, ['most' => 25])],
        'that waited too long' => [function () {
            $receipt = directUploadSent('a.png', directUploadPhoto());
            test()->travel(config('uploads.direct.claim_hours') + 1)->hours();

            return $receipt;
        }],
    ]);

    it('never reads another place in the bucket', function () {
        Storage::disk('r2_test')->put('kyc/1/secret', 'somebody\'s passport');
        $receipt = DirectUploads::PREFIX.encrypt((string) json_encode(['key' => 'kyc/1/secret', 'name' => 'a.png', 'type' => 'image/png', 'size' => 19, 'session' => 's', 'until' => now()->addHour()->getTimestamp()]), serialize: false);

        app(DirectUploads::class)->receive($receipt, 's');
    })->throws(DirectUploadRefused::class);

    it('refuses one file named twice, and more than the form takes, before fetching any of it', function (Closure $receipts) {
        Storage::disk('r2_test');
        $receipts = $receipts();

        // Nothing can be fetched now, and nothing is asked for.
        $this->mock(R2Manager::class, fn ($mock) => $mock->shouldReceive('disk')->never());

        directUploadTicket($receipts)->assertSessionHasErrors('attachments');
        expect(directUploadsOnThisServer())->toBe(0);
    })->with([
        'twice' => [fn () => array_fill(0, 2, directUploadSent('a.png', directUploadPhoto()))],
        'too many' => [fn () => array_map(fn (int $n) => directUploadSent("$n.png", directUploadPhoto()), range(1, 6))],
    ]);

    it('looks at the form\'s own fields only, and only at a plain list', function () {
        $receipt = directUploadSent('a.png', directUploadPhoto());

        // PHP's own words for a file, each naming one: once left forty files here.
        directUploadTicket(array_fill_keys(['error', 'name', 'size', 'tmp_name', 'type'], $receipt), ['x' => array_fill(0, 40, $receipt), 'subject' => $receipt])
            ->assertSessionHasErrors();

        expect(directUploadsOnThisServer())->toBe(0)->and(SupportTicket::query()->count())->toBe(0);
    });

    it('fetches nothing for somebody who has no business there', function () {
        $receipt = directUploadSent('a.png', directUploadPhoto());
        $this->mock(R2Manager::class, fn ($mock) => $mock->shouldReceive('disk')->never());

        $this->withSession(['_token' => 'this-page'])
            ->post(route('admin.content-library.uploads.store'), ['kind' => 'image', 'file' => $receipt])
            ->assertForbidden();
    });

    it('keeps the file that was checked, not one put in its place since', function () {
        $photo = directUploadPhoto();
        $receipt = directUploadSent('a.png', $photo);
        $file = app(DirectUploads::class)->receive($receipt, hash('sha256', 'direct-uploads|this-page'));

        Storage::disk('r2_test')->put($file->key, '<html>something else entirely</html>');
        app(ManagedStorage::class)->keep($file, 'support-attachments/kept.png', 'private');
        unlink($file->getPathname());

        expect(Storage::disk('r2_test')->get('support-attachments/kept.png'))->toBe($photo);
    });

    it('tidies up after itself even when the form fails badly', function () {
        Route::post('direct-uploads-fails', function () {
            throw new RuntimeException('Something broke.');
        })->middleware(['web', 'direct-uploads:5,2,files']);

        $this->withSession(['_token' => 'this-page'])
            ->post('direct-uploads-fails', ['files' => [directUploadSent('a.png', directUploadPhoto()), directUploadSent('b.png', directUploadPhoto())]])
            ->assertServerError();

        expect(directUploadsOnThisServer())->toBe(0);
    });

    it('makes a photo over 2 MB smaller, as a posted one is', function () {
        $noise = imagecreatetruecolor(1900, 1400);

        for ($x = 0; $x < 1900; $x += 2) {
            for ($y = 0; $y < 1400; $y += 2) {
                imagefilledrectangle($noise, $x, $y, $x + 1, $y + 1, random_int(0, 0xFFFFFF));
            }
        }

        ob_start();
        imagejpeg($noise, null, 100);
        $photo = (string) ob_get_clean();
        expect(strlen($photo))->toBeGreaterThan(2 * 1024 * 1024);

        directUploadTicket([directUploadSent('big.jpg', $photo, 'image/jpeg')])->assertSessionHasNoErrors();

        expect(StoredFile::query()->sole()->size_bytes)->toBeLessThanOrEqual(2 * 1024 * 1024)
            ->and(directUploadsWaiting())->toBe([])
            ->and(directUploadsOnThisServer())->toBe(0);
    });

    it('works on a product\'s photos too, which are public', function () {
        $product = websiteTestProduct();

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))->withSession(['_token' => 'this-page'])
            ->post(route('admin.catalog.products.media.store', $product), ['files' => [directUploadSent('front.png', directUploadPhoto()), directUploadSent('back.png', directUploadPhoto())]])
            ->assertSessionHasNoErrors();

        $media = ProductMedia::query()->where('product_id', $product->id)->get();

        expect($media)->toHaveCount(2)
            ->and($media->pluck('disk')->unique()->all())->toBe(['r2'])
            ->and($media[0]->width)->toBe(40)
            ->and(directUploadsOnThisServer())->toBe(0);
    });

    it('lets the form refuse an empty file chosen beside a good one', function () {
        // The browser sends no empty file to R2, so it is posted with the form.
        $empty = (string) tempnam(sys_get_temp_dir(), 'empty-');

        directUploadTicket([directUploadSent('a.png', directUploadPhoto()), new UploadedFile($empty, 'invoice.pdf', 'application/pdf', test: true)])
            ->assertSessionHasErrors('attachments');

        expect(SupportTicket::query()->count())->toBe(0);
        unlink($empty);
    });

    it('holds a file that never came through PHP to the form\'s limit, not to PHP\'s', function () {
        $file = app(DirectUploads::class)->receive(directUploadSent('a.png', directUploadPhoto()), hash('sha256', 'direct-uploads|this-page'));

        expect(UploadLimit::for(PHP_INT_MAX, $file))->toBe(PHP_INT_MAX)
            ->and(UploadLimit::for(PHP_INT_MAX))->toBe(UploadLimit::throughServer())
            ->and(UploadLimit::shown(50 * 1024 * 1024))->toBe(50 * 1024 * 1024)
            ->and(ProductMediaStore::maxBytesFor('video', $file))->toBe(ProductMediaStore::VIDEO_MAX_BYTES);

        unlink($file->getPathname());
    });

    it('says it once to whoever asked for data', function () {
        $this->withSession(['_token' => 'this-page'])
            ->postJson(route('cases.evidence.store'), ['order' => 'x', 'file' => DirectUploads::PREFIX.'not one of ours'])
            ->assertUnprocessable()
            ->assertExactJson(['message' => __('uploads.not_received'), 'errors' => ['file' => [__('uploads.not_received')]]]);
    });

    it('leaves a form without receipts exactly as it was', function () {
        directUploadTicket([UploadedFile::fake()->image('posted.png', 40, 40)])->assertSessionHasNoErrors();

        expect(StoredFile::query()->sole()->disk)->toBe('r2')->and(directUploadsOnThisServer())->toBe(0);
    });

    it('gives every request of a page the same session, so photos sent together all arrive', function () {
        $page = fn () => tap(request(), fn ($request) => $request->setLaravelSession(app('session.store')));
        app('session.store')->put('_token', 'this-page');

        // None of them makes one up: the last to be saved would be the only one to count.
        expect(ReceiveDirectUploads::sessionOf($page()))->toBe(ReceiveDirectUploads::sessionOf($page()))
            ->and(array_keys(app('session.store')->all()))->toBe(['_token']);
    });
});

describe('the server keeps no file', function () {
    beforeEach(fn () => config()->set('uploads.r2_only', true));

    it('refuses an upload while R2 is off, in words, and leaves the form as it was filled in', function () {
        $this->actingAs(testBusinessAccount()->owner);

        config()->set('app.debug', false);

        // The error pop-up's own answer: not a success, which would empty the form.
        $this->withHeaders([
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        ]);

        directUploadTicket([UploadedFile::fake()->image('error.png', 40, 40)])
            ->assertStatus(422)
            ->assertJsonPath('banijError.kind', 'refused')
            ->assertJsonPath('banijError.reason', __('uploads.not_ready'));

        // Not the file, and not half a ticket either.
        expect(SupportTicket::query()->count())->toBe(0)
            ->and(StoredFile::query()->count())->toBe(0)
            ->and(directUploadsOnThisServer())->toBe(0);
    });

    it('refuses before anything is saved, so "nothing was saved" is true', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->post(route('admin.catalog.products.store'), ['name' => 'Cotton panjabi', 'media' => [UploadedFile::fake()->image('a.png', 40, 40)]]);

        expect(Product::query()->count())->toBe(0);
    });

    it('tells an app the same, as data', function () {
        Route::post('api/uploads-not-ready', fn (ManagedStorage $storage) => $storage->keep('x', 'a/b.txt', 'private'));

        $this->postJson('api/uploads-not-ready')->assertStatus(503)->assertJsonPath('message', __('uploads.not_ready'));
    });

    it('is set that way on the live site, and only there', function () {
        config()->set('uploads', require config_path('uploads.php'));
        expect(config('uploads.r2_only'))->toBeFalse();

        $was = $_ENV['APP_ENV'] ?? null;
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'production';

        try {
            expect((require config_path('uploads.php'))['r2_only'])->toBeTrue();
        } finally {
            $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = $was;
        }
    });

    it('has one place that keeps files, and every store goes through it', function () {
        $writes = [];

        foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
            // A disk written to directly, by whichever way it was asked for.
            if (preg_match('/(disk\w*\([^;]*\)|\$(disk|r2|r2Disk|bucket|local))->(put|putFile|putFileAs|writeStream|prepend|append)\(/', $file->getContents()) === 1) {
                $writes[] = $file->getRelativePathname();
            }
        }

        sort($writes);

        expect($writes)->toBe([
            // Reports an operator asked for, kept for them to read: the old-to-new business ID list (D102) among them.
            'Console/Commands/BusinessIdsCommand.php',
            // The package terms dry run (D136), kept for the operator to read before applying.
            'Console/Commands/PackageTermsCommand.php',
            'Domain/Order/Actions/ReconcileStorefrontHistory.php',
            'Domain/Order/Actions/RepairStorefrontProfitDistributions.php',
            // Puts a picture that only an address names on R2, then removes its copy here.
            'Domain/Storage/Actions/ClearServerCopies.php',
            // Moves old files onto R2.
            'Domain/Storage/Actions/MigrateManagedFileToR2.php',
            'Domain/Storage/ManagedStorage.php',
            // The storefront's own software, sent by GitHub in signed pieces.
            'Domain/StoreUpdate/Actions/TakeStoreRelease.php',
        ]);
    });
});

it('shows staff a vendor\'s picture, which only the vendor could open before', function () {
    directUploadsR2();
    $vendor = Supplier::factory()->create();
    $lot = $vendor->lots()->create(['status' => LotStatus::UnderReview, 'submitted_at' => now()]);
    $entry = $lot->items()->create(['supplier_id' => $vendor->id, 'product_name' => 'Cotton panjabi', 'category_suggestion' => 'Menswear', 'status' => ListingStatus::UnderReview, 'submitted_at' => now()]);
    $picture = $entry->media()->create(['public_id' => (string) Str::ulid(), 'role' => SupplierListingMedia::ROLE_PRIMARY, 'disk' => 'r2', 'path' => 'supplier-listings/a/front.png', 'mime_type' => 'image/png', 'size_bytes' => 4, 'position' => 1, 'alt_text' => 'Front']);
    Storage::disk('r2_test')->put('supplier-listings/a/front.png', directUploadPhoto());

    $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
        ->get(route('admin.supplier-listing-lots.show', $lot->public_id))
        ->assertInertia(fn ($page) => $page->where('lot.entries.0.primary_media_url', route('admin.supplier-listing-lots.picture', $picture->public_id)));

    $this->get(route('admin.supplier-listing-lots.picture', $picture->public_id))->assertOk()->assertHeader('Content-Type', 'image/png');

    $this->actingAs(testBusinessAccount()->owner)->get(route('admin.supplier-listing-lots.picture', $picture->public_id))->assertForbidden();
});

describe('files nobody claimed', function () {
    it('are deleted once they could not be claimed any more, and no others', function () {
        directUploadsR2();
        $bucket = Storage::disk('r2_test');
        $bucket->put('support-attachments/kept.png', 'x');
        [$old, $new] = array_map(fn (string $name) => app(DirectUploads::class)->describe(directUploadSent($name, 'x'))['key'], ['old.png', 'new.png']);
        touch($bucket->path($old), now()->subHours(config('uploads.direct.keep_hours') + 1)->getTimestamp());
        touch($bucket->path('support-attachments/kept.png'), now()->subYear()->getTimestamp());

        expect(config('uploads.direct.keep_hours'))->toBeGreaterThan(config('uploads.direct.claim_hours'))
            ->and(app(DirectUploads::class)->sweep())->toBe(1)
            ->and($bucket->exists($old))->toBeFalse()
            ->and($bucket->exists($new))->toBeTrue()
            ->and($bucket->exists('support-attachments/kept.png'))->toBeTrue();
    });
});

describe('finding out whether browsers may send files', function () {
    /**
     * R2's side of it: leave for this site or not, and a file taken only as its
     * address was signed. Takes the faults to play.
     */
    function directUploadsPlays(DirectUploadsFakeR2 $r2, bool $allows = true, bool $holdsType = true, bool $holdsLength = true, bool $takesLength = true, ?int $down = null, array $grants = ['Access-Control-Allow-Methods' => 'GET, HEAD, PUT', 'Access-Control-Allow-Headers' => 'Content-Type, Content-Disposition']): void
    {
        Http::fake(function (SentRequest $request) use ($r2, &$allows, $holdsType, $holdsLength, $takesLength, $down, $grants) {
            if ($down === 0) {
                throw new ConnectionException('cURL error 28: timed out for '.$request->url().'?X-Amz-Credential=THE-KEY-ID&X-Amz-Signature=abc');
            }

            if ($down !== null) {
                return Http::response('', $down);
            }

            // The rule was added since: R2 follows it now.
            $may = $allows || ($r2->ruleAsked > 0 && $r2->mayAddRule);
            $leave = $may ? ['Access-Control-Allow-Origin' => DirectUploads::origin()] : [];

            if ($request->method() === 'OPTIONS') {
                return Http::response('', $may ? 204 : 403, $may ? [...$leave, ...$grants] : []);
            }

            $address = collect($r2->addresses)->last();
            $asSigned = (! $holdsType || $request->header('Content-Type')[0] === $address['type'])
                && (! $holdsLength || $address['bytes'] === null || strlen($request->body()) === $address['bytes'])
                && ($takesLength || $address['bytes'] === null);

            if (! $asSigned) {
                return Http::response('<Code>SignatureDoesNotMatch</Code>', 403, $leave);
            }

            Storage::disk('r2_test')->put($address['key'], $request->body());

            return Http::response('', 200, $leave);
        });
    }

    it('rehearses it from end to end, leaves nothing behind, and remembers it for this bucket only', function () {
        $r2 = directUploadsR2(browsersMay: false);
        directUploadsPlays($r2);

        expect(app(CheckDirectUploads::class)->handle(waitSeconds: 0))->toBe(['ok' => true, 'reason' => null, 'rule_added' => false])
            ->and(app(DirectUploads::class)->isReady())->toBeTrue()
            ->and(app(DirectUploads::class)->lastCheck()['sized'])->toBeTrue()
            ->and(Storage::disk('r2_test')->allFiles())->toBe([])
            ->and(directUploadsOnThisServer())->toBe(0);

        Http::assertSent(fn (SentRequest $request) => $request->method() === 'OPTIONS'
            && $request->hasHeader('Origin', DirectUploads::origin())
            && $request->hasHeader('Access-Control-Request-Headers', 'content-type,content-disposition'));

        app(SettingsRepository::class)->set(R2StorageSettings::BUCKET, 'another-bucket');
        expect(app(DirectUploads::class)->isReady())->toBeFalse();
    });

    it('goes without the length in the signature where R2 will not have it', function () {
        $r2 = directUploadsR2(browsersMay: false);
        directUploadsPlays($r2, takesLength: false);

        expect(app(CheckDirectUploads::class)->handle(waitSeconds: 0)['ok'])->toBeTrue()
            ->and(app(DirectUploads::class)->lastCheck()['sized'])->toBeFalse();

        app(DirectUploads::class)->accept('a.png', 'image/png', 10, 's');
        expect(collect($r2->addresses)->last()['bytes'])->toBeNull();
    });

    it('does not say yes while R2 takes another kind of file than was signed for', function () {
        directUploadsPlays(directUploadsR2(browsersMay: false), holdsType: false);

        expect(app(CheckDirectUploads::class)->handle(waitSeconds: 0))->toMatchArray(['ok' => false, 'reason' => __('uploads.check.not_accepted')])
            ->and(Storage::disk('r2_test')->allFiles())->toBe([]);
    });

    it('does not say yes to a rule that stops every browser', function (array $grants) {
        // PHP sends the file all the same: it asks nobody's leave.
        $r2 = directUploadsR2(browsersMay: false);
        directUploadsPlays($r2, grants: $grants);

        expect(app(CheckDirectUploads::class)->handle(waitSeconds: 0)['ok'])->toBeFalse()
            ->and(app(DirectUploads::class)->lastCheck()['reason'])->toBe(CheckDirectUploads::NOT_ALLOWED)
            // So the right one is added.
            ->and($r2->ruleAsked)->toBe(1);
    })->with([
        'no headers named' => [['Access-Control-Allow-Methods' => 'PUT']],
        'not all of them' => [['Access-Control-Allow-Methods' => 'PUT', 'Access-Control-Allow-Headers' => 'content-type']],
        'for reading only' => [['Access-Control-Allow-Methods' => 'GET', 'Access-Control-Allow-Headers' => '*']],
    ]);

    it('says the rule was added while R2 does not follow it yet, and asks nobody to add it', function () {
        $r2 = directUploadsR2(browsersMay: false);
        $r2->mayAddRule = true;
        Http::fake(fn () => Http::response('', 403));

        expect(app(CheckDirectUploads::class)->handle(waitSeconds: 0)['reason'])->toBe(__('uploads.check.rule_added'));

        $this->actingAs(testPlatformStaff(PlatformRole::SystemAdministrator))->get(route('admin.storage-settings.index'))
            ->assertInertia(fn ($page) => $page->where('settings.uploads.needs_rule', false)->where('settings.uploads.check.reason', __('uploads.check.rule_added')));
    });

    it('is looked at every hour until it works, and daily after that', function () {
        $due = fn (string $at) => tap(null, fn () => $this->travelTo(CarbonImmutable::parse($at))) ?? collect(app(Schedule::class)->events())
            ->first(fn (Event $event) => $event->description === 'See whether browsers can send files straight to Cloudflare R2 (D73)')->filtersPass(app());

        expect($due('2026-12-16 15:40'))->toBeFalse();
        directUploadsR2(browsersMay: false);
        expect($due('2026-12-16 15:40'))->toBeTrue();
        directUploadsR2();
        expect($due('2026-12-16 15:40'))->toBeFalse()->and($due('2026-12-16 04:40'))->toBeTrue();
    });

    it('adds the bucket\'s rule where Banij\'s key may, and looks again', function () {
        $r2 = directUploadsR2(browsersMay: false);
        $r2->mayAddRule = true;
        directUploadsPlays($r2, allows: false);

        expect(app(CheckDirectUploads::class)->handle(waitSeconds: 0))->toBe(['ok' => true, 'reason' => null, 'rule_added' => true]);
    });

    it('says what is missing where it may not, and files go on through the server', function () {
        directUploadsPlays(directUploadsR2(browsersMay: false), allows: false);

        $this->actingAs(testPlatformStaff(PlatformRole::SystemAdministrator))
            ->post(route('admin.storage-settings.direct-uploads'))
            ->assertInertiaFlash('toast.type', 'warning')
            ->assertInertiaFlash('toast.message', __('uploads.check.not_allowed'));

        expect(app(DirectUploads::class)->isReady())->toBeFalse();

        // In the reader's language, whoever ran the check.
        app()->setLocale('bn');
        expect(CheckDirectUploads::say(app(DirectUploads::class)->lastCheck()['reason']))->toBe(__('uploads.check.not_allowed', locale: 'bn'));
        app()->setLocale('en');

        $this->get(route('admin.storage-settings.index'))->assertInertia(fn ($page) => $page
            ->where('settings.uploads.straight', false)
            ->where('settings.uploads.needs_rule', true)
            ->where('settings.uploads.check.reason', __('uploads.check.not_allowed'))
            ->where('settings.uploads.rule', fn (string $rule) => str_contains($rule, DirectUploads::origin()) && str_contains($rule, '"PUT"') && str_contains($rule, '"content-disposition"')));
    });

    it('keeps an earlier yes when R2 cannot be reached, and writes no key to the log', function (int $down) {
        $r2 = directUploadsR2();
        Exceptions::fake();
        directUploadsPlays($r2, down: $down);

        expect(app(CheckDirectUploads::class)->handle(waitSeconds: 0))->toMatchArray(['ok' => true, 'reason' => __('uploads.check.unreachable')])
            ->and(app(DirectUploads::class)->isReady())->toBeTrue()
            ->and($r2->ruleAsked)->toBe(0);

        foreach (Exceptions::reported() as $reported) {
            expect($reported->getMessage())->not->toContain('THE-KEY-ID')->not->toContain('X-Amz')
                ->and($reported->getPrevious())->toBeNull();
        }
    })->with(['no answer' => 0, 'a fault of its own' => 503]);

    it('is asked for by those who may change storage only', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
            ->post(route('admin.storage-settings.direct-uploads'))
            ->assertForbidden();
    });
});

describe('what Banij asks of R2 itself', function () {
    /** R2's client answering from a list, so what it was asked can be read. @return array{0: R2Manager, 1: MockHandler} */
    function directUploadsClient(array $answers): array
    {
        $handler = new MockHandler($answers);

        return [new class($handler) extends R2Manager
        {
            public function __construct(private readonly MockHandler $handler) {}

            public function diskConfig(array $credentials): array
            {
                return [...parent::diskConfig($credentials), 'handler' => $this->handler];
            }
        }, $handler];
    }

    function directUploadsCredentials(): array
    {
        return ['account_id' => 'a', 'access_key_id' => 'k', 'secret_access_key' => 's', 'bucket' => 'b', 'endpoint' => 'https://a.r2.cloudflarestorage.com', 'region' => 'auto', 'public_domain' => null, 'default_visibility' => 'private'];
    }

    /** @return Closure(CommandInterface): S3Exception */
    function directUploadsRefusal(string $code, int $status): Closure
    {
        return fn ($command) => new S3Exception($code, $command, ['code' => $code, 'response' => new PsrResponse($status)]);
    }

    it('signs an address for one type and one length, kept as a download', function () {
        $address = (new R2Manager)->uploadAddress(directUploadsCredentials(), 'incoming/x', 'image/png', 1234, now()->addMinutes(30));
        parse_str((string) parse_url($address['url'], PHP_URL_QUERY), $query);

        expect($query['X-Amz-SignedHeaders'])->toBe('content-disposition;content-length;content-type;host')
            // Half an hour, less the moment it took to sign it.
            ->and((int) $query['X-Amz-Expires'])->toBeBetween(1790, 1800)
            ->and(array_filter(array_keys($query), fn (string $name) => str_contains(strtolower($name), 'checksum')))->toBe([])
            ->and($address['headers'])->toBe(['Content-Type' => 'image/png', 'Content-Disposition' => 'attachment']);

        $address = (new R2Manager)->uploadAddress(directUploadsCredentials(), 'incoming/x', 'image/png', null, now()->addMinutes(30));
        parse_str((string) parse_url($address['url'], PHP_URL_QUERY), $query);
        expect($query['X-Amz-SignedHeaders'])->toBe('content-disposition;content-type;host');
    });

    /** R2 answering each request with these bytes and this version, over the real client. */
    function directUploadsReading(string $bytes, ?string $version = null, int $faults = 0): object
    {
        return new class($bytes, $version, $faults) extends R2Manager
        {
            /** @var list<array{range: string, decodes: mixed}> */
            public array $asked = [];

            public function __construct(private readonly string $bytes, private readonly ?string $version, private int $faults) {}

            public function diskConfig(array $credentials): array
            {
                return [...parent::diskConfig($credentials), 'http_handler' => function (RequestInterface $request, array $options) {
                    $this->asked[] = ['range' => $request->getHeaderLine('Range'), 'decodes' => $options['decode_content'] ?? null];

                    foreach (str_split($this->bytes, 8192) as $part) {
                        if ($options['sink']->write($part) < strlen($part)) {
                            return Create::rejectionFor(['exception' => new RuntimeException('cURL error 23: failed writing'), 'connection_error' => false]);
                        }

                        if ($this->faults > 0) {
                            $this->faults--;

                            return Create::rejectionFor(['exception' => new RuntimeException('cURL error 56: connection reset'), 'connection_error' => true]);
                        }
                    }

                    return Create::promiseFor(new PsrResponse(206, ['ETag' => '"'.($this->version ?? md5($this->bytes)).'"']));
                }];
            }
        };
    }

    it('reads a file as it is kept, and says which version it is', function () {
        $bytes = random_bytes(20000);
        // The connection goes once, half way: nothing of that try is left in the file.
        $r2 = directUploadsReading($bytes, faults: 1);
        $path = (string) tempnam(sys_get_temp_dir(), 'banij-r2-');

        expect($r2->readInto(directUploadsCredentials(), 'incoming/x', $path, 20000))->toBe('"'.md5($bytes).'"')
            ->and(file_get_contents($path))->toBe($bytes)
            ->and($r2->asked)->toHaveCount(2)
            // One byte more than was promised is enough to know it is not the file.
            ->and($r2->asked[0])->toBe(['range' => 'bytes=0-20000', 'decodes' => false]);

        unlink($path);
    });

    it('stops a file that unpacks to more than was sent, whoever unpacks it', function () {
        $r2 = directUploadsReading(str_repeat('0', 5 * 1024 * 1024));
        $path = (string) tempnam(sys_get_temp_dir(), 'banij-r2-');

        expect(fn () => $r2->readInto(directUploadsCredentials(), 'incoming/x', $path, 1832))->toThrow(S3Exception::class)
            ->and(filesize($path))->toBeLessThanOrEqual(1833)
            // Not asked for again: it would only be the same.
            ->and($r2->asked)->toHaveCount(1);

        unlink($path);
    });

    it('does not judge one file and keep another', function () {
        // Unpacked on the way here: the right length, and not what is in the bucket.
        $path = (string) tempnam(sys_get_temp_dir(), 'banij-r2-');

        expect(fn () => directUploadsReading('a picture', version: md5('the packed one'))->readInto(directUploadsCredentials(), 'incoming/x', $path, 9))
            ->toThrow(RuntimeException::class, 'not what is kept there');

        unlink($path);
    });

    it('never writes the place of a private file to the log', function () {
        Exceptions::fake();
        $r2 = directUploadsR2();
        $file = app(DirectUploads::class)->receive(directUploadSent('a.png', directUploadPhoto()), hash('sha256', 'direct-uploads|this-page'));
        [$manager] = directUploadsClient([fn ($command) => new S3Exception('Error executing "CopyObject" on "https://a.test/b/support-attachments/SECRET.png"', $command, ['code' => 'AccessDenied', 'response' => new PsrResponse(403)])]);
        app()->instance(R2Manager::class, $manager);

        expect(app(ManagedStorage::class)->moveWithin($file, 'support-attachments/SECRET.png'))->toBeFalse()
            ->and($r2->addresses)->toHaveCount(1);

        Exceptions::assertReported(fn (RuntimeException $said) => ! str_contains($said->getMessage(), 'SECRET') && str_contains($said->getMessage(), 'AccessDenied') && $said->getPrevious() === null);
        unlink($file->getPathname());
    });

    it('copies only the version it read, under the type its bytes are', function () {
        [$manager, $handler] = directUploadsClient([new Result([]), directUploadsRefusal('PreconditionFailed', 412), directUploadsRefusal('AccessDenied', 403)]);
        $copy = fn () => $manager->copyVersion(directUploadsCredentials(), 'incoming/20261216/a b', '"abc"', 'support-attachments/x.png', 'image/png');

        expect($copy())->toBeTrue()
            ->and($handler->getLastCommand()->toArray())->toMatchArray([
                'CopySource' => 'b/incoming/20261216/a%20b', 'CopySourceIfMatch' => '"abc"', 'MetadataDirective' => 'REPLACE', 'ContentType' => 'image/png', 'Key' => 'support-attachments/x.png',
            ])
            ->and($copy())->toBeFalse()
            ->and($copy)->toThrow(S3Exception::class);
    });

    it('adds its rule beside the ones the bucket has, once, and never over ones it cannot read', function (array $answers, bool $added, ?int $rules) {
        [$manager, $handler] = directUploadsClient($answers);

        expect($manager->allowUploadsFrom(directUploadsCredentials(), 'https://hub.example.test'))->toBe($added);

        $last = $handler->getLastCommand();

        if ($rules === null) {
            expect($last->getName())->toBe('GetBucketCors');
        } else {
            expect($last->getName())->toBe('PutBucketCors')
                ->and($last['CORSConfiguration']['CORSRules'])->toHaveCount($rules)
                // First, because the first rule that fits is the one that counts.
                ->and($last['CORSConfiguration']['CORSRules'][0]['AllowedOrigins'])->toBe(['https://hub.example.test']);
        }
    })->with([
        'beside another site\'s' => [fn () => [new Result(['CORSRules' => [['AllowedOrigins' => ['https://other.test'], 'AllowedMethods' => ['GET']]]]), new Result([])], true, 2],
        'before a looser one that hides it' => [fn () => [new Result(['CORSRules' => [['AllowedOrigins' => ['*'], 'AllowedMethods' => ['GET', 'PUT']], R2Manager::uploadRule('https://hub.example.test')]]), new Result([])], true, 2],
        'to a bucket with none' => [fn () => [directUploadsRefusal('NoSuchCORSConfiguration', 404), new Result([])], true, 1],
        'not when it is there already' => [fn () => [new Result(['CORSRules' => [R2Manager::uploadRule('https://hub.example.test')]])], false, null],
        'not with a key that may not look' => [fn () => [directUploadsRefusal('AccessDenied', 403)], false, null],
    ]);
});
