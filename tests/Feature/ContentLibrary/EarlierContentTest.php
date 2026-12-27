<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Catalog\Actions\DeleteProductContent;
use App\Domain\Catalog\Actions\PublishProductContent;
use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Actions\ImportEarlierContent;
use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentLibraryItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Queries\PartnerContentLibrary;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Storage\Models\StoredFile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Content of before D92, copied into releases and items: nothing lost, nothing
 * doubled, nobody told.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('public');
    $this->pants = websiteTestProduct(['name' => 'Cotton Pants']);
    $this->jacket = websiteTestProduct(['name' => 'Denim Jacket']);
});

function earlierFile(string $name, string $mime): StoredFile
{
    Storage::disk('public')->put("content-library/{$name}", $name);

    return StoredFile::query()->create(['purpose' => ContentFiles::PURPOSE, 'disk' => 'public', 'path' => "content-library/{$name}", 'visibility' => 'public', 'mime_type' => $mime, 'size_bytes' => 5, 'is_encrypted' => false]);
}

function earlierItem(string $title, int $daysAgo, array $blocks, Product ...$products): ContentLibraryItem
{
    $item = ContentLibraryItem::create(['title' => $title, 'blocks' => $blocks, 'published_at' => now()->subDays($daysAgo)]);
    $item->products()->attach(array_map(fn (Product $product) => $product->id, $products));

    return $item;
}

it('copies mixed blocks in their order for each product, once, and leaves the earlier rows alone', function () {
    $picture = earlierFile('a.png', 'image/png');
    $clip = earlierFile('b.mp4', 'video/mp4');

    $later = earlierItem('Later', 1, [['type' => 'video', 'file_id' => $clip->public_id, 'caption' => 'Closer']], $this->pants);
    $care = earlierItem('Care guide', 9, [
        ['type' => 'text', 'text' => "Wash cold.\nHang dry."],
        ['type' => 'image', 'file_id' => $picture->public_id, 'alt' => 'Label', 'caption' => 'The label'],
        ['type' => 'video', 'file_id' => $clip->public_id],
        ['type' => 'video', 'url' => 'https://youtu.be/abcdefghijk', 'caption' => 'Watch'],
        ['type' => 'link', 'url' => 'https://example.com', 'label' => 'More'],
        ['type' => 'image', 'file_id' => 'gone'],
    ], $this->pants, $this->jacket);
    earlierItem('Taken down', 3, [['type' => 'text', 'text' => 'x']], $this->pants)->delete();
    $before = DB::table('content_library_items')->orderBy('id')->get();
    $files = StoredFile::query()->count();

    $report = app(ImportEarlierContent::class)->handle();

    expect($report['releases'])->toBe(3)->and($report['items'])->toBe(11)->and($report['missing_files'])->toHaveCount(2);

    $release = ContentRelease::query()->where('product_id', $this->pants->id)->where('legacy_id', $care->id)->sole();

    expect($release->legacy_title)->toBe('Care guide')
        ->and($release->published_at->eq($care->published_at))->toBeTrue()
        ->and($release->items->map->name()->all())->toBe(['Text 01', 'Product Image 01', 'Product Video 01', 'Product Video 02', 'External Link 01'])
        ->and($release->items[1]->review_reason)->toBe(ContentItem::REVIEW_POSTER_OR_IMAGE)
        // What went out later has the later number.
        ->and(ContentRelease::query()->where('legacy_id', $later->id)->sole()->items->sole()->name())->toBe('Product Video 03')
        ->and(StoredFile::query()->count())->toBe($files)
        ->and(DB::table('content_library_items')->orderBy('id')->get())->toEqual($before);

    $again = app(ImportEarlierContent::class)->handle();
    expect($again['releases'])->toBe(0)->and($again['already'])->toBe(3)->and(ContentItem::query()->count())->toBe(11);

    $this->artisan('content-library', ['do' => 'check', '--files' => true])->assertSuccessful();
    $this->artisan('content-library', ['do' => 'undo', '--force' => true])->assertSuccessful();
    expect(ContentRelease::withTrashed()->count())->toBe(0)->and(DB::table('content_library_items')->count())->toBe(3);
    $this->artisan('content-library', ['do' => 'check'])->assertFailed();
});

it('tells nobody of earlier content and never calls it new, and the app reads the blocks it always did', function () {
    $account = websiteTestAccount(1, true, [PackageFeature::PartnerSellingEnabled->value => '1', PackageFeature::ContentLibrary->value => '1']);
    $account->owner->forceFill(['created_at' => now()->subYear()])->save();
    earlierItem('Care guide', 2, [['type' => 'text', 'text' => 'Cold'], ['type' => 'video', 'url' => 'https://youtu.be/abcdefghijk']], $this->pants);

    app(ImportEarlierContent::class)->handle();

    expect($account->owner->notifications()->count())->toBe(0);
    $this->actingAs($account->owner)->get(route('content-library.index'))->assertInertia(fn (Assert $page) => $page
        ->has('products.data', 1)->where('new_count', 0)->where('products.data.0.new_count', 0));

    $releases = app(PartnerContentLibrary::class)->releasesOf($this->pants);
    expect($releases[0]['title'])->toBe('Care guide')
        ->and($releases[0]['blocks'][0])->toBe(['type' => 'text', 'text' => 'Cold'])
        ->and($releases[0]['blocks'][1]['embed_url'])->toBe('https://www.youtube-nocookie.com/embed/abcdefghijk');
});

it('shows an update of a product\'s own page in the library while it is there', function () {
    $staff = testPlatformStaff(PlatformRole::ProductManager);
    $update = app(PublishProductContent::class)->handle($staff, $this->pants, 'New colours', 'Blue is in.', UploadedFile::fake()->image('blue.png', 20, 20), null);

    expect(ContentRelease::query()->sole()->items->map->name()->all())->toBe(['Text 01', 'Product Image 01'])
        ->and(app(PartnerContentLibrary::class)->releasesOf($this->pants, withUpdates: false))->toBe([]);

    app(DeleteProductContent::class)->handle($staff, $update);
    expect(ContentItem::withTrashed()->count())->toBe(0)->and(StoredFile::query()->count())->toBe(0);
});
