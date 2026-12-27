<?php

use App\Domain\Catalog\Enums\PackageScope;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Actions\ClearUnusedContentFiles;
use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Jobs\BuildContentArchive;
use App\Domain\ContentLibrary\Models\ContentArchive;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Support\ContentNumbers;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Storage\Models\StoredFile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The Partner's Content Library (D90, D92): the Products it may use that have
 * content, each once, and seeing and saving what is in them.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('public');
    // However full the disk of the machine these run on is.
    config(['content_library.archives.spare_megabytes' => 0]);

    $this->account = websiteTestAccount(1, true, [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::WholesaleEnabled->value => '1',
        PackageFeature::ContentLibrary->value => '1',
    ]);
    $this->account->owner->forceFill(['created_at' => now()->subYear()])->save();
    $this->pants = websiteTestProduct(['name' => 'Cotton Pants', 'sku' => 'BPC-PANTS']);
    $this->jacket = websiteTestProduct(['name' => 'Denim Jacket', 'sku' => 'BPC-JACKET']);
});

/**
 * A release that is out, `$daysAgo` days ago.
 *
 * @param  list<array{0: ContentType, 1: string|null}>  $contents  each a type, and a file's mime type or null for a text
 */
function partnerRelease(Product $product, int $daysAgo, array $contents, ContentStatus $status = ContentStatus::Published): ContentRelease
{
    $at = now()->subDays($daysAgo);

    return DB::transaction(function () use ($product, $at, $contents, $status) {
        $release = ContentRelease::create(['product_id' => $product->id, 'status' => $status, 'published_at' => $at, 'scheduled_at' => $at]);

        foreach ($contents as $place => [$type, $mime]) {
            $file = null;

            if ($mime !== null && $mime !== 'link') {
                $path = 'content-library/'.Str::random(20).'.'.['video/mp4' => 'mp4', 'image/png' => 'png'][$mime];
                Storage::disk('public')->put($path, "file {$place}");
                $file = StoredFile::query()->create(['purpose' => ContentFiles::PURPOSE, 'disk' => 'public', 'path' => $path, 'visibility' => 'public', 'mime_type' => $mime, 'size_bytes' => 6, 'is_encrypted' => false]);
            }

            ContentItem::create([
                'product_id' => $product->id, 'content_release_id' => $release->id, 'type' => $type,
                'serial' => app(ContentNumbers::class)->next($product->id, $type)[0],
                'status' => $status, 'published_at' => $at, 'sort_order' => $place,
                'stored_file_id' => $file?->id,
                'body' => $mime === null ? 'গরম কাপড়' : null,
                'url' => $mime === 'link' ? 'https://example.com' : null,
            ]);
        }

        return $release;
    });
}

$video = [ContentType::ProductVideo, 'video/mp4'];
$poster = [ContentType::ProductPoster, 'image/png'];
$text = [ContentType::AdCopy, null];

it('lists each product once, the newest release first, with what it has', function () use ($video, $poster) {
    partnerRelease($this->pants, 5, [$video, $video]);
    partnerRelease($this->jacket, 3, [$poster]);
    partnerRelease($this->pants, 1, [$poster]);

    $this->actingAs($this->account->owner)->get(route('content-library.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('content-library/index')
        ->has('products.data', 2)
        ->where('products.data.0.bpc', 'BPC-PANTS')
        ->where('products.data.0.counts', ['videos' => 2, 'posters' => 1])
        ->where('products.data.0.new_count', 3)
        ->where('products.data.1.bpc', 'BPC-JACKET')
        ->where('new_count', 4));
});

it('finds, narrows and sorts', function () use ($video, $poster) {
    partnerRelease($this->pants, 5, [$video, $video]);
    partnerRelease($this->jacket, 1, [$poster]);
    $this->actingAs($this->account->owner);

    $rows = fn (array $query) => collect($this->get(route('content-library.index', $query))->viewData('page')['props']['products']['data'])->pluck('bpc')->all();

    expect($rows(['search' => 'denim']))->toBe(['BPC-JACKET'])
        ->and($rows(['search' => 'pc-pan']))->toBe(['BPC-PANTS'])
        ->and($rows(['group' => 'videos']))->toBe(['BPC-PANTS'])
        ->and($rows(['sort' => 'oldest']))->toBe(['BPC-PANTS', 'BPC-JACKET'])
        ->and($rows(['sort' => 'name_desc']))->toBe(['BPC-JACKET', 'BPC-PANTS'])
        ->and($rows(['sort' => 'most']))->toBe(['BPC-PANTS', 'BPC-JACKET'])
        ->and($rows(['from' => now()->subDays(2)->format('Y-m-d')]))->toBe(['BPC-JACKET']);
});

it('opens a product on a page of its own, release by release, each in the order of its numbers', function () use ($video, $poster) {
    partnerRelease($this->pants, 5, [$video, $video]);
    $second = partnerRelease($this->pants, 1, [$poster, $video, $poster]);

    $this->actingAs($this->account->owner)->get(route('content-library.show', $this->pants->slug))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('content-library/show')
        ->where('product.bpc', 'BPC-PANTS')
        ->where('product.new_count', 5)
        ->where('contents.data', fn ($rows) => collect($rows)->pluck('name')->all() === ['Product Video 03', 'Product Poster 01', 'Product Poster 02', 'Product Video 01', 'Product Video 02'])
        ->where("contents.releases.{$second->public_id}.number", 2)
        ->where("contents.releases.{$second->public_id}.contents", '1 video and 2 posters')
        ->where("contents.releases.{$second->public_id}.latest", true)
        ->has('contents.releases', 2)
        ->missing('contents.data.0.url'));
});

it('sends more of a long page, and one type of it', function () use ($video, $poster) {
    partnerRelease($this->pants, 5, array_fill(0, 52, $video));
    partnerRelease($this->pants, 1, [$poster]);
    $this->actingAs($this->account->owner);

    $this->getJson(route('content-library.products.items', $this->pants->slug))->assertJsonCount(50, 'data')->assertJsonPath('total', 53)->assertJsonPath('next', 2);
    $this->getJson(route('content-library.products.items', [$this->pants->slug, 'page' => 2]))->assertJsonCount(3, 'data')->assertJsonPath('next', null);
    $this->getJson(route('content-library.products.items', [$this->pants->slug, 'group' => 'posters']))->assertJsonCount(1, 'data')->assertJsonCount(1, 'releases');
});

it('keeps a release\'s number when one before it is taken down', function () use ($video) {
    partnerRelease($this->pants, 5, [$video], ContentStatus::Unpublished);
    $second = partnerRelease($this->pants, 1, [$video]);

    $this->actingAs($this->account->owner)->get(route('content-library.show', $this->pants->slug))
        ->assertInertia(fn (Assert $page) => $page->has('contents.releases', 1)->where("contents.releases.{$second->public_id}.number", 2));
});

it('shows nothing that is not out', function (ContentStatus $status) use ($video) {
    $item = partnerRelease($this->pants, 0, [$video], $status)->items->sole();
    $this->actingAs($this->account->owner);

    $this->get(route('content-library.index'))->assertInertia(fn (Assert $page) => $page->has('products.data', 0)->where('new_count', 0));
    $this->getJson(route('content-library.products.items', $this->pants->slug))->assertNotFound();
    $this->getJson(route('content-library.items.show', $item->public_id))->assertNotFound();
    $this->get(route('content-library.items.download', $item->public_id))->assertNotFound();
})->with([ContentStatus::Draft, ContentStatus::Scheduled, ContentStatus::Unpublished]);

it('gives nothing of a product the account may not use, whatever id is asked for', function (array $change) use ($video) {
    $item = partnerRelease($this->pants, 1, [$video])->items->sole();
    $this->actingAs($this->account->owner);
    $archive = $this->postJson(route('content-library.products.archives.store', $this->pants->slug))->assertAccepted()->json('id');

    $this->pants->forceFill($change)->save();

    $this->get(route('content-library.index'))->assertInertia(fn (Assert $page) => $page->has('products.data', 0));
    $this->get(route('content-library.show', $this->pants->slug))->assertNotFound();
    $this->getJson(route('content-library.items.show', $item->public_id))->assertNotFound();
    $this->get(route('content-library.items.download', $item->public_id))->assertNotFound();
    $this->postJson(route('content-library.products.archives.store', $this->pants->slug))->assertNotFound();
    $this->getJson(route('content-library.archives.show', $archive))->assertNotFound();
    $this->get(route('content-library.archives.download', $archive))->assertNotFound();
})->with([
    'another package\'s' => [['package_scope' => PackageScope::SelectedPackages]],
    'on no channel' => [['partner_selling_status' => ProductStatus::PartnerSellingDisabled, 'wholesale_status' => ProductStatus::WholesaleDisabled]],
]);

it('counts an item as seen when it is opened, saved or copied, and not before', function () use ($video, $text) {
    [$first, $second, $third, $fourth] = partnerRelease($this->pants, 1, [$video, $video, $text, $video])->items->all();
    $this->actingAs($this->account->owner);
    $new = fn () => $this->get(route('content-library.index'))->viewData('page')['props']['new_count'];

    expect($new())->toBe(4);
    $this->getJson(route('content-library.items.show', $first->public_id))->assertOk()->assertJsonPath('filename', 'Cotton-Pants-Product-Video-01.mp4');
    expect($new())->toBe(3);
    $this->get(route('content-library.items.download', $second->public_id))->assertOk();
    $this->postJson(route('content-library.items.seen', $third->public_id))->assertOk();
    expect($new())->toBe(1);

    $this->postJson(route('content-library.read-all'))->assertOk();
    expect($new())->toBe(0)->and($fourth->refresh()->downloads_count)->toBe(0)->and($second->refresh()->downloads_count)->toBe(1);

    // Another person of another account still has all four.
    $other = websiteTestAccount(1, true, [PackageFeature::PartnerSellingEnabled->value => '1', PackageFeature::ContentLibrary->value => '1'])->owner;
    $other->forceFill(['created_at' => now()->subYear()])->save();
    $this->actingAs($other)->get(route('content-library.index'))->assertInertia(fn (Assert $page) => $page->where('new_count', 4));
});

it('saves a file under the product\'s name of today, and a text as TXT', function () use ($video, $text) {
    [$clip, $words] = partnerRelease($this->pants, 1, [$video, $text])->items->all();
    $this->pants->forceFill(['name' => 'সুতি প্যান্ট / XL'])->save();
    $this->actingAs($this->account->owner);

    $saved = $this->get(route('content-library.items.download', $clip->public_id))->assertOk();
    expect($saved->headers->get('Content-Disposition'))->toContain("filename*=utf-8''".rawurlencode('সুতি-প্যান্ট-XL-Product-Video-01.mp4'))
        ->and($saved->streamedContent())->toBe('file 0');

    expect($this->get(route('content-library.items.download', $words->public_id))->getContent())->toContain('গরম কাপড়');
});

it('says so, and counts nothing, when a file is not there', function () use ($video) {
    $item = partnerRelease($this->pants, 1, [$video])->items->sole();
    Storage::disk('public')->delete($item->file->path);

    $this->actingAs($this->account->owner)->from(route('content-library.index'))->get(route('content-library.items.download', $item->public_id))
        ->assertRedirect(route('content-library.index'));

    expect($item->refresh()->downloads_count)->toBe(0);
});

describe('a ZIP', function () use ($video, $poster, $text) {
    it('holds everything in folders, leaves links out, and is made once for everybody', function () use ($video, $poster, $text) {
        partnerRelease($this->pants, 1, [$video, $video, $poster, $text, [ContentType::ExternalLink, 'link']]);
        $this->actingAs($this->account->owner);

        $state = $this->postJson(route('content-library.products.archives.store', $this->pants->slug))->assertAccepted()->json();
        expect($state)->toMatchArray(['status' => 'ready', 'percent' => 100, 'files' => 4, 'skipped' => []]);

        $saved = $this->get(route('content-library.archives.download', $state['id']))->assertOk();
        expect($saved->headers->get('Content-Disposition'))->toContain('Cotton-Pants-Content.zip');

        $path = (string) tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, $saved->streamedContent());
        $zip = new ZipArchive;
        expect($zip->open($path, ZipArchive::CHECKCONS))->toBeTrue();
        $names = array_map(fn (int $i) => $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
        unlink($path);

        expect($names)->toEqualCanonicalizing([
            'Videos/Cotton-Pants-Product-Video-01.mp4', 'Videos/Cotton-Pants-Product-Video-02.mp4',
            'Posters/Cotton-Pants-Product-Poster-01.png', 'Ad Copies/Cotton-Pants-Ad-Copy-01.txt',
        ]);

        $this->postJson(route('content-library.products.archives.store', $this->pants->slug))->assertJsonPath('id', $state['id']);
        expect(DB::table('content_downloads')->where('kind', 'archive')->count())->toBe(4);
    });

    it('holds one type, or only the ones chosen', function () use ($video, $poster) {
        [$first] = partnerRelease($this->pants, 1, [$video, $video, $poster])->items->all();
        $elsewhere = partnerRelease($this->jacket, 1, [$video])->items->sole();
        $this->actingAs($this->account->owner);

        $this->postJson(route('content-library.products.archives.store', $this->pants->slug), ['group' => 'videos'])->assertJsonPath('files', 2);
        // Another product's item is not in it, though its id was sent.
        $this->postJson(route('content-library.products.archives.store', $this->pants->slug), ['ids' => [$first->public_id, $elsewhere->public_id]])->assertJsonPath('files', 1);
        $this->postJson(route('content-library.products.archives.store', $this->pants->slug), ['group' => 'documents'])->assertUnprocessable();
    });

    it('holds one release', function () use ($video, $poster) {
        partnerRelease($this->pants, 5, [$video]);
        $release = partnerRelease($this->pants, 1, [$video, $poster]);
        $this->actingAs($this->account->owner);

        $this->postJson(route('content-library.products.archives.store', $this->pants->slug), ['release' => $release->public_id])->assertJsonPath('files', 2);
        $this->postJson(route('content-library.products.archives.store', $this->pants->slug), ['release' => 'nothing'])->assertUnprocessable();
    });

    it('names a file it had to leave out, and is swept when its time is up', function () use ($video) {
        [$first] = partnerRelease($this->pants, 1, [$video, $video])->items->all();
        Storage::disk('public')->delete($first->file->path);
        $this->actingAs($this->account->owner);

        $this->postJson(route('content-library.products.archives.store', $this->pants->slug))
            ->assertJsonPath('status', 'ready')->assertJsonPath('skipped', ['Product Video 01']);

        $kept = ContentArchive::query()->sole()->file;
        $this->travel(2)->days();

        expect(app(ClearUnusedContentFiles::class)->handle()['archives'])->toBe(1)
            ->and(Storage::disk('public')->exists($kept->path))->toBeFalse();
    });

    it('says so, and leaves the server its room, when there is none for it', function () use ($video) {
        partnerRelease($this->pants, 1, [$video]);
        config(['content_library.archives.spare_megabytes' => PHP_INT_MAX >> 21]);

        $this->actingAs($this->account->owner)->postJson(route('content-library.products.archives.store', $this->pants->slug))
            ->assertJsonPath('status', 'failed')->assertJsonPath('failure', __('content_library.archive.failure.no_room'));
    });

    it('goes on in a later turn from where it stopped', function () use ($video) {
        partnerRelease($this->pants, 1, [$video, $video, $video]);
        config(['content_library.archives.seconds_per_turn' => 0]);
        $this->actingAs($this->account->owner);

        $id = $this->postJson(route('content-library.products.archives.store', $this->pants->slug))->assertJsonPath('status', 'preparing')->json('id');
        $archive = ContentArchive::query()->where('public_id', $id)->sole();

        foreach (range(1, 2) as $_) {
            app()->call([new BuildContentArchive($archive->id), 'handle']);
        }

        expect($archive->refresh()->status)->toBe('ready')->and($archive->skipped)->toBe([]);
        $path = Storage::disk('public')->path($archive->file->path);
        $zip = new ZipArchive;
        expect($zip->open($path, ZipArchive::CHECKCONS))->toBeTrue()->and($zip->numFiles)->toBe(3)->and($zip->getFromIndex(2))->toBe('file 2');
    });
});

it('adds nothing to the product\'s own page', function () use ($video) {
    partnerRelease($this->pants, 1, [$video, $video]);

    $this->actingAs($this->account->owner)->get(route('catalog.show', $this->pants->slug))
        ->assertInertia(fn (Assert $page) => $page->missing('library_count')->missing('library_content'));
});

it('asks for a sign-in', function () {
    $this->get(route('content-library.index'))->assertRedirect(route('login'));
});

it('opens a large library as fast as a small one', function () use ($video) {
    foreach (range(1, 30) as $n) {
        partnerRelease(websiteTestProduct(['name' => "Bulk {$n}"]), $n, [$video, $video]);
    }
    $this->actingAs($this->account->owner);
    $this->get(route('content-library.index'));

    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->get(route('content-library.index', ['per_page' => 25]))->assertInertia(fn (Assert $page) => $page->has('products.data', 25)->where('products.total', 30));

    // None asked once for each product.
    $repeated = collect(DB::getQueryLog())->countBy('query')->filter(fn (int $times) => $times > 5);
    expect($repeated->all())->toBe([]);
});
