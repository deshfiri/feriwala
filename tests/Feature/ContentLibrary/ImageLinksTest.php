<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\ContentLibrary\ContentPresenter;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Support\ExternalImage;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Storage\Models\StoredFile;
use App\Integrations\Store\Contracts\HostResolver;
use Database\Seeders\RolesAndPermissionsSeeder;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * A picture released by its address on another website, as a video can be (D123):
 * Banij keeps the address and a small picture for the lists, never the picture,
 * and fetches it from where it is for a download and a ZIP.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('public');
    config(['content_library.archives.spare_megabytes' => 0]);

    $this->staff = testPlatformStaff(PlatformRole::ContentManager);
    $this->account = websiteTestAccount(1, true, [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::WholesaleEnabled->value => '1',
        PackageFeature::ContentLibrary->value => '1',
    ]);
    $this->pants = websiteTestProduct(['name' => 'Cotton Pants', 'sku' => 'BPC-PANTS']);
});

/** A real picture of the type asked for, as another website gives it. */
function imageLinkPicture(string $type = 'png'): string
{
    $image = imagecreatetruecolor(64, 48);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 40, 40));
    ob_start();
    match ($type) {
        'jpg' => imagejpeg($image),
        'webp' => imagewebp($image),
        default => imagepng($image),
    };

    return (string) ob_get_clean();
}

/**
 * Staff release these items for Cotton Pants.
 *
 * @param  list<array<string, mixed>>  $items
 */
function imageLinkRelease(array $items, string $action = 'publish'): TestResponse
{
    return test()->actingAs(test()->staff)->post(route('admin.content-library.releases.store'), [
        'product_ids' => [test()->pants->public_id], 'action' => $action, 'items' => $items,
    ]);
}

describe('releasing a picture by its link', function () {
    it('keeps the address, what it gave and a small picture, never the picture itself', function () {
        $picture = imageLinkPicture('png');
        Http::fake(['cdn.example.com/*' => fn () => Http::response($picture, 200, ['Content-Type' => 'application/octet-stream'])]);

        imageLinkRelease([['type' => 'product_poster', 'url' => ' https://cdn.example.com/files/summer ']])->assertSessionHasNoErrors();

        $item = ContentItem::query()->sole();
        expect($item->url)->toBe('https://cdn.example.com/files/summer')
            ->and($item->link_mime_type)->toBe('image/png')
            ->and($item->stored_file_id)->toBeNull()
            ->and($item->kind())->toBe('image')
            ->and($item->name())->toBe('Product Poster 01')
            ->and($item->type->group()->value)->toBe('posters')
            ->and($item->thumbnail_file_id)->not->toBeNull();

        // Only the small picture is Banij's to keep.
        expect(StoredFile::query()->pluck('purpose')->all())->toBe([ContentFiles::THUMBNAIL_PURPOSE])
            ->and($item->thumbnail->mime_type)->toBe('image/webp');

        // Asked of the address that was checked, and no other.
        Http::assertSent(fn (Request $request) => $request->url() === 'https://cdn.example.com/files/summer'
            && $request->hasHeader('User-Agent', ExternalImage::USER_AGENT));
    });

    it('refuses what gives no JPG, PNG or WebP picture, saying why, and saves nothing', function (Closure $answer, string $reason) {
        Http::fake(['cdn.example.com/*' => $answer]);

        imageLinkRelease([['type' => 'product_image', 'url' => 'https://cdn.example.com/a.jpg']])
            ->assertSessionHasErrors(['items' => __('content_library.errors.image_link_'.$reason, ['link' => 'https://cdn.example.com/a.jpg', 'size' => '30 MB'])]);

        expect(ContentRelease::query()->count())->toBe(0)->and(ContentItem::query()->count())->toBe(0);
    })->with([
        'a web page' => [fn () => Http::response('<html>Not here</html>', 200, ['Content-Type' => 'image/jpeg']), 'not_image'],
        'a GIF' => [fn () => Http::response("GIF89a\x01\x00\x01\x00", 200), 'not_image'],
        'nothing there' => [fn () => Http::response('Not found', 404), 'unreachable'],
        'too large' => [fn () => Http::response(imageLinkPicture(), 200, ['Content-Length' => (string) (ExternalImage::MOST_BYTES + 1)]), 'too_large'],
        'a website that is down' => [fn () => throw new ConnectionException('timed out'), 'unreachable'],
        // cURL itself stops a picture that runs past the limit without saying its size first.
        'too large, found while reading' => [fn (Request $request) => throw new ConnectException('Maximum file size exceeded', $request->toPsrRequest(), null, ['errno' => 63]), 'too_large'],
        'too large, stopped by the cap' => [fn (Request $request) => throw new ConnectException('Callback aborted', $request->toPsrRequest(), null, ['errno' => 42]), 'too_large'],
    ]);

    it('never calls Banij\'s own network, whatever the address or its redirects say', function () {
        app()->instance(HostResolver::class, new class implements HostResolver
        {
            public function resolve(string $host): array
            {
                return [match (true) {
                    filter_var($host, FILTER_VALIDATE_IP) !== false => $host,
                    $host === 'inside.example.com' => '10.0.0.5',
                    default => '93.184.216.34',
                }];
            }
        });
        Http::fake([
            'cdn.example.com/*' => Http::response('', 302, ['Location' => 'https://inside.example.com/secret.png']),
            '*' => fn () => Http::response(imageLinkPicture()),
        ]);

        imageLinkRelease([['type' => 'product_image', 'url' => 'http://169.254.169.254/latest/meta-data']])->assertSessionHasErrors('items');
        imageLinkRelease([['type' => 'product_image', 'url' => 'https://localhost/a.png']])->assertSessionHasErrors('items');
        imageLinkRelease([['type' => 'product_image', 'url' => 'https://cdn.example.com/moved.png']])->assertSessionHasErrors('items');

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'inside.example.com'));
        expect(ContentItem::query()->count())->toBe(0);
    });

    it('follows a redirect to another public address', function () {
        Http::fake([
            'https://cdn.example.com/a' => Http::response('', 301, ['Location' => '/v2/a.webp']),
            'https://cdn.example.com/v2/a.webp' => fn () => Http::response(imageLinkPicture('webp')),
        ]);

        imageLinkRelease([['type' => 'product_image', 'url' => 'https://cdn.example.com/a']])->assertSessionHasNoErrors();

        expect(ContentItem::query()->sole()->link_mime_type)->toBe('image/webp');
    });

    it('looks at a draft\'s link once, and again only when it is another', function () {
        Http::fake(['cdn.example.com/*' => fn () => Http::response(imageLinkPicture('jpg'))]);

        imageLinkRelease([['type' => 'product_image', 'url' => 'https://cdn.example.com/a.jpg']], 'draft')->assertSessionHasNoErrors();
        $release = ContentRelease::query()->sole();
        $item = $release->items()->sole();
        $thumbnail = $item->thumbnail_file_id;
        Http::assertSentCount(2); // checked, then fetched for its small picture

        $save = fn (string $url) => $this->patch(route('admin.content-library.releases.update', $release->public_id), [
            'product_ids' => [$this->pants->public_id], 'action' => 'draft',
            'items' => [['id' => $item->public_id, 'type' => 'product_image', 'url' => $url]],
        ])->assertSessionHasNoErrors();

        $save('https://cdn.example.com/a.jpg');
        Http::assertSentCount(2);
        expect($item->refresh()->thumbnail_file_id)->toBe($thumbnail);

        $save('https://cdn.example.com/b.jpg');
        Http::assertSentCount(4);
        expect($item->refresh()->url)->toBe('https://cdn.example.com/b.jpg')->and($item->thumbnail_file_id)->not->toBe($thumbnail);
    });

    it('is a picture: a product image or a poster, and never another type', function () {
        Http::fake(['cdn.example.com/*' => fn () => Http::response(imageLinkPicture())]);

        imageLinkRelease([['type' => 'other', 'url' => 'https://cdn.example.com/a.png']])->assertSessionHasErrors(['items' => __('content_library.errors.wrong_type')]);
        imageLinkRelease([['type' => 'product_image', 'url' => 'https://cdn.example.com/a.png']])->assertSessionHasNoErrors();
        $item = ContentItem::query()->sole();

        $this->patchJson(route('admin.content-library.items.many'), ['ids' => [$item->public_id], 'do' => 'type', 'type' => 'product_poster'])->assertOk();
        $this->patchJson(route('admin.content-library.items.many'), ['ids' => [$item->public_id], 'do' => 'type', 'type' => 'external_link'])->assertUnprocessable();
        $this->patchJson(route('admin.content-library.items.many'), ['ids' => [$item->public_id], 'do' => 'type', 'type' => 'product_video'])->assertUnprocessable();

        expect($item->refresh()->name())->toBe('Product Poster 01');
    });

    it('leaves a link to a video as it was: never fetched, still a link', function () {
        Http::fake();

        imageLinkRelease([['type' => 'product_video', 'url' => 'https://youtu.be/abcdefghijk'], ['type' => 'external_link', 'url' => 'https://example.com/guide']])
            ->assertSessionHasNoErrors();

        Http::assertNothingSent();
        expect(ContentItem::query()->get()->map(fn (ContentItem $item) => [$item->kind(), $item->link_mime_type, $item->isDownloadable()])->all())
            ->toBe([['link', null, false], ['link', null, false]]);
    });
});

describe('changing a picture\'s link once it is out', function () {
    beforeEach(function () {
        Http::fake([
            'cdn.example.com/*' => fn () => Http::response(imageLinkPicture()),
            'elsewhere.example.com/*' => fn () => Http::response('<html></html>'),
        ]);
        imageLinkRelease([['type' => 'product_image', 'url' => 'https://cdn.example.com/a.png']]);
        $this->item = ContentItem::query()->sole();
    });

    it('takes another picture\'s address, and draws its small picture again', function () {
        $before = $this->item->thumbnail_file_id;

        $this->patchJson(route('admin.content-library.items.update', $this->item->public_id), ['url' => 'https://cdn.example.com/b.png', 'label' => 'Front'])->assertOk();

        expect($this->item->refresh()->url)->toBe('https://cdn.example.com/b.png')
            ->and($this->item->label)->toBe('Front')
            ->and($this->item->thumbnail_file_id)->not->toBeNull()->not->toBe($before);
    });

    it('keeps the one it has when the new address gives no picture', function () {
        $this->patchJson(route('admin.content-library.items.update', $this->item->public_id), ['url' => 'https://elsewhere.example.com/page'])
            ->assertUnprocessable()->assertJsonValidationErrors('item');

        expect($this->item->refresh()->url)->toBe('https://cdn.example.com/a.png');
    });
});

describe('a Partner', function () {
    beforeEach(function () {
        $this->picture = imageLinkPicture('jpg');
        Http::fake([
            'cdn.example.com/gone.jpg' => Http::sequence()->push(imageLinkPicture('jpg'))->push(imageLinkPicture('jpg'))->whenEmpty(Http::response('', 404)),
            'cdn.example.com/*' => fn () => Http::response($this->picture),
        ]);
    });

    it('sees it as a picture, with its small picture and format, and no address to open', function () {
        imageLinkRelease([['type' => 'product_image', 'url' => 'https://cdn.example.com/pants.jpg']]);
        $item = ContentItem::query()->sole();

        $this->actingAs($this->account->owner)
            ->getJson(route('content-library.products.items', $this->pants->slug))->assertOk()
            ->assertJsonPath('data.0.kind', 'image')
            ->assertJsonPath('data.0.link', null)
            ->assertJsonPath('data.0.by_link', true)
            ->assertJsonPath('data.0.format', 'JPG')
            ->assertJsonPath('data.0.thumbnail', fn (?string $url) => $url !== null && ! str_contains($url, 'cdn.example.com'));

        $this->getJson(route('content-library.items.show', $item->public_id))
            ->assertJsonPath('url', 'https://cdn.example.com/pants.jpg')
            ->assertJsonPath('embed_url', null)
            ->assertJsonPath('mime', 'image/jpeg')
            ->assertJsonPath('filename', 'Cotton-Pants-Product-Image-01.jpg');

        // The app is given a picture too.
        expect(app(ContentPresenter::class)->blocks(ContentRelease::query()->with('items.file')->sole()))
            ->toBe([['type' => 'image', 'url' => 'https://cdn.example.com/pants.jpg', 'mime_type' => 'image/jpeg', 'alt' => null, 'caption' => null]]);
    });

    it('downloads it under the product\'s name, fetched from where it is, and it is counted', function () {
        imageLinkRelease([['type' => 'product_image', 'url' => 'https://cdn.example.com/pants.jpg']]);
        $item = ContentItem::query()->sole();

        $saved = $this->actingAs($this->account->owner)->get(route('content-library.items.download', $item->public_id))->assertOk();

        expect($saved->headers->get('Content-Type'))->toBe('image/jpeg')
            ->and($saved->headers->get('Content-Disposition'))->toContain('Cotton-Pants-Product-Image-01.jpg')
            ->and(file_get_contents($saved->baseResponse->getFile()->getPathname()))->toBe($this->picture)
            ->and($item->refresh()->downloads_count)->toBe(1);
    });

    it('is told the link does not open now, and nothing is counted', function () {
        imageLinkRelease([['type' => 'product_image', 'url' => 'https://cdn.example.com/gone.jpg']]);
        $item = ContentItem::query()->sole();

        $this->actingAs($this->account->owner)->from(route('content-library.index'))
            ->get(route('content-library.items.download', $item->public_id))
            ->assertRedirect(route('content-library.index'))
            ->assertInertiaFlash('toast.message', __('content_library.errors.image_link_gone'));

        expect($item->refresh()->downloads_count)->toBe(0);
    });

    it('finds it in a ZIP with the pictures, and one that does not open is left out and named', function () {
        imageLinkRelease([
            ['type' => 'product_image', 'url' => 'https://cdn.example.com/pants.jpg'],
            ['type' => 'product_image', 'url' => 'https://cdn.example.com/gone.jpg'],
            ['type' => 'external_link', 'url' => 'https://example.com/guide'],
        ]);

        $state = $this->actingAs($this->account->owner)->postJson(route('content-library.products.archives.store', $this->pants->slug))->assertAccepted()->json();
        expect($state)->toMatchArray(['status' => 'ready', 'files' => 2, 'skipped' => ['Product Image 02']]);

        $saved = $this->get(route('content-library.archives.download', $state['id']))->assertOk();
        $path = (string) tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, $saved->streamedContent());
        $zip = new ZipArchive;
        expect($zip->open($path, ZipArchive::CHECKCONS))->toBeTrue()
            ->and($zip->numFiles)->toBe(1)
            ->and($zip->getNameIndex(0))->toBe('Images/Cotton-Pants-Product-Image-01.jpg')
            ->and($zip->getFromIndex(0))->toBe($this->picture);
        $zip->close();
        unlink($path);
    });
});

it('leaves a temporary copy of no picture behind', function () {
    Http::fake(['cdn.example.com/*' => fn () => Http::response(imageLinkPicture())]);
    $before = glob(sys_get_temp_dir().'/banij-link-*') ?: [];

    $copy = app(ExternalImage::class)->copy('https://cdn.example.com/a.png');
    unlink($copy['path']);

    try {
        Http::fake(['junk.example.com/*' => Http::response(str_repeat('x', 100))]);
        app(ExternalImage::class)->copy('https://junk.example.com/b.png');
    } catch (InvalidArgumentException) {
    }

    expect(glob(sys_get_temp_dir().'/banij-link-*') ?: [])->toEqualCanonicalizing($before)
        ->and(DB::table('stored_files')->count())->toBe(0);
});
