<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Actions\ClearUnusedContentFiles;
use App\Domain\ContentLibrary\Actions\PublishDueReleases;
use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Support\ContentNumbers;
use App\Domain\Notification\Queries\RecentNotifications;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Storage\Models\StoredFile;
use App\Support\Media\ImageCompressor;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Putting product content into the Content Library (D92): files, words and links
 * released together for one Product, named and numbered by Banij itself.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('public');

    $this->staff = testPlatformStaff(PlatformRole::ContentManager);
    $this->product = websiteTestProduct(['name' => 'Mini Sewing Machine', 'sku' => 'BPC-SEW']);
    $this->other = websiteTestProduct(['name' => 'Room Heater', 'sku' => 'BPC-HEAT']);
});

/** An upload that waits for a release to name it. */
function contentUpload(string $mime = 'video/mp4', string $bytes = 'bytes'): StoredFile
{
    $extension = ['video/mp4' => 'mp4', 'image/webp' => 'webp', 'image/png' => 'png', 'application/pdf' => 'pdf'][$mime];
    $path = 'content-library/'.Str::random(32).'.'.$extension;
    Storage::disk('public')->put($path, $bytes);

    return StoredFile::query()->create([
        'purpose' => ContentFiles::PURPOSE, 'disk' => 'public', 'path' => $path, 'visibility' => 'public',
        'mime_type' => $mime, 'size_bytes' => strlen($bytes), 'checksum' => hash('sha256', $bytes), 'is_encrypted' => false,
    ]);
}

/** @return array<string, mixed> */
function contentFileItem(string $type = 'product_video', string $mime = 'video/mp4'): array
{
    return ['type' => $type, 'file_id' => contentUpload($mime)->public_id, 'original_name' => 'clip.mp4'];
}

/** @param list<array<string, mixed>> $items */
function contentRelease(array $items, array $overrides = []): array
{
    return ['product_ids' => [test()->product->public_id], 'action' => 'publish', 'items' => $items, ...$overrides];
}

/** @return list<string> */
function contentNames(Product $product): array
{
    return ContentItem::query()->where('product_id', $product->id)->orderBy('type')->orderBy('serial')->get()->map->name()->all();
}

describe('publishing', function () {
    it('publishes files, words and links as one release, named by type and number, with no title asked', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([
            contentFileItem(), contentFileItem(), [...contentFileItem('product_poster', 'image/webp'), 'alt' => 'A red poster', 'description' => 'Print it'],
            ['type' => 'ad_copy', 'body' => "আজই কিনুন।\nFree delivery."],
            ['type' => 'external_link', 'url' => 'https://example.com/guide'],
        ]))->assertSessionHasNoErrors()
            // Straight to the Product, at the release it just got.
            ->assertRedirect(route('admin.content-library.products.show', ['product' => $this->product->public_id, 'release' => ContentRelease::query()->sole()->public_id]));

        $release = ContentRelease::query()->sole();

        expect($release->status)->toBe(ContentStatus::Published)
            ->and(contentNames($this->product))->toBe(['Ad Copy 01', 'External Link 01', 'Product Poster 01', 'Product Video 01', 'Product Video 02'])
            ->and(ContentItem::query()->where('type', 'product_poster')->sole()->only(['alt', 'description']))->toBe(['alt' => 'A red poster', 'description' => '<p>Print it</p>'])
            ->and(ContentItem::query()->where('type', 'ad_copy')->value('body'))->toBe("আজই কিনুন।\nFree delivery.");
    });

    it('goes on from the last number, for each product and type on its own', function () {
        $post = fn (array $items, array $more = []) => $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease($items, $more))->assertSessionHasNoErrors();

        $post([contentFileItem(), contentFileItem(), contentFileItem()]);
        $post([contentFileItem()], ['product_ids' => [$this->other->public_id]]);
        $post([contentFileItem(), contentFileItem('promotional_video')]);

        expect(contentNames($this->product))->toBe(['Product Video 01', 'Product Video 02', 'Product Video 03', 'Product Video 04', 'Promotional Video 01'])
            ->and(contentNames($this->other))->toBe(['Product Video 01']);
    });

    it('counts past 99', function () {
        DB::transaction(fn () => app(ContentNumbers::class)->next($this->product->id, ContentType::ProductVideo, 99));
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem()]));

        expect(contentNames($this->product))->toBe(['Product Video 100']);
    });

    it('makes one release of one press, however often it is sent', function () {
        $payload = contentRelease([contentFileItem()], ['request_key' => (string) Str::uuid()]);

        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('admin.content-library.releases.store'), $payload)->assertSessionHasNoErrors();

        expect(ContentRelease::query()->count())->toBe(1)->and(contentNames($this->product))->toBe(['Product Video 01']);
    });

    it('refuses what it cannot publish, and saves none of it', function (Closure $payload, string $field) {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), $payload())->assertSessionHasErrors($field);

        expect(ContentRelease::query()->count())->toBe(0);
    })->with([
        'no product' => [fn () => contentRelease([contentFileItem()], ['product_ids' => []]), 'product_ids'],
        'nothing in it' => [fn () => contentRelease([]), 'items'],
        'a script for a link' => [fn () => contentRelease([['type' => 'external_link', 'url' => 'javascript:alert(1)']]), 'items'],
        'a video called a poster' => [fn () => contentRelease([contentFileItem('product_poster')]), 'items'],
        'a file that is not the library\'s' => [fn () => contentRelease([['type' => 'product_video', 'file_id' => tap(contentUpload())->update(['purpose' => 'kyc'])->public_id]]), 'items'],
        'a time gone by' => [fn () => contentRelease([contentFileItem()], ['action' => 'schedule', 'scheduled_at' => now()->subHour()->toIso8601String()]), 'items'],
    ]);

    it('lets no two releases take the same upload', function () {
        $item = contentFileItem();

        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([$item]))->assertSessionHasNoErrors();
        $this->post(route('admin.content-library.releases.store'), contentRelease([$item]))->assertSessionHasErrors('items');
    });
});

describe('several products at once', function () {
    beforeEach(fn () => $this->both = ['product_ids' => [$this->product->public_id, $this->other->public_id]]);

    it('gives each its own release and its own numbers, of the same files, once a press', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem()]));
        $payload = contentRelease([contentFileItem(), ['type' => 'ad_copy', 'body' => 'Buy']], [...$this->both, 'request_key' => (string) Str::uuid()]);

        $this->post(route('admin.content-library.releases.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('admin.content-library.releases.store'), $payload)->assertSessionHasNoErrors();

        expect(contentNames($this->product))->toBe(['Ad Copy 01', 'Product Video 01', 'Product Video 02'])
            ->and(contentNames($this->other))->toBe(['Ad Copy 01', 'Product Video 01'])
            ->and(StoredFile::query()->count())->toBe(2);
    });

    it('saves none when one of them cannot be', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem()], ['product_ids' => [$this->product->public_id, 'gone']]))
            ->assertSessionHasErrors();

        expect(ContentRelease::query()->count())->toBe(0);
    });

    it('keeps a draft for each, changed and published on its own', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem()], [...$this->both, 'action' => 'draft']))->assertSessionHasNoErrors();
        [$first, $second] = ContentRelease::query()->orderBy('id')->get()->all();
        $item = $first->items->sole();

        $this->patch(route('admin.content-library.releases.update', $first->public_id), contentRelease([
            ['id' => $item->public_id, 'type' => 'promotional_video', 'file_id' => $item->file->public_id],
        ]))->assertSessionHasNoErrors();

        expect(contentNames($this->product))->toBe(['Promotional Video 01'])
            ->and($second->refresh()->status)->toBe(ContentStatus::Draft);
    });

    it('tells an owner once, and how many more products there are', function () {
        $owner = websiteTestAccount(1, true, [PackageFeature::PartnerSellingEnabled->value => '1'])->owner;
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem()], $this->both));

        expect($owner->notifications()->count())->toBe(1)
            ->and(app(RecentNotifications::class)->forUser($owner)[0]->description)->toBe('1 video has been released for Mini Sewing Machine and 1 more product.');
    });
});

describe('drafts and schedules', function () {
    it('keeps a draft to staff, unnumbered, until it is published', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem(), contentFileItem()], ['action' => 'draft']))
            ->assertRedirect(route('admin.content-library.releases.edit', ContentRelease::query()->sole()->public_id));

        $release = ContentRelease::query()->sole();
        [$first, $second] = $release->items->all();

        expect($first->serial)->toBeNull();

        $this->get(route('admin.content-library.releases.edit', $release->public_id))
            ->assertInertia(fn (Assert $page) => $page->component('admin/content-library/form')->has('release.items', 2));

        // The second first, the first left out, and a text added.
        $this->patch(route('admin.content-library.releases.update', $release->public_id), contentRelease([
            ['id' => $second->public_id, 'type' => 'promotional_video', 'file_id' => $second->file->public_id],
            ['type' => 'caption', 'body' => 'Hello'],
        ]))->assertSessionHasNoErrors();

        expect(contentNames($this->product))->toBe(['Caption 01', 'Promotional Video 01'])
            ->and($release->refresh()->status)->toBe(ContentStatus::Published);

        // Never a draft again.
        expect(fn () => $release->transitionTo(ContentStatus::Draft))->toThrow(IllegalStateTransition::class);

        // Out now: its form is closed.
        $this->get(route('admin.content-library.releases.edit', $release->public_id))->assertNotFound();
        $this->patch(route('admin.content-library.releases.update', $release->public_id), contentRelease([contentFileItem()]))->assertSessionHasErrors('items');
    });

    it('sends a scheduled release out when its time comes, once', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem()], [
            'action' => 'schedule', 'scheduled_at' => now()->addHours(2)->toIso8601String(),
        ]))->assertSessionHasNoErrors();

        expect(app(PublishDueReleases::class)->handle())->toBe(0)
            ->and(ContentItem::query()->sole()->status)->toBe(ContentStatus::Scheduled);

        $this->travel(3)->hours();

        expect(app(PublishDueReleases::class)->handle())->toBe(1)
            ->and(app(PublishDueReleases::class)->handle())->toBe(0)
            ->and(contentNames($this->product))->toBe(['Product Video 01']);
    });
});

describe('telling Partners', function () {
    it('tells each eligible owner once for the whole release, and nobody of a draft', function () {
        $features = [PackageFeature::PartnerSellingEnabled->value => '1', PackageFeature::WholesaleEnabled->value => '1'];
        $owner = websiteTestAccount(1, true, $features)->owner;
        $without = websiteTestAccount(1, true, array_map(fn () => '0', $features))->owner;

        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem()], ['action' => 'draft']));
        expect($owner->notifications()->count())->toBe(0);

        $this->post(route('admin.content-library.releases.store'), contentRelease([
            contentFileItem(), contentFileItem(), contentFileItem('product_poster', 'image/png'),
        ]));

        expect($owner->notifications()->count())->toBe(1)->and($without->notifications()->count())->toBe(0);

        $bell = app(RecentNotifications::class)->forUser($owner)[0];

        expect($bell->description)->toBe('2 videos and 1 poster have been released for Mini Sewing Machine.')
            ->and($bell->href)->toContain('/content-library/'.$this->product->slug.'?release=');

        // Taken down and put back: no news.
        $release = ContentRelease::query()->latest('id')->first();
        $this->postJson(route('admin.content-library.releases.unpublish', $release->public_id))->assertOk();
        $this->postJson(route('admin.content-library.releases.publish', $release->public_id))->assertOk();

        expect($owner->notifications()->count())->toBe(1);
    });

    it('stays quiet when staff ask it to', function () {
        $owner = websiteTestAccount(1, true, [PackageFeature::PartnerSellingEnabled->value => '1'])->owner;
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem()], ['notify_partners' => false]));

        expect($owner->notifications()->count())->toBe(0);
    });
});

describe('changing what is out', function () {
    it('changes the type of many at once: the next numbers of the new type, no gap in the old one', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([
            contentFileItem('product_image', 'image/png'), contentFileItem('product_image', 'image/png'), contentFileItem('product_poster', 'image/png'),
        ]));
        $images = ContentItem::query()->where('type', 'product_image')->pluck('public_id')->all();

        $this->patchJson(route('admin.content-library.items.many'), ['ids' => $images, 'do' => 'type', 'type' => 'product_poster'])
            ->assertOk()->assertJsonPath('changed', 2);
        $this->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem('product_image', 'image/png')]));

        expect(contentNames($this->product))->toBe(['Product Image 01', 'Product Poster 01', 'Product Poster 02', 'Product Poster 03']);

        $this->patchJson(route('admin.content-library.items.many'), ['ids' => $images, 'do' => 'type', 'type' => 'product_video'])->assertUnprocessable();
    });

    it('replaces a file and keeps the item, its number and its date', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem()]));
        $item = ContentItem::query()->sole();
        $new = contentUpload('video/mp4', 'better');

        $this->patchJson(route('admin.content-library.items.update', $item->public_id), ['file_id' => $new->public_id])
            ->assertOk()->assertJsonPath('item.name', 'Product Video 01');
        $this->patchJson(route('admin.content-library.items.update', $item->public_id), ['file_id' => contentUpload('image/png')->public_id])->assertUnprocessable();

        $after = $item->fresh();
        expect($after->stored_file_id)->toBe($new->id)->and($after->published_at->eq($item->published_at))->toBeTrue();
    });

    it('takes items down and puts them back under the same number', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem()]));
        $item = ContentItem::query()->sole();

        $this->patchJson(route('admin.content-library.items.many'), ['ids' => [$item->public_id], 'do' => 'unpublish'])->assertOk();
        expect($item->refresh()->status)->toBe(ContentStatus::Unpublished)->and($item->release->status)->toBe(ContentStatus::Unpublished);

        $this->patchJson(route('admin.content-library.items.many'), ['ids' => [$item->public_id], 'do' => 'publish'])->assertOk();
        expect($item->refresh()->status)->toBe(ContentStatus::Published)->and($item->serial)->toBe(1);
    });

    it('counts a link to a video with the videos, and gives it and a file a title and a description', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([
            ['type' => 'product_video', 'url' => 'https://youtu.be/abcdefghijk', 'label' => 'Sew at home', 'description' => '<h3 onclick="x()">Small</h3><ul><li><p>Strong</p></li><li><p>Quiet</p></li></ul><script>alert(1)</script>'],
            contentFileItem('product_image', 'image/png'),
        ]))->assertSessionHasNoErrors();

        [$video, $picture] = ContentItem::query()->orderBy('sort_order')->get();
        expect($video->name())->toBe('Product Video 01')->and($video->type->group()->value)->toBe('videos')
            ->and($video->label)->toBe('Sew at home')->and($video->description)->toBe('<h3>Small</h3><ul><li><p>Strong</p></li><li><p>Quiet</p></li></ul>');

        // Laid out to read, and the words alone to post.
        $this->getJson(route('admin.content-library.items.show', $video->public_id))
            ->assertJsonPath('title', 'Sew at home')->assertJsonPath('description', $video->description)
            ->assertJsonPath('description_text', "Small\n\n• Strong\n• Quiet");

        $this->patchJson(route('admin.content-library.items.update', $picture->public_id), ['label' => 'Front view', 'description' => 'On a table.'])->assertOk();
        expect($picture->refresh()->label)->toBe('Front view')->and($picture->description)->toBe('<p>On a table.</p>')->and($picture->stored_file_id)->not->toBeNull();
    });

    it('deletes only what is unpublished, one item or a whole release', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem(), contentFileItem()]));
        [$first, $second] = ContentItem::query()->orderBy('id')->get();
        $many = fn (string $do, ContentItem ...$items) => $this->patchJson(route('admin.content-library.items.many'), ['ids' => array_map(fn (ContentItem $item) => $item->public_id, $items), 'do' => $do]);
        $release = route('admin.content-library.releases.destroy', $first->release->public_id);

        $many('delete', $first)->assertUnprocessable()->assertJsonValidationErrors(['ids' => __('content_library.errors.unpublish_first')]);
        $this->deleteJson($release)->assertUnprocessable()->assertJsonValidationErrors(['release' => __('content_library.errors.unpublish_first')]);

        // One of them is still out: neither goes.
        $many('unpublish', $first)->assertOk();
        $many('delete', $first, $second)->assertUnprocessable();
        expect(ContentItem::query()->count())->toBe(2);

        $many('delete', $first)->assertOk();
        $many('unpublish', $second)->assertOk();
        $this->deleteJson($release)->assertOk();
        expect(ContentItem::query()->count())->toBe(0)->and(ContentRelease::query()->count())->toBe(0);
    });

    it('counts releases and names without the deleted, the ones after moving up', function () {
        $this->actingAs($this->staff);
        $release = fn () => $this->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem(), contentFileItem('product_image', 'image/png')]))->assertSessionHasNoErrors();
        $remove = function (ContentRelease $gone) {
            $this->postJson(route('admin.content-library.releases.unpublish', $gone->public_id))->assertOk();
            $this->deleteJson(route('admin.content-library.releases.destroy', $gone->public_id))->assertOk();
        };
        $numbers = fn () => array_values(ContentRelease::numbersFor($this->product->id));

        foreach (range(1, 3) as $_) {
            $release();
        }

        [$first, $second, $third] = ContentRelease::query()->orderBy('id')->get();
        $remove($second);

        expect($numbers())->toBe([1, 2])->and(ContentRelease::numbersFor($this->product->id)[$third->id])->toBe(2)
            ->and($third->items->map->name()->all())->toBe(['Product Video 02', 'Product Image 02']);

        $release();
        expect($numbers())->toBe([1, 2, 3])
            ->and(contentNames($this->product))->toBe(['Product Image 01', 'Product Image 02', 'Product Image 03', 'Product Video 01', 'Product Video 02', 'Product Video 03']);

        // One picture of the first release, by itself.
        $picture = $first->items->last()->public_id;
        foreach (['unpublish', 'delete'] as $do) {
            $this->patchJson(route('admin.content-library.items.many'), ['ids' => [$picture], 'do' => $do])->assertOk();
        }
        expect(contentNames($this->product))->toBe(['Product Image 01', 'Product Image 02', 'Product Video 01', 'Product Video 02', 'Product Video 03']);

        // Nothing left: the next is the first again.
        ContentRelease::query()->get()->each($remove);
        $release();
        expect($numbers())->toBe([1])->and(contentNames($this->product))->toBe(['Product Image 01', 'Product Video 01']);
    });

    it('rewrites a text and refuses to empty it', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([['type' => 'ad_copy', 'body' => 'Old']]));
        $item = ContentItem::query()->sole();

        $this->patchJson(route('admin.content-library.items.update', $item->public_id), ['body' => 'নতুন'])->assertOk();
        $this->patchJson(route('admin.content-library.items.update', $item->public_id), ['body' => '  '])->assertUnprocessable();

        expect($item->refresh()->body)->toBe('নতুন');
    });
});

describe('uploads', function () {
    it('keeps a picture exactly as it was sent, over 2 MB too', function () {
        $picture = UploadedFile::fake()->image('poster.png', 900, 900);
        // Made larger than what every other form shrinks, and still a picture.
        file_put_contents($picture->getRealPath(), random_bytes(ImageCompressor::TARGET_BYTES), FILE_APPEND);
        $sent = hash_file('sha256', $picture->getRealPath());

        $answer = $this->actingAs($this->staff)->postJson(route('admin.content-library.uploads.store'), [
            'file' => $picture, 'thumbnail' => UploadedFile::fake()->image('small.jpg', 60, 60),
        ])->assertCreated()->json();

        expect(StoredFile::query()->where('public_id', $answer['id'])->value('checksum'))->toBe($sent)
            ->and($answer['thumbnail_id'])->not->toBeNull();
    });

    it('judges a file by its bytes, and says when the product has it already', function () {
        $this->actingAs($this->staff)
            ->postJson(route('admin.content-library.uploads.store'), ['file' => UploadedFile::fake()->createWithContent('clip.mp4', '<?php echo 1;')])
            ->assertUnprocessable()->assertJsonValidationErrors('file');

        $picture = UploadedFile::fake()->image('same.png', 30, 30);
        $first = $this->postJson(route('admin.content-library.uploads.store'), ['file' => $picture])->json('id');
        $this->post(route('admin.content-library.releases.store'), contentRelease([['type' => 'product_image', 'file_id' => $first]]));

        $again = new UploadedFile($picture->getRealPath(), 'renamed.png', 'image/png', null, true);
        $this->postJson(route('admin.content-library.uploads.store'), ['file' => $again, 'product' => $this->product->public_id])
            ->assertCreated()->assertJsonPath('same_as', 'Product Image 01');
    });

    it('takes what phones and cameras make, kept under the ending people know', function (string $bytes, string $name, string $mime, string $ending) {
        // A real one: a fake says what its name says.
        $path = (string) tempnam(sys_get_temp_dir(), 'content-kind-');
        file_put_contents($path, $bytes);
        $file = new UploadedFile($path, $name, null, null, true);

        $id = $this->actingAs($this->staff)->post(route('admin.content-library.uploads.store'), ['file' => $file], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('mime', $mime)->json('id');

        expect(pathinfo(StoredFile::query()->where('public_id', $id)->sole()->path, PATHINFO_EXTENSION))->toBe($ending);
    })->with([
        'an iPhone picture' => [fn () => "\0\0\0\x18ftypheic\0\0\0\0mif1heic", 'IMG_1.HEIC', 'image/heic', 'heic'],
        'an Apple video' => [fn () => "\0\0\0\x18ftypM4V \0\0\0\0M4V isom", 'clip.m4v', 'video/x-m4v', 'm4v'],
        'an MKV' => [fn () => (string) hex2bin('1a45dfa3a3428681014286810142f7810142f2810442f381084282886d6174726f736b61'), 'clip.mkv', 'video/x-matroska', 'mkv'],
        'an AVI' => [fn () => "RIFF\0\0\0\0AVI LIST", 'clip.avi', 'video/x-msvideo', 'avi'],
        'a Windows video' => [fn () => hex2bin('3026b2758e66cf11a6d900aa0062ce6c').str_repeat("\0", 60), 'clip.wmv', 'video/x-ms-asf', 'wmv'],
    ]);

    it('clears away uploads nobody published, and never one that is used', function () {
        $used = contentFileItem();
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([$used]));
        $left = contentUpload();
        $earlier = contentUpload('image/png');
        DB::table('content_library_items')->insert([
            'public_id' => (string) Str::ulid(), 'title' => 'Old', 'blocks' => json_encode([['type' => 'image', 'file_id' => $earlier->public_id]]),
            'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        expect(app(ClearUnusedContentFiles::class)->handle()['files'])->toBe(0);
        $this->travel(3)->days();
        expect(app(ClearUnusedContentFiles::class)->handle()['files'])->toBe(1);

        expect(StoredFile::query()->whereKey($left->id)->exists())->toBeFalse()
            ->and(Storage::disk('public')->exists($left->path))->toBeFalse()
            ->and(StoredFile::query()->where('public_id', $used['file_id'])->exists())->toBeTrue()
            ->and(StoredFile::query()->whereKey($earlier->id)->exists())->toBeTrue();
    });
});

describe('the list', function () {
    it('has each product once, with what is in it, and finds and narrows', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem(), contentFileItem('product_poster', 'image/png')]));
        $this->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem()], ['action' => 'draft']));
        $this->post(route('admin.content-library.releases.store'), contentRelease([['type' => 'ad_copy', 'body' => 'Warm']], ['product_ids' => [$this->other->public_id]]));

        $this->get(route('admin.content-library.index'))->assertInertia(fn (Assert $page) => $page
            ->component('admin/content-library/index')->has('products.data', 2));

        // Its own page: what waits first, then what is out, each with where it stands.
        [$out, $draft] = ContentRelease::query()->where('product_id', $this->product->id)->orderBy('id')->get()->all();
        $this->get(route('admin.content-library.products.show', $this->product->public_id))->assertInertia(fn (Assert $page) => $page
            ->component('admin/content-library/show')
            ->where('contents.data', fn ($rows) => collect($rows)->pluck('release')->all() === [$draft->public_id, $out->public_id, $out->public_id])
            ->where("contents.releases.{$draft->public_id}.status", 'draft')
            ->where("contents.releases.{$draft->public_id}.number", null)
            ->where("contents.releases.{$out->public_id}.number", 1)
            ->where("contents.releases.{$out->public_id}.contents", '1 video and 1 poster'));

        $rows = fn (array $query) => collect($this->get(route('admin.content-library.index', $query))->viewData('page')['props']['products']['data'])->pluck('bpc')->all();

        expect($rows(['search' => 'sew']))->toBe(['BPC-SEW'])
            ->and($rows(['search' => 'bpc-heat']))->toBe(['BPC-HEAT'])
            ->and($rows(['status' => 'draft']))->toBe(['BPC-SEW'])
            ->and($rows(['group' => 'ad_copies']))->toBe(['BPC-HEAT'])
            ->and($rows(['sort' => 'name']))->toBe(['BPC-SEW', 'BPC-HEAT'])
            ->and($rows(['search' => 'nothing']))->toBe([]);

        $this->getJson(route('admin.content-library.products.statistics', $this->product->public_id))->assertOk()->assertJsonCount(2, 'items');
    });

    it('lists every product for the side panel, with the last number of each type', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem(), contentFileItem()]));

        $this->getJson(route('admin.content-library.products'))->assertJsonCount(2, 'data')->assertJsonPath('has_more', false);
        $this->getJson(route('admin.content-library.products', ['q' => 'sewing']))
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.bpc', 'BPC-SEW')->assertJsonPath('data.0.last.product_video', 2);
    });
});

it('is closed to staff without the permission and to business accounts', function () {
    $this->actingAs($this->staff)->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem()]));
    $item = ContentItem::query()->sole();

    foreach ([testPlatformStaff(PlatformRole::SmsManager), testBusinessAccount(AccountStatus::Active)->owner] as $user) {
        $this->actingAs($user)->get(route('admin.content-library.index'))->assertForbidden();
        $this->get(route('admin.content-library.products.show', $this->product->public_id))->assertForbidden();
        $this->post(route('admin.content-library.releases.store'), contentRelease([contentFileItem()]))->assertForbidden();
        $this->postJson(route('admin.content-library.uploads.store'), [])->assertForbidden();
        $this->postJson(route('admin.content-library.uploads.large.begin'), [])->assertForbidden();
        $this->getJson(route('admin.content-library.items.show', $item->public_id))->assertForbidden();
        $this->get(route('admin.content-library.items.download', $item->public_id))->assertForbidden();
        $this->patchJson(route('admin.content-library.items.many'), ['ids' => [$item->public_id], 'do' => 'unpublish'])->assertForbidden();
    }

    $viewer = testPlatformStaff(PlatformRole::SmsManager);
    $viewer->givePermissionTo('content_library.view');
    $this->actingAs($viewer)->get(route('admin.content-library.index'))->assertOk();
    $this->patchJson(route('admin.content-library.items.many'), ['ids' => [$item->public_id], 'do' => 'unpublish'])->assertForbidden();
    $this->deleteJson(route('admin.content-library.releases.destroy', $item->release->public_id))->assertForbidden();
});
