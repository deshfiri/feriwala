<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Catalog\Actions\ManageProductMedia;
use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\Actions\ClearServerCopies;
use App\Domain\Storage\Actions\StoreManagedFile;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\Models\StoredFile;
use App\Domain\Storage\R2StorageSettings;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketAttachment;
use App\Integrations\Storage\R2Manager;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Uploads live on Cloudflare R2 and nowhere else (D73; Project Owner,
 * 2026-12-17: "do not store any images locally"). R2 is a folder here: nothing
 * reaches Cloudflare.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    foreach (['r2_test', ...ClearServerCopies::DISKS] as $disk) {
        Storage::fake($disk);
    }

    $this->mock(R2Manager::class, fn ($mock) => $mock->shouldReceive('disk')->andReturnUsing(fn () => Storage::disk('r2_test')));
    config(['uploads.r2_only' => true]);
});

function serverCopiesR2(bool $on = true): void
{
    $settings = app(SettingsRepository::class);

    foreach ([
        R2StorageSettings::ACCOUNT_ID => 'acct-1', R2StorageSettings::ACCESS_KEY_ID => 'key-1', R2StorageSettings::SECRET_ACCESS_KEY => 'secret-1',
        R2StorageSettings::BUCKET => 'bucket-1', R2StorageSettings::ENDPOINT => 'https://example.r2.cloudflarestorage.com',
    ] as $key => $value) {
        $settings->define($key, 'storage', SettingType::String, isEncrypted: in_array($key, [R2StorageSettings::ACCESS_KEY_ID, R2StorageSettings::SECRET_ACCESS_KEY], true));
        $settings->set($key, $value);
    }

    $settings->define(R2StorageSettings::ENABLED, 'storage', SettingType::Boolean, true);
    $settings->set(R2StorageSettings::ENABLED, $on);
}

/** Every file still on this server, in any folder uploads were ever kept in. */
function serverCopiesLeft(): array
{
    return collect(ClearServerCopies::DISKS)->flatMap(fn (string $disk) => Storage::disk($disk)->allFiles())->values()->all();
}

/** What the scheduler runs every hour. */
function serverCopiesHourly(): void
{
    $event = collect(app(Schedule::class)->events())->sole(fn (Event $event) => str_contains((string) $event->description, 'Move files still on this server'));

    expect($event->filtersPass(app()))->toBeTrue();
    $event->run(app());
}

/** A file kept here, as one was while R2 was off. */
function serverCopiesOld(StorageVisibility $visibility = StorageVisibility::Private, string $purpose = 'support-attachments'): StoredFile
{
    config(['uploads.r2_only' => false]);
    serverCopiesR2(false);
    $file = app(StoreManagedFile::class)->handle(UploadedFile::fake()->image('photo.png', 40, 40), $purpose, $visibility, ['image/png'], 1024 * 1024);
    serverCopiesR2();
    config(['uploads.r2_only' => true]);

    expect($file->disk)->not->toBe('r2');

    return $file;
}

describe('a support ticket\'s files', function () {
    beforeEach(function () {
        serverCopiesR2();
        $this->partner = testBusinessAccount(AccountStatus::Active)->owner;
        $this->agent = testPlatformStaff(PlatformRole::CustomerSupport);
        $this->open = fn () => $this->actingAs($this->partner)->post(route('support.store'), [
            'subject' => 'A photo of the parcel', 'category' => SupportCategory::query()->where('key', 'general_support')->value('public_id'), 'description' => 'It arrived like this, with a torn box.',
            'attachments' => [UploadedFile::fake()->image('parcel.jpg', 60, 60)],
        ]);
    });

    it('go to R2 and leave nothing on this server, from the Partner and from staff', function () {
        ($this->open)()->assertSessionHasNoErrors();
        $ticket = SupportTicket::query()->sole();
        $this->actingAs($this->agent)->post(route('admin.support.replies.store', $ticket->public_id), [
            'body' => 'Thank you, we are looking.', 'attachments' => [UploadedFile::fake()->image('answer.png', 60, 60)],
        ])->assertSessionHasNoErrors();

        $files = StoredFile::query()->where('purpose', 'support-attachments')->get();

        expect($files)->toHaveCount(2)
            ->and($files->pluck('disk')->unique()->all())->toBe(['r2'])
            ->and(serverCopiesLeft())->toBe([]);
        $files->each(fn (StoredFile $file) => Storage::disk('r2_test')->assertExists($file->path));

        // Opened at Banij's own address, read from R2.
        $attachment = SupportTicketAttachment::query()->with('storedFile')->orderBy('id')->first();
        $this->actingAs($this->agent)->get(route('admin.support.attachments.show', [$ticket->public_id, $attachment->public_id]))
            ->assertOk()
            ->assertContent(Storage::disk('r2_test')->get($attachment->storedFile->path));
    });

    it('are refused, never kept here, while R2 is off', function () {
        serverCopiesR2(false);

        ($this->open)();

        expect(StoredFile::query()->count())->toBe(0)->and(serverCopiesLeft())->toBe([]);
    });
});

describe('files from before', function () {
    it('move to R2 by themselves, and leave this server once R2 holds the same', function () {
        $private = serverCopiesOld();
        $public = serverCopiesOld(StorageVisibility::Public, 'catalog/brands');
        $bytes = Storage::disk('private')->get($private->path);
        expect(serverCopiesLeft())->toHaveCount(2);

        serverCopiesHourly();

        expect($private->refresh()->disk)->toBe('r2')
            ->and($public->refresh()->disk)->toBe('r2')
            ->and(Storage::disk('r2_test')->get($private->path))->toBe($bytes)
            ->and(serverCopiesLeft())->toBe([])
            ->and(app(ClearServerCopies::class)->last()['counts']['removed'])->toBe(2);
    });

    it('leave it for a Product\'s picture moved some time ago, too', function () {
        config(['uploads.r2_only' => false]);
        $product = Product::create(['name' => 'Cotton Panjabi', 'sku' => 'FW-2001', 'category_id' => Category::create(['name' => 'Clothing'])->id]);
        app(ManageProductMedia::class)->add(testPlatformStaff(PlatformRole::ProductManager), $product, UploadedFile::fake()->image('front.png'));
        $picture = ProductMedia::query()->sole();
        Storage::disk('r2_test')->put($picture->path, Storage::disk('public')->get($picture->path));
        $picture->forceFill(['disk' => 'r2'])->save();
        serverCopiesR2();
        config(['uploads.r2_only' => true]);

        expect(app(ClearServerCopies::class)->handle())->toMatchArray(['removed' => 1])
            ->and(serverCopiesLeft())->toBe([])
            ->and(Storage::disk('r2_test')->exists($picture->path))->toBeTrue();
    });

    it('are put on R2 first when only an address names them', function () {
        serverCopiesR2();
        Storage::disk('public')->put('catalog/brands/old-logo.png', 'a logo from long ago');
        Brand::create(['name' => 'Aarong'])->forceFill(['logo_path' => 'catalog/brands/old-logo.png'])->save();

        app(ClearServerCopies::class)->handle();

        expect(Storage::disk('r2_test')->get('catalog/brands/old-logo.png'))->toBe('a logo from long ago')
            ->and(serverCopiesLeft())->toBe([]);
    });
});

describe('nothing is removed on trust', function () {
    beforeEach(fn () => serverCopiesR2());

    it('keeps a file R2 does not hold the same of', function () {
        $file = serverCopiesOld();
        Storage::disk('r2_test')->put($file->path, 'something else');
        $file->forceFill(['disk' => 'r2'])->save();

        expect(app(ClearServerCopies::class)->handle())->toMatchArray(['different' => 1, 'removed' => 0])
            ->and(serverCopiesLeft())->toBe([$file->path]);
    });

    it('keeps one whose record still points here', function () {
        $file = serverCopiesOld();
        Storage::disk('r2_test')->put($file->path, Storage::disk('private')->get($file->path));

        expect(app(ClearServerCopies::class)->handle())->toMatchArray(['waiting' => 1, 'removed' => 0])
            ->and(serverCopiesLeft())->toBe([$file->path]);
    });

    it('keeps and never sends one nothing names, whose record may have been deleted on purpose', function () {
        Storage::disk('kyc')->put('partners/somebody/gone.pdf', 'a document somebody asked us to delete');

        expect(app(ClearServerCopies::class)->handle())->toMatchArray(['unknown' => 1, 'removed' => 0])
            ->and(Storage::disk('r2_test')->allFiles())->toBe([])
            ->and(serverCopiesLeft())->toBe(['partners/somebody/gone.pdf']);
    });

    it('keeps everything when R2 cannot be reached, and looks again next time', function () {
        $file = serverCopiesOld();
        $file->forceFill(['disk' => 'r2'])->save();
        $this->mock(R2Manager::class, fn ($mock) => $mock->shouldReceive('disk')->andReturn(Mockery::mock(Filesystem::class, fn ($disk) => $disk->shouldReceive('exists')->andThrow(new RuntimeException('R2 is away')))));

        expect(app(ClearServerCopies::class)->handle())->toMatchArray(['left_for_later' => 1, 'removed' => 0])
            ->and(serverCopiesLeft())->toBe([$file->path]);
    });

    it('never calls a copy gone that the server would not let go of', function () {
        $file = serverCopiesOld();
        Storage::disk('r2_test')->put($file->path, Storage::disk('private')->get($file->path));
        $file->forceFill(['disk' => 'r2'])->save();
        $folder = Storage::disk('private')->path(dirname($file->path));
        chmod($folder, 0555);

        try {
            $tally = app(ClearServerCopies::class)->handle();
        } finally {
            chmod($folder, 0755);
        }

        expect($tally)->toMatchArray(['removed' => 0, 'left_for_later' => 1])
            ->and(serverCopiesLeft())->toBe([$file->path]);
    });

    it('never lets one file that cannot be moved keep the others here', function () {
        $stuck = serverCopiesOld();
        $fine = serverCopiesOld();
        $r2 = Storage::disk('r2_test');
        $this->mock(R2Manager::class, fn ($mock) => $mock->shouldReceive('disk')->andReturn(Mockery::mock($r2, fn ($disk) => $disk
            ->shouldReceive('put')->withArgs(fn (string $path) => $path === $stuck->path)->andThrow(new RuntimeException('R2 would not take it')))->makePartial()));

        serverCopiesHourly();

        expect($stuck->refresh()->disk)->toBe('private')
            ->and($fine->refresh()->disk)->toBe('r2')
            ->and(serverCopiesLeft())->toBe([$stuck->path]);
    });

    it('never touches a machine that keeps its own files, or the files Banij came with', function () {
        $file = serverCopiesOld();
        Storage::disk('public')->put('.gitignore', '*');
        config(['uploads.r2_only' => false]);

        expect(app(ClearServerCopies::class)->handle())->toBe([]);

        config(['uploads.r2_only' => true]);
        serverCopiesR2(false);
        expect(app(ClearServerCopies::class)->handle())->toBe([])
            ->and(Artisan::call('storage:migrate-to-r2', ['--mode' => 'clear']))->toBe(0)
            ->and(Storage::disk('private')->exists($file->path))->toBeTrue();

        serverCopiesR2();
        app(ClearServerCopies::class)->handle();
        expect(Storage::disk('public')->exists('.gitignore'))->toBeTrue();
    });
});

it('shows staff where every kind of file is', function () {
    serverCopiesOld();
    serverCopiesR2();
    app(StoreManagedFile::class)->handle(UploadedFile::fake()->image('logo.png'), 'catalog/brands', StorageVisibility::Public, ['image/png'], 1024 * 1024);
    $page = fn () => $this->actingAs(testPlatformStaff(PlatformRole::SuperAdmin))->get(route('admin.storage-settings.index'))->assertOk();

    $page()->assertInertia(fn (Assert $page) => $page
        ->where('files.on_r2', 1)->where('files.on_server', 1)->where('files.copies', null)
        ->where('files.kinds.4', ['kind' => 'support_files', 'on_r2' => 0, 'on_server' => 1])
        ->where('files.kinds.5', ['kind' => 'other_files', 'on_r2' => 1, 'on_server' => 0]));

    serverCopiesHourly();

    $page()->assertInertia(fn (Assert $page) => $page->where('files.on_r2', 2)->where('files.on_server', 0)->where('files.copies.left', 0));
});
