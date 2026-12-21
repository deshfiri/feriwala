<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentLibraryItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Queries\PartnerContentLibrary;
use App\Domain\Notification\Queries\RecentNotifications;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Storage\Models\StoredFile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The Content Library: content written once as blocks (text, image, video,
 * link) and released to chosen Products. Data, never HTML; staff only.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::ContentManager);
    $this->a = websiteTestProduct(['name' => 'Cotton Pants']);
    $this->b = websiteTestProduct(['name' => 'Denim Jacket']);
});

/** What Partners see of a Product. */
function contentLibraryOut(Product $product): Builder
{
    return ContentRelease::query()->live()->where('product_id', $product->id);
}

function contentLibraryPayload(array $overrides = []): array
{
    return [
        'title' => 'Care guide',
        'product_ids' => [test()->a->public_id],
        'blocks' => [
            ['type' => 'text', 'text' => "Wash cold.\nHang dry."],
            ['type' => 'link', 'url' => 'https://example.com/care', 'label' => 'Full guide'],
        ],
        ...$overrides,
    ];
}

describe('releasing content', function () {
    it('publishes blocks to every chosen Product at once, audited', function () {
        $this->actingAs($this->staff)
            ->post(route('admin.content-library.store'), contentLibraryPayload(['product_ids' => [$this->a->public_id, $this->b->public_id]]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.content-library.index'));

        $item = ContentLibraryItem::query()->firstOrFail();

        expect($item->title)->toBe('Care guide')
            ->and($item->blocks)->toHaveCount(2)
            ->and($item->products()->count())->toBe(2)
            ->and($item->created_by)->toBe($this->staff->id)
            ->and(contentLibraryOut($this->a)->count())->toBe(1)
            ->and(contentLibraryOut($this->b)->count())->toBe(1);
    });

    it('sets no limit on how many blocks, how long a text or how many Products', function () {
        $products = collect(range(1, 60))->map(fn ($n) => websiteTestProduct(['name' => "Bulk {$n}"]))->pluck('public_id')->all();
        $blocks = array_map(fn ($n) => ['type' => 'text', 'text' => "Block {$n}"], range(1, 120));
        $blocks[] = ['type' => 'text', 'text' => str_repeat('long text ', 5000)];

        $this->actingAs($this->staff)
            ->post(route('admin.content-library.store'), contentLibraryPayload([
                'title' => str_repeat('T', 400), 'product_ids' => $products, 'blocks' => $blocks,
            ]))
            ->assertSessionHasNoErrors()->assertRedirect();

        $item = ContentLibraryItem::query()->firstOrFail();

        expect($item->blocks)->toHaveCount(121)
            ->and(mb_strlen($item->title))->toBe(400)
            ->and($item->products()->count())->toBe(60);
    });

    it('needs a title, at least one Product and at least one block', function () {
        $this->actingAs($this->staff)
            ->post(route('admin.content-library.store'), ['title' => '', 'product_ids' => [], 'blocks' => []])
            ->assertSessionHasErrors(['title', 'product_ids', 'blocks']);

        $this->post(route('admin.content-library.store'), contentLibraryPayload(['product_ids' => ['does-not-exist']]))
            ->assertSessionHasErrors('blocks');

        expect(ContentLibraryItem::query()->count())->toBe(0);
    });

    it('refuses an unknown block type and a javascript link, storing nothing', function () {
        $this->actingAs($this->staff)
            ->post(route('admin.content-library.store'), contentLibraryPayload(['blocks' => [['type' => 'html', 'text' => '<script>x</script>']]]))
            ->assertSessionHasErrors('blocks.0.type');

        $this->post(route('admin.content-library.store'), contentLibraryPayload(['blocks' => [['type' => 'link', 'url' => 'javascript:alert(1)', 'label' => 'x']]]))
            ->assertSessionHasErrors('blocks');

        expect(ContentLibraryItem::query()->count())->toBe(0);
    });

    it('stores only the keys each block owns, as plain data', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.store'), contentLibraryPayload([
            'blocks' => [['type' => 'text', 'text' => '<b>bold</b>', 'url' => 'https://stray.example', 'file_id' => 'x']],
        ]))->assertSessionHasNoErrors()->assertRedirect();

        expect(ContentLibraryItem::query()->firstOrFail()->blocks)->toEqual([['type' => 'text', 'text' => '<b>bold</b>']]);
    });

    it('uploads an image and a video, and lets a block use only a library upload of the right kind', function () {
        Storage::fake('public');

        $image = $this->actingAs($this->staff)
            ->post(route('admin.content-library.uploads.store'), ['kind' => 'image', 'file' => UploadedFile::fake()->image('a.png', 40, 40)])
            ->assertCreated()->json();

        expect($image)->toHaveKeys(['id', 'url', 'mime']);

        // A text file is not an image.
        $this->post(route('admin.content-library.uploads.store'), ['kind' => 'image', 'file' => UploadedFile::fake()->create('a.txt', 2, 'text/plain')])
            ->assertSessionHasErrors('file');

        // A block may not name a file that is not a library upload.
        $other = StoredFile::query()->create([
            'purpose' => 'kyc', 'disk' => 'public', 'path' => 'x.png', 'visibility' => 'public',
            'mime_type' => 'image/png', 'size_bytes' => 1, 'is_encrypted' => false,
        ]);

        $this->post(route('admin.content-library.store'), contentLibraryPayload(['blocks' => [['type' => 'image', 'file_id' => $other->public_id]]]))
            ->assertSessionHasErrors('blocks');

        // An image file cannot sit in a video block either.
        $this->post(route('admin.content-library.store'), contentLibraryPayload(['blocks' => [['type' => 'video', 'file_id' => $image['id']]]]))
            ->assertSessionHasErrors('blocks');

        $this->post(route('admin.content-library.store'), contentLibraryPayload(['blocks' => [['type' => 'image', 'file_id' => $image['id'], 'alt' => 'Pants']]]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.content-library.index'));

        $item = ContentLibraryItem::query()->firstOrFail();

        expect($item->blocks[0]['file_id'])->toBe($image['id'])
            ->and(app(PartnerContentLibrary::class)->releasesOf($this->a)[0]['blocks'][0]['url'])->toBe($image['url']);
    });

    it('needs a video block to have either an upload or a link, not both', function () {
        $this->actingAs($this->staff)
            ->post(route('admin.content-library.store'), contentLibraryPayload(['blocks' => [['type' => 'video']]]))
            ->assertSessionHasErrors('blocks');

        $this->post(route('admin.content-library.store'), contentLibraryPayload(['blocks' => [['type' => 'video', 'url' => 'https://youtu.be/dQw4w9WgXcQ']]]))
            ->assertSessionHasNoErrors()->assertRedirect();

        expect(ContentLibraryItem::query()->count())->toBe(1);
    });
});

describe('editing and removing', function () {
    it('updates what was released and the Products it shows on', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.store'), contentLibraryPayload());
        $item = ContentLibraryItem::query()->firstOrFail();

        $this->get(route('admin.content-library.edit', $item->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('item.title', 'Care guide')->has('item.blocks', 2)->has('products', 1));

        $this->patch(route('admin.content-library.update', $item->public_id), contentLibraryPayload([
            'title' => 'Care guide v2', 'product_ids' => [$this->b->public_id],
        ]))->assertSessionHasNoErrors()->assertRedirect();

        expect($item->refresh()->title)->toBe('Care guide v2')
            ->and(contentLibraryOut($this->a)->count())->toBe(0)
            ->and(contentLibraryOut($this->b)->count())->toBe(1);
    });

    it('keeps each number through an edit, and gives new blocks the next', function () {
        $texts = fn (string ...$texts) => array_map(fn (string $text) => ['type' => 'text', 'text' => $text], $texts);
        $this->actingAs($this->staff)->post(route('admin.content-library.store'), contentLibraryPayload(['blocks' => $texts('One', 'Two', 'Three')]));
        $item = ContentLibraryItem::query()->sole();

        // Two is gone, Three goes first, and One is written anew.
        $this->patch(route('admin.content-library.update', $item->public_id), contentLibraryPayload(['blocks' => $texts('Three', 'One again')]))->assertSessionHasNoErrors();
        $this->patch(route('admin.content-library.update', $item->public_id), contentLibraryPayload(['blocks' => $texts('Three', 'One again', 'Four')]))->assertSessionHasNoErrors();

        expect(contentLibraryOut($this->a)->sole()->items->map(fn (ContentItem $one) => $one->name().' '.$one->body)->all())
            ->toBe(['Text 03 Three', 'Text 01 One again', 'Text 04 Four']);
    });

    it('leaves what was done in the list as it is when the form is saved again', function () {
        $admin = testPlatformStaff(PlatformRole::Admin);
        $this->actingAs($admin)->post(route('admin.content-library.store'), contentLibraryPayload([
            'product_ids' => [$this->a->public_id, $this->b->public_id],
        ]));
        $item = ContentLibraryItem::query()->sole();
        [$text, $link] = contentLibraryOut($this->a)->sole()->items->all();

        $this->patchJson(route('admin.content-library.items.many'), ['ids' => [$text->public_id], 'do' => 'type', 'type' => 'ad_copy'])->assertOk();
        $this->patchJson(route('admin.content-library.items.many'), ['ids' => [$link->public_id], 'do' => 'delete'])->assertOk();
        $this->patchJson(route('admin.content-library.items.update', $text->public_id), ['body' => 'x'])->assertUnprocessable();
        $this->deleteJson(route('admin.content-library.releases.destroy', contentLibraryOut($this->b)->sole()->public_id))->assertOk();

        // The form no longer names the Product it was deleted from.
        $this->get(route('admin.content-library.edit', $item->public_id))->assertInertia(fn (Assert $page) => $page->has('products', 1));
        $this->patch(route('admin.content-library.update', $item->public_id), contentLibraryPayload())->assertSessionHasNoErrors();

        expect(contentLibraryOut($this->a)->sole()->items->map->name()->all())->toBe(['Ad Copy 01'])
            ->and(contentLibraryOut($this->b)->count())->toBe(0);

        // Released there again, it is back.
        $this->patch(route('admin.content-library.update', $item->public_id), contentLibraryPayload(['product_ids' => [$this->a->public_id, $this->b->public_id]]));
        expect(contentLibraryOut($this->b)->sole()->items->map->name()->all())->toBe(['Text 01', 'External Link 01']);
    });

    it('tells an owner once, however many Products it was released to, and not of an edit', function () {
        $owner = websiteTestAccount(1, true, [PackageFeature::DropshippingEnabled->value => '1'])->owner;
        $owner->forceFill(['created_at' => now()->subDay()])->save();
        $both = ['product_ids' => [$this->a->public_id, $this->b->public_id]];

        $this->actingAs($this->staff)->post(route('admin.content-library.store'), contentLibraryPayload($both));
        $this->patch(route('admin.content-library.update', ContentLibraryItem::query()->sole()->public_id), contentLibraryPayload([...$both, 'title' => 'Better']));

        expect($owner->notifications()->count())->toBe(1)
            ->and(app(RecentNotifications::class)->forUser($owner)[0]->description)->toBe('1 text and 1 link have been released for Cotton Pants and 1 more product.')
            ->and(app(PartnerContentLibrary::class)->newCount($owner->businessAccount, $owner))->toBe(4);
    });
});

describe('what partners see', function () {
    it('resolves blocks to addresses and embeds only YouTube and Vimeo', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.store'), contentLibraryPayload(['blocks' => [
            ['type' => 'text', 'text' => 'Hello'],
            ['type' => 'video', 'url' => 'https://youtu.be/dQw4w9WgXcQ'],
            ['type' => 'link', 'url' => 'https://evil.example/watch', 'label' => 'Watch'],
        ]]))->assertSessionHasNoErrors();

        $presented = app(PartnerContentLibrary::class)->releasesOf($this->a)[0]['blocks'];

        expect($presented)->toHaveCount(3)
            ->and($presented[1]['embed_url'])->toBe('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ')
            ->and($presented[2]['type'])->toBe('link');
    });
});

describe('who may use it', function () {
    it('is closed to staff without the permission and to business accounts', function () {
        $outsider = testPlatformStaff(PlatformRole::SmsManager);
        $owner = testBusinessAccount(AccountStatus::Active)->owner;

        foreach ([$outsider, $owner] as $user) {
            $this->actingAs($user)->get(route('admin.content-library.index'))->assertForbidden();
            $this->post(route('admin.content-library.store'), contentLibraryPayload())->assertForbidden();
            $this->postJson(route('admin.content-library.uploads.store'), [])->assertForbidden();
            $this->getJson(route('admin.content-library.products', ['q' => 'cotton']))->assertForbidden();
        }

        expect(ContentLibraryItem::query()->count())->toBe(0);
    });

    it('lets a viewer read but neither publish, edit nor remove', function () {
        $this->actingAs($this->staff)->post(route('admin.content-library.store'), contentLibraryPayload());
        $item = ContentLibraryItem::query()->firstOrFail();

        $viewer = testPlatformStaff(PlatformRole::SmsManager);
        $viewer->givePermissionTo('content_library.view');

        $this->actingAs($viewer)->get(route('admin.content-library.index'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.publish', false)->where('can.delete', false)->has('products.data', 1));

        $this->post(route('admin.content-library.store'), contentLibraryPayload())->assertForbidden();
        $this->patch(route('admin.content-library.update', $item->public_id), contentLibraryPayload(['title' => 'X']))->assertForbidden();

        expect($item->refresh()->title)->toBe('Care guide');
    });

    it('lists Products for the side panel before any search, and a search narrows the list', function () {
        $all = collect($this->actingAs($this->staff)->getJson(route('admin.content-library.products'))->assertOk()->json('data'))->pluck('id')->all();

        expect($all)->toContain($this->a->public_id, $this->b->public_id);

        // Past one page, every Product is still reachable: nothing is cut off.
        foreach (range(1, 45) as $n) {
            websiteTestProduct(['name' => sprintf('Zed %02d', $n)]);
        }

        $first = $this->getJson(route('admin.content-library.products', ['q' => 'Zed']))->assertOk()->json();
        $second = $this->getJson(route('admin.content-library.products', ['q' => 'Zed', 'page' => 2]))->assertOk()->json();

        expect($first['data'])->toHaveCount(40)->and($first['has_more'])->toBeTrue()
            ->and($second['data'])->toHaveCount(5)->and($second['has_more'])->toBeFalse();
    });

    it('searches Products for the picker by BPC and title', function () {
        $found = collect($this->actingAs($this->staff)->getJson(route('admin.content-library.products', ['q' => 'denim']))->assertOk()->json('data'))->pluck('id')->all();

        expect($found)->toBe([$this->b->public_id]);
    });
});
