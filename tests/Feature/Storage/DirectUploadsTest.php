<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\Actions\CheckDirectUploads;
use App\Domain\Storage\DirectUploads;
use App\Domain\Storage\Exceptions\DirectUploadRefused;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\Models\StoredFile;
use App\Domain\Storage\R2StorageSettings;
use App\Domain\Supplier\Enums\ListingStatus;
use App\Domain\Supplier\Enums\LotStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierListingMedia;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketAttachment;
use App\Http\Middleware\ReceiveDirectUploads;
use App\Integrations\Storage\R2Manager;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Database\Seeders\RolesAndPermissionsSeeder;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Request as SentRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Finder\Finder;

/*
 * Files go from the browser straight to Cloudflare R2 and are kept nowhere else
 * (D71; Project Owner, 2026-12-16: "never upload anything, image, videos or
 * anything, to the server; everything will be directly uploaded to the
 * Cloudflare R2").
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    foreach (['private', 'public', 'kyc', 'supplier-media', 'local', 'r2_test'] as $disk) {
        Storage::fake($disk);
    }
});

/** R2 switched on, with a folder on this machine standing in for the bucket. */
function directUploadsR2(bool $browsersMay = true): void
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

    test()->mock(R2Manager::class, fn ($mock) => $mock->shouldReceive('disk')->andReturnUsing(fn () => Storage::disk('r2_test')));

    if ($browsersMay) {
        $settings->define(DirectUploads::SETTING, 'storage', SettingType::Json);
        $settings->set(DirectUploads::SETTING, ['for' => app(DirectUploads::class)->subject(), 'ok' => true, 'reason' => null, 'checked_at' => now()->toIso8601String()]);
    }
}

/** What the browser does: puts the file in the bucket, and holds its receipt. */
function directUploadSent(string $name, string $bytes, string $type = 'image/png', ?int $size = null, string $session = 'this-session'): string
{
    $ticket = app(DirectUploads::class)->accept($name, $type, $size ?? strlen($bytes), $session);

    Storage::disk('r2_test')->put(directUploadKey($ticket['receipt']), $bytes);

    return $ticket['receipt'];
}

function directUploadKey(string $receipt): string
{
    return json_decode(decrypt(Str::after($receipt, DirectUploads::PREFIX), unserialize: false), true)['key'];
}

function directUploadPhoto(): string
{
    // Held on to while it is read: the picture goes when the object does.
    $picture = UploadedFile::fake()->image('error.png', 40, 40);

    return (string) file_get_contents($picture->getRealPath());
}

/** @return array<string, mixed> */
function directUploadTicket(array $attachments, array $overrides = []): array
{
    return [
        'category' => SupportCategory::query()->where('key', 'general_support')->value('public_id'),
        'subject' => 'Screenshot attached',
        'description' => 'Please look at the attached screenshot of the error.',
        'attachments' => $attachments,
        ...$overrides,
    ];
}

/** What is left waiting in the bucket. @return list<string> */
function directUploadsWaiting(): array
{
    return Storage::disk('r2_test')->allFiles(DirectUploads::folder());
}

function directUploadsOnThisServer(): int
{
    return array_sum(array_map(fn (string $disk) => count(Storage::disk($disk)->allFiles()), ['private', 'public', 'kyc', 'supplier-media', 'local']));
}

describe('an address to send a file to', function () {
    it('is given for each file of a form that takes them', function () {
        directUploadsR2();

        $answer = $this->actingAs(testBusinessAccount()->owner)->postJson(route('uploads.store'), [
            'for' => route('support.store'),
            'method' => 'POST',
            'files' => [
                ['name' => 'error.png', 'type' => 'image/png', 'size' => 5000],
                ['name' => 'clip.mp4', 'type' => 'video/mp4', 'size' => 20_000_000],
            ],
        ])->assertOk()->assertJsonPath('direct', true)->assertJsonCount(2, 'uploads')->json('uploads');

        expect($answer[0]['url'])->not->toBe($answer[1]['url'])
            ->and($answer[0]['receipt'])->toStartWith(DirectUploads::PREFIX)
            // Sealed: nothing in it can be read or changed.
            ->and($answer[0]['receipt'])->not->toContain('error.png');
    });

    it('is not given where files go another way', function (string $for, int $size = 5000, string $method = 'POST') {
        directUploadsR2();

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))->postJson(route('uploads.store'), [
            'for' => $for,
            'method' => $method,
            'files' => [['name' => 'a.png', 'type' => 'image/png', 'size' => $size]],
        ])->assertOk()->assertExactJson(['direct' => false]);
    })->with([
        // Encrypted by Banij before they are kept, so they come to it first.
        'a partner\'s identity document' => ['/kyc/documents'],
        'a vendor\'s identity document' => ['/vendor/kyc/documents'],
        'proof of a contact' => ['/admin/accounts/1/verify-contact'],
        // Over what the form takes: refused by the form's own rules, as before.
        'a file too large for the form' => ['/support', 26 * 1024 * 1024],
        'a form with no files' => ['/support/01ABC/close'],
        'a page that does not exist' => ['/no/such/page'],
        'another site' => ['https://example.com/anything'],
    ]);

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
        $this->actingAs(Supplier::factory()->create(), 'supplier');
        expect($ask('/vendor/listings/01ABC/media'))->toBeTrue()
            ->and($ask('/support'))->toBeFalse();
    });

    it('is for signed-in people only', function () {
        directUploadsR2();

        $this->postJson(route('uploads.store'), ['for' => route('support.store'), 'method' => 'POST', 'files' => [['name' => 'a.png', 'type' => 'image/png', 'size' => 10]]])
            ->assertUnauthorized();
    });

    it('is never offered on a form whose files Banij encrypts first', function () {
        $taking = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RouteDefinition $route) => collect($route->gatherMiddleware())->contains(fn ($name) => is_string($name) && str_starts_with($name, 'direct-uploads:')))
            ->map(fn (RouteDefinition $route) => (string) $route->getName())
            ->values();

        expect($taking->count())->toBeGreaterThan(20)
            ->and($taking->filter(fn (string $name) => preg_match('/kyc|contact|verif/', $name) === 1)->all())->toBe([]);
    });
});

describe('a form that carries receipts', function () {
    it('keeps the file in R2 with its own name, type and size, and nothing on the server', function () {
        directUploadsR2();
        $partner = testBusinessAccount()->owner;
        $photo = directUploadPhoto();

        $this->actingAs($partner)->withSession(['uploads.session' => 'this-session'])
            ->post(route('support.store'), directUploadTicket([directUploadSent('my error.png', $photo), directUploadSent('second.png', $photo)]))
            ->assertSessionHasNoErrors();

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
            ->and(directUploadsOnThisServer())->toBe(0)
            ->and(glob(sys_get_temp_dir().'/banij-r2-*'))->toBe([]);

        // And it opens from R2, not through the server.
        $link = $this->actingAs($partner)->get(route('support.attachments.show', [SupportTicket::query()->sole()->public_id, $attachments[0]->public_id]))
            ->assertRedirect()->headers->get('Location');

        expect($link)->toContain($attachments[0]->storedFile->path);
    });

    it('judges a file by its own bytes, whatever the browser called it', function () {
        directUploadsR2();

        $this->actingAs(testBusinessAccount()->owner)->withSession(['uploads.session' => 'this-session'])
            ->post(route('support.store'), directUploadTicket([directUploadSent('photo.png', '<?php echo "hello";', 'image/png')]))
            ->assertSessionHasErrors('attachments');

        expect(SupportTicket::query()->count())->toBe(0)->and(StoredFile::query()->count())->toBe(0);
    });

    it('lets a corrected form name the same file again', function () {
        directUploadsR2();
        $receipt = directUploadSent('error.png', directUploadPhoto());
        $partner = testBusinessAccount()->owner;
        $send = fn (array $overrides = []) => $this->actingAs($partner)->withSession(['uploads.session' => 'this-session'])->post(route('support.store'), directUploadTicket([$receipt], $overrides));

        $send(['subject' => ''])->assertSessionHasErrors('subject');
        expect(directUploadsWaiting())->toHaveCount(1);

        $this->flushSession();
        $send()->assertSessionHasNoErrors();
        expect(SupportTicketAttachment::query()->count())->toBe(1)->and(directUploadsWaiting())->toBe([]);

        // Claimed: the same receipt is worth nothing now.
        $this->flushSession();
        $send()->assertSessionHasErrors(['attachments.0', 'uploads']);
        expect(SupportTicket::query()->count())->toBe(1);
    });

    it('takes nothing on a receipt that is not good', function (Closure $receipt) {
        directUploadsR2();

        $this->actingAs(testBusinessAccount()->owner)->withSession(['uploads.session' => 'this-session'])
            ->post(route('support.store'), directUploadTicket([$receipt()]))
            ->assertSessionHasErrors(['attachments.0' => __('uploads.not_received')]);

        expect(SupportTicket::query()->count())->toBe(0)->and(glob(sys_get_temp_dir().'/banij-r2-*'))->toBe([]);
    })->with([
        'given to somebody else' => [fn () => directUploadSent('a.png', directUploadPhoto(), session: 'another-session')],
        'made up' => [fn () => DirectUploads::PREFIX.'eyJpdiI6Im5vIn0='],
        'for a file that never arrived' => [function () {
            $receipt = directUploadSent('a.png', directUploadPhoto());
            Storage::disk('r2_test')->delete(directUploadKey($receipt));

            return $receipt;
        }],
        'for a file larger than it said' => [fn () => directUploadSent('a.png', directUploadPhoto(), size: 10)],
        'for a file smaller than it said' => [fn () => directUploadSent('a.png', directUploadPhoto(), size: 900_000)],
        // Given on a form that takes 200 MB, and carried to one that takes 25.
        'for a file larger than this form takes' => [fn () => directUploadSent('a.png', directUploadPhoto(), size: 26 * 1024 * 1024)],
        'that waited too long' => [function () {
            $receipt = directUploadSent('a.png', directUploadPhoto());
            test()->travel(13)->hours();

            return $receipt;
        }],
    ]);

    it('never reads another place in the bucket', function () {
        directUploadsR2();
        Storage::disk('r2_test')->put('kyc/1/secret', 'somebody\'s passport');
        $receipt = DirectUploads::PREFIX.encrypt((string) json_encode(['key' => 'kyc/1/secret', 'name' => 'a.png', 'type' => 'image/png', 'size' => 19, 'session' => 's', 'until' => now()->addHour()->getTimestamp()]), serialize: false);

        app(DirectUploads::class)->receive($receipt, 's');
    })->throws(DirectUploadRefused::class);

    it('makes a photo over 2 MB smaller, as a posted one is', function () {
        directUploadsR2();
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

        $this->actingAs(testBusinessAccount()->owner)->withSession(['uploads.session' => 'this-session'])
            ->post(route('support.store'), directUploadTicket([directUploadSent('big.jpg', $photo, 'image/jpeg')]))
            ->assertSessionHasNoErrors();

        expect(StoredFile::query()->sole()->size_bytes)->toBeLessThanOrEqual(2 * 1024 * 1024)
            ->and(directUploadsWaiting())->toBe([]);
    });

    it('works on a product\'s photos too, which are public', function () {
        directUploadsR2();
        $product = websiteTestProduct();

        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))->withSession(['uploads.session' => 'this-session'])
            ->post(route('admin.catalog.products.media.store', $product), ['files' => [directUploadSent('front.png', directUploadPhoto()), directUploadSent('back.png', directUploadPhoto())]])
            ->assertSessionHasNoErrors();

        $media = ProductMedia::query()->where('product_id', $product->id)->get();

        expect($media)->toHaveCount(2)
            ->and($media->pluck('disk')->unique()->all())->toBe(['r2'])
            ->and($media[0]->width)->toBe(40)
            ->and(directUploadsOnThisServer())->toBe(0);
    });

    it('leaves a form without receipts exactly as it was', function () {
        directUploadsR2();

        $this->actingAs(testBusinessAccount()->owner)
            ->post(route('support.store'), directUploadTicket([UploadedFile::fake()->image('posted.png', 40, 40)]))
            ->assertSessionHasNoErrors();

        expect(StoredFile::query()->sole()->disk)->toBe('r2')->and(directUploadsOnThisServer())->toBe(0);
    });
});

describe('the server keeps no file', function () {
    it('refuses an upload while R2 is off, and says so', function () {
        config()->set('uploads.r2_only', true);

        $this->actingAs(testBusinessAccount()->owner)->from(route('support.create'))
            ->post(route('support.store'), directUploadTicket([UploadedFile::fake()->image('error.png', 40, 40)]))
            ->assertRedirect(route('support.create'))
            ->assertSessionHas('error', __('uploads.not_ready'));

        // Not the file, and not half a ticket either.
        expect(SupportTicket::query()->count())->toBe(0)
            ->and(StoredFile::query()->count())->toBe(0)
            ->and(directUploadsOnThisServer())->toBe(0);
    });

    it('tells an app the same, as data', function () {
        config()->set('uploads.r2_only', true);
        Route::post('api/uploads-not-ready', fn (ManagedStorage $storage) => $storage->keep('x', 'a/b.txt', 'private'));

        $this->postJson('api/uploads-not-ready')->assertStatus(503)->assertJsonPath('message', __('uploads.not_ready'));
    });

    it('is set that way on the live site, and only there', function () {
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
            // Reports an operator asked for, kept for them to read.
            'Domain/Order/Actions/ReconcileStorefrontHistory.php',
            'Domain/Order/Actions/RepairStorefrontProfitDistributions.php',
            // Moves old files onto R2.
            'Domain/Storage/Actions/MigrateManagedFileToR2.php',
            'Domain/Storage/ManagedStorage.php',
            // The storefront's own software, sent by GitHub in signed pieces.
            'Domain/StoreUpdate/Actions/TakeStoreRelease.php',
        ]);
    });
});

describe('opening a private file', function () {
    it('shows a vendor their listing picture, and staff the same one, from R2', function () {
        directUploadsR2();
        $vendor = Supplier::factory()->create();
        $lot = $vendor->lots()->create(['status' => LotStatus::UnderReview, 'submitted_at' => now()]);
        $entry = $lot->items()->create(['supplier_id' => $vendor->id, 'product_name' => 'Cotton panjabi', 'category_suggestion' => 'Menswear', 'status' => ListingStatus::UnderReview, 'submitted_at' => now()]);
        $picture = $entry->media()->create(['public_id' => (string) Str::ulid(), 'role' => SupplierListingMedia::ROLE_PRIMARY, 'disk' => 'r2', 'path' => 'supplier-listings/a/front.png', 'mime_type' => 'image/png', 'size_bytes' => 4, 'position' => 1, 'alt_text' => 'Front']);

        $this->actingAs($vendor, 'supplier')
            ->get(route('supplier.listings.media.download', $picture->public_id))
            ->assertRedirectContains('supplier-listings/a/front.png');

        // Staff have no way in at the vendor's address, and saw no picture.
        $this->app['auth']->forgetGuards();
        $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))
            ->get(route('admin.supplier-listing-lots.show', $lot->public_id))
            ->assertInertia(fn ($page) => $page->where('lot.entries.0.primary_media_url', fn (string $url) => str_contains($url, 'supplier-listings/a/front.png?expiration=')));
    });

    it('signs nothing for a file that is not on R2', function () {
        directUploadsR2();

        expect(app(ManagedStorage::class)->signedLink('private', 'a.png', 'image/png', 'a.png'))->toBeNull();
    });

    it('copes with any name a person gives a file', function (string $name) {
        directUploadsR2();

        expect(app(ManagedStorage::class)->signedLink('r2', 'a.png', 'image/png', $name, download: true))->toContain('a.png');
    })->with(['আমার ছবি.png', 'a/b\\c%20.png', '"quoted".png', '']);
});

describe('files nobody claimed', function () {
    it('are deleted after a day, and no others', function () {
        directUploadsR2();
        $bucket = Storage::disk('r2_test');
        $bucket->put('support-attachments/kept.png', 'x');
        $old = directUploadKey(directUploadSent('old.png', 'x'));
        $new = directUploadKey(directUploadSent('new.png', 'x'));
        touch($bucket->path($old), now()->subHours(25)->getTimestamp());
        touch($bucket->path('support-attachments/kept.png'), now()->subYear()->getTimestamp());

        expect(app(DirectUploads::class)->sweep())->toBe(1)
            ->and($bucket->exists($old))->toBeFalse()
            ->and($bucket->exists($new))->toBeTrue()
            ->and($bucket->exists('support-attachments/kept.png'))->toBeTrue();
    });
});

describe('finding out whether browsers may send files', function () {
    /** Answers as R2 would: with leave for this site, or without it. */
    function directUploadsAnswer(bool ...$allowed): void
    {
        $origin = DirectUploads::origin();
        $turn = 0;

        Http::fake(function (SentRequest $request) use ($allowed, $origin, &$turn) {
            $may = $allowed[min($turn, count($allowed) - 1)];

            if ($request->method() === 'OPTIONS' && ! $may) {
                $turn++;

                return Http::response('', 403);
            }

            return Http::response('', 200, ['Access-Control-Allow-Origin' => $origin]);
        });
    }

    it('asks as a browser would, and remembers the answer for this bucket only', function () {
        directUploadsR2(browsersMay: false);
        directUploadsAnswer(true);

        expect(app(CheckDirectUploads::class)->handle(waitSeconds: 0))->toBe(['ok' => true, 'reason' => null, 'rule_added' => false])
            ->and(app(DirectUploads::class)->isReady())->toBeTrue();

        Http::assertSent(fn (SentRequest $request) => $request->method() === 'OPTIONS'
            && $request->hasHeader('Origin', DirectUploads::origin())
            && $request->hasHeader('Access-Control-Request-Method', 'PUT'));

        app(SettingsRepository::class)->set(R2StorageSettings::BUCKET, 'another-bucket');
        expect(app(DirectUploads::class)->isReady())->toBeFalse();
    });

    it('adds the bucket\'s rule where Banij\'s key may, and looks again', function () {
        directUploadsR2(browsersMay: false);
        directUploadsAnswer(false, true);
        app(R2Manager::class)->shouldReceive('allowUploadsFrom')->once()->with(Mockery::type('array'), DirectUploads::origin())->andReturnTrue();

        expect(app(CheckDirectUploads::class)->handle(waitSeconds: 0))->toBe(['ok' => true, 'reason' => null, 'rule_added' => true]);
    });

    it('says what is missing where it may not, and files go on through the server', function () {
        directUploadsR2(browsersMay: false);
        directUploadsAnswer(false);
        app(R2Manager::class)->shouldReceive('allowUploadsFrom')->once()->andReturnFalse();

        $this->actingAs(testPlatformStaff(PlatformRole::SystemAdministrator))
            ->post(route('admin.storage-settings.direct-uploads'))
            ->assertInertiaFlash('toast.type', 'warning')
            ->assertInertiaFlash('toast.message', __('uploads.check.not_allowed'));

        expect(app(DirectUploads::class)->isReady())->toBeFalse();

        $this->get(route('admin.storage-settings.index'))->assertInertia(fn ($page) => $page
            ->where('settings.uploads.straight', false)
            ->where('settings.uploads.check.reason', __('uploads.check.not_allowed'))
            ->where('settings.uploads.rule', fn (string $rule) => str_contains($rule, DirectUploads::origin()) && str_contains($rule, '"PUT"')));
    });

    it('is asked for by those who may change storage only', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
            ->post(route('admin.storage-settings.direct-uploads'))
            ->assertForbidden();
    });

    it('adds the rule beside the ones the bucket has, and never over ones it cannot read', function (array $answers, bool $added, ?int $rules) {
        $handler = new MockHandler($answers);
        $manager = new class($handler) extends R2Manager
        {
            public function __construct(private readonly MockHandler $handler) {}

            public function diskConfig(array $credentials): array
            {
                return [...parent::diskConfig($credentials), 'handler' => $this->handler];
            }
        };

        $credentials = ['account_id' => 'a', 'access_key_id' => 'k', 'secret_access_key' => 's', 'bucket' => 'b', 'endpoint' => 'https://a.r2.cloudflarestorage.com', 'region' => 'auto', 'public_domain' => null, 'default_visibility' => 'private'];

        expect($manager->allowUploadsFrom($credentials, 'https://hub.example.test'))->toBe($added);

        $last = $handler->getLastCommand();

        if ($rules === null) {
            expect($last->getName())->toBe('GetBucketCors');
        } else {
            expect($last->getName())->toBe('PutBucketCors')
                ->and($last['CORSConfiguration']['CORSRules'])->toHaveCount($rules)
                ->and(last($last['CORSConfiguration']['CORSRules'])['AllowedOrigins'])->toBe(['https://hub.example.test']);
        }
    })->with([
        'beside another site\'s' => [fn () => [new Result(['CORSRules' => [['AllowedOrigins' => ['https://other.test'], 'AllowedMethods' => ['GET']]]]), new Result([])], true, 2],
        'to a bucket with none' => [fn () => [directUploadsS3Refusal('NoSuchCORSConfiguration', 404), new Result([])], true, 1],
        'not with a key that may not look' => [fn () => [directUploadsS3Refusal('AccessDenied', 403)], false, null],
    ]);
});

/** @return Closure(CommandInterface, RequestInterface): S3Exception */
function directUploadsS3Refusal(string $code, int $status): Closure
{
    return fn ($command) => new S3Exception($code, $command, ['code' => $code, 'response' => new PsrResponse($status)]);
}

it('gives each sign-in its own receipts, and keeps them through a new session id', function () {
    $request = request();
    $request->setLaravelSession(app('session.store'));

    $first = ReceiveDirectUploads::sessionOf($request);
    $request->session()->regenerate();
    expect(ReceiveDirectUploads::sessionOf($request))->toBe($first);

    $request->session()->invalidate();
    expect(ReceiveDirectUploads::sessionOf($request))->not->toBe($first);
});
