<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Learning\Actions\ChangeLearningVideoStatus;
use App\Domain\Learning\Actions\PublishDueLearningVideos;
use App\Domain\Learning\Actions\RecordLearningProgress;
use App\Domain\Learning\Enums\LearningAudience;
use App\Domain\Learning\Enums\LearningVideoSource;
use App\Domain\Learning\Enums\LearningVideoStatus;
use App\Domain\Learning\Jobs\DeliverLearningVideoNotification;
use App\Domain\Learning\LearningViewer;
use App\Domain\Learning\LessonNotes;
use App\Domain\Learning\Models\LearningCategory;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\Models\LearningVideoProgress;
use App\Domain\Learning\Models\LearningVideoView;
use App\Domain\Learning\PrivateR2Videos;
use App\Domain\Notification\Queries\RecentNotifications;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\R2StorageSettings;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Middleware\HandleInertiaRequests;
use App\Integrations\Storage\R2Manager;
use App\Notifications\Learning\LearningVideoPublished;
use Aws\Command;
use Aws\S3\Exception\S3Exception;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * The Learning Center (decided 2026-12-14): staff publish learning videos;
 * every Partner watches them, with their own progress; analytics count real
 * playback; Partners are told of a new video when staff ask, once.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::ContentManager);
    $this->account = testBusinessAccount();
    $this->partner = $this->account->owner;
    $this->category = LearningCategory::query()->where('slug', 'getting-started')->firstOrFail();
    Http::fake([
        'vimeo.com/api/oembed.json*' => Http::response(['title' => 'Vimeo lesson', 'thumbnail_url' => 'https://i.vimeocdn.com/video/1.jpg', 'duration' => 312]),
        'www.youtube.com/oembed*' => Http::response(['title' => 'YouTube lesson']),
    ]);
});

/** A video as staff save it through the admin form. */
function learningPayload(array $overrides = []): array
{
    return [
        'title' => 'Set up your first product',
        'description' => 'A short walk through the product form.',
        'category' => test()->category->public_id,
        'source' => 'youtube',
        'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'duration' => '4:05',
        'keywords' => 'product, listing, catalogue',
        'priority' => 0,
        'is_featured' => '0',
        'show_on_dashboard' => '1',
        'notify_partners' => '0',
        'audience' => 'partners',
        'status' => 'published',
        ...$overrides,
    ];
}

function learningVideo(array $attributes = []): LearningVideo
{
    return LearningVideo::create([
        'learning_category_id' => test()->category->id,
        'title' => 'Lesson '.fake()->unique()->numberBetween(1, 99999),
        'source' => LearningVideoSource::Youtube,
        'url' => 'https://youtu.be/dQw4w9WgXcQ',
        'provider_id' => 'dQw4w9WgXcQ',
        'thumbnail_url' => 'https://i.ytimg.com/vi/dQw4w9WgXcQ/mqdefault.jpg',
        'duration_seconds' => 100,
        'keywords' => [],
        'status' => LearningVideoStatus::Published,
        'published_at' => now()->subHour(),
        // A file link has no provider.
        ...(isset($attributes['source']) ? ['provider_id' => null, 'thumbnail_url' => null] : []),
        ...$attributes,
    ]);
}

/**
 * R2 connected, with a folder on this machine in the bucket's place that answers
 * as R2 does. @param  array<string, string>  $files
 */
function learningR2(array $files, bool $copies = true): Filesystem
{
    $bucket = Storage::fake('r2_learning');
    array_walk($files, fn (string $bytes, string $key) => $bucket->put($key, $bytes));
    $settings = app(SettingsRepository::class);

    foreach ([
        [R2StorageSettings::ENABLED, SettingType::Boolean, true, false],
        [R2StorageSettings::ACCOUNT_ID, SettingType::String, 'acct-1', false],
        [R2StorageSettings::ACCESS_KEY_ID, SettingType::String, 'key-1', true],
        [R2StorageSettings::SECRET_ACCESS_KEY, SettingType::String, 'secret-1', true],
        [R2StorageSettings::BUCKET, SettingType::String, 'banij-media', false],
        [R2StorageSettings::ENDPOINT, SettingType::String, 'https://example.r2.cloudflarestorage.com', false],
    ] as [$key, $type, $value, $encrypted]) {
        $settings->define($key, 'storage', $type, isEncrypted: $encrypted);
        $settings->set($key, $value);
    }

    app()->instance(R2Manager::class, new class($bucket, $copies) extends R2Manager
    {
        public function __construct(private readonly Filesystem $bucket, private readonly bool $copies) {}

        public function disk(array $credentials): Filesystem
        {
            return $this->bucket;
        }

        public function about(array $credentials, string $key): array
        {
            $bytes = $this->bucket->get($key) ?? throw new RuntimeException("404 Not Found: {$key}");

            return ['version' => md5($bytes), 'bytes' => strlen($bytes), 'type' => 'application/octet-stream'];
        }

        public function copyVersion(array $credentials, string $from, string $version, string $to, string $type): bool
        {
            if (! $this->copies) {
                throw new RuntimeException("R2 would not copy {$from}");
            }

            return $this->bucket->put($to, $this->bucket->get($from));
        }

        public function part(array $credentials, string $key, string $range): array
        {
            $bytes = $this->bucket->get($key) ?? throw new RuntimeException("404 Not Found: {$key}");
            $total = strlen($bytes);
            preg_match('/^bytes=(\d*)-(\d*)$/', $range, $match);
            [$from, $to] = $match[1] === '' ? [max(0, $total - (int) $match[2]), $total - 1] : [(int) $match[1], min((int) $match[2], $total - 1)];

            if ($from >= $total) {
                throw new S3Exception('InvalidRange', new Command('GetObject'), ['code' => 'InvalidRange', 'response' => new PsrResponse(416)]);
            }

            return ['from' => $from, 'to' => $to, 'total' => $total, 'type' => 'application/octet-stream', 'send' => function () use ($bytes, $from, $to): void {
                echo substr($bytes, $from, $to - $from + 1);
            }];
        }
    });

    return $bucket;
}

describe('managing videos', function () {
    it('publishes a YouTube video now, reading its id and thumbnail from the link, and audits it', function () {
        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload())
            ->assertRedirect(route('admin.learning-center.videos.index'));

        $video = LearningVideo::query()->sole();

        expect($video->status)->toBe(LearningVideoStatus::Published)
            ->and($video->provider_id)->toBe('dQw4w9WgXcQ')
            ->and($video->thumbnail())->toBe('https://i.ytimg.com/vi/dQw4w9WgXcQ/mqdefault.jpg')
            ->and($video->duration_seconds)->toBe(245)
            ->and($video->keywords)->toBe(['product', 'listing', 'catalogue'])
            ->and($video->published_at)->not->toBeNull()
            ->and(AuditLog::query()->where('action', 'learning.video_created')->exists())->toBeTrue();
    });

    it('keeps a lesson\'s notes formatted and safe, and none when the editor is left empty', function () {
        $save = function (string $notes): ?string {
            LearningVideo::query()->delete();
            $this->actingAs($this->staff)
                ->post(route('admin.learning-center.videos.store'), learningPayload(['description' => $notes]))
                ->assertSessionHasNoErrors();

            return LearningVideo::query()->sole()->description;
        };

        expect($save('<h3>Steps</h3><ol><li>Open <a href="https://banij.co">Banij</a></li></ol><script>alert(1)</script><p onclick="x()">Tip</p>'))
            ->toBe('<h3>Steps</h3><ol><li>Open <a href="https://banij.co" target="_blank" rel="noopener noreferrer nofollow">Banij</a></li></ol><p>Tip</p>')
            ->and($save("First line\n\nSecond line"))->toBe('<p>First line</p><p>Second line</p>')
            ->and($save('<p><br></p>'))->toBeNull();

        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['description' => str_repeat('a', LessonNotes::MAX_LENGTH + 1)]))
            ->assertSessionHasErrors('description');
    });

    it('fills a Vimeo video\'s thumbnail and length from Vimeo', function () {
        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['source' => 'vimeo', 'url' => 'https://vimeo.com/76979871', 'duration' => '']))
            ->assertSessionHasNoErrors();

        $video = LearningVideo::query()->sole();

        expect($video->provider_id)->toBe('76979871')
            ->and($video->thumbnail_url)->toBe('https://i.vimeocdn.com/video/1.jpg')
            ->and($video->duration_seconds)->toBe(312);
    });

    it('shows an uploaded thumbnail instead of the provider\'s, until it is removed', function () {
        Storage::fake('public');

        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload([
                'thumbnail' => UploadedFile::fake()->image('cover.jpg', 1280, 720),
            ]))
            ->assertSessionHasNoErrors();

        $video = LearningVideo::query()->with('thumbnailFile')->sole();

        expect($video->thumbnail_file_id)->not->toBeNull()
            ->and($video->thumbnail())->not->toBe('https://i.ytimg.com/vi/dQw4w9WgXcQ/mqdefault.jpg');

        $this->actingAs($this->staff)
            ->patch(route('admin.learning-center.videos.update', $video->public_id), learningPayload(['remove_thumbnail' => '1']))
            ->assertSessionHasNoErrors();

        expect($video->refresh()->thumbnail_file_id)->toBeNull()
            ->and($video->thumbnail())->toBe('https://i.ytimg.com/vi/dQw4w9WgXcQ/mqdefault.jpg');
    });

    it('has no upload option: a video always plays from a link', function () {
        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload([
                'source' => 'upload',
                'url' => 'https://cdn.example.com/lesson.mp4',
                'video_file' => UploadedFile::fake()->create('lesson.mp4', 100, 'video/mp4'),
            ]))
            ->assertSessionHasErrors('source');

        expect(LearningVideo::query()->count())->toBe(0);
    });

    it('refuses a link that is not a YouTube video, and a schedule in the past', function () {
        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['url' => 'https://example.com/watch?v=1']))
            ->assertSessionHasErrors('url');

        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['status' => 'scheduled', 'published_at' => now()->subDay()->toIso8601String()]))
            ->assertSessionHasErrors('published_at');

        expect(LearningVideo::query()->count())->toBe(0);
    });

    it('schedules a video with a time to come, and the minute sweep publishes it and tells Partners once', function () {
        Queue::fake();
        $at = CarbonImmutable::now()->addHour();
        // Still being set up: the Learning Center is not open to it yet (D109).
        $settingUp = testBusinessAccount(AccountStatus::KycPending);

        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['published_at' => $at->toIso8601String(), 'notify_partners' => '1']))
            ->assertSessionHasNoErrors();

        $video = LearningVideo::query()->sole();
        expect($video->status)->toBe(LearningVideoStatus::Scheduled);

        // Not yet: Partners do not see it and nobody is told.
        expect(app(PublishDueLearningVideos::class)->handle())->toBe(0);
        $this->actingAs($this->partner)->get(route('learning.show', $video->public_id))->assertNotFound();

        $this->travelTo($at->addMinute());

        expect(app(PublishDueLearningVideos::class)->handle())->toBe(1)
            ->and($video->refresh()->status)->toBe(LearningVideoStatus::Published)
            ->and($video->notified_at)->not->toBeNull();

        Queue::assertPushed(DeliverLearningVideoNotification::class, 1);

        // Delivered: the owner is told once, however often the batch runs.
        $job = Queue::pushed(DeliverLearningVideoNotification::class)->first();
        $job->handle();
        $job->handle();

        expect($this->partner->notifications()->where('type', LearningVideoPublished::class)->count())->toBe(1)
            ->and($settingUp->owner->notifications()->count())->toBe(0);

        // The bell opens the video.
        $row = collect(app(RecentNotifications::class)->forUser($this->partner))->first();
        expect(is_array($row) ? $row['href'] : $row->href)->toBe(route('learning.show', $video->public_id));
    });

    it('unpublishes, archives and deletes, and Partners stop seeing it each time', function () {
        $video = learningVideo();

        $this->actingAs($this->staff)->post(route('admin.learning-center.videos.status', $video->public_id), ['to' => 'unpublished'])->assertRedirect();
        expect($video->refresh()->status)->toBe(LearningVideoStatus::Unpublished);
        $this->actingAs($this->partner)->get(route('learning.show', $video->public_id))->assertNotFound();

        $this->actingAs($this->staff)->post(route('admin.learning-center.videos.status', $video->public_id), ['to' => 'published'])->assertRedirect();
        $this->actingAs($this->partner)->get(route('learning.show', $video->public_id))->assertOk();

        $this->actingAs($this->staff)->post(route('admin.learning-center.videos.status', $video->public_id), ['to' => 'archived'])->assertRedirect();
        expect($video->refresh()->status)->toBe(LearningVideoStatus::Archived);

        $this->actingAs($this->staff)->delete(route('admin.learning-center.videos.destroy', $video->public_id))->assertRedirect();
        expect(LearningVideo::withTrashed()->find($video->id)?->trashed())->toBeTrue();
    });

    it('never deletes a published video: it is unpublished first, and a draft or scheduled one can go', function () {
        $published = learningVideo();

        $this->actingAs($this->staff)
            ->from(route('admin.learning-center.videos.index'))
            ->delete(route('admin.learning-center.videos.destroy', $published->public_id))
            ->assertSessionHasErrors(['video' => __('learning.admin.errors.unpublish_first')]);
        expect($published->refresh()->trashed())->toBeFalse();

        $this->actingAs($this->staff)->post(route('admin.learning-center.videos.status', $published->public_id), ['to' => 'unpublished']);
        $this->actingAs($this->staff)->delete(route('admin.learning-center.videos.destroy', $published->public_id))->assertSessionHasNoErrors();
        expect(LearningVideo::withTrashed()->find($published->id)?->trashed())->toBeTrue();

        foreach ([
            learningVideo(['status' => LearningVideoStatus::Draft, 'published_at' => null]),
            learningVideo(['status' => LearningVideoStatus::Scheduled, 'published_at' => now()->addDay()]),
        ] as $video) {
            $this->actingAs($this->staff)->delete(route('admin.learning-center.videos.destroy', $video->public_id))->assertSessionHasNoErrors();
            expect(LearningVideo::withTrashed()->find($video->id)?->trashed())->toBeTrue();
        }
    });

    it('is for staff who may manage the Learning Center only', function () {
        $this->actingAs($this->partner)->get(route('admin.learning-center.videos.index'))->assertForbidden();
        $this->actingAs(testPlatformStaff(PlatformRole::FinanceManager))->get(route('admin.learning-center.videos.index'))->assertForbidden();

        $this->actingAs($this->staff)
            ->get(route('admin.learning-center.videos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/learning-center/videos/index')->where('can.publish', true));
    });

    it('finds a video for staff by words of its title, description or keywords, as partners find it', function () {
        learningVideo(['title' => 'Welcome to Banij', 'keywords' => ['start']]);
        learningVideo(['title' => 'Handling orders', 'description' => 'Packing and courier booking']);

        $titles = fn (string $typed) => collect($this->actingAs($this->staff)->get(route('admin.learning-center.videos.index', ['search' => $typed]))
            ->assertOk()->viewData('page')['props']['videos']['data'])->pluck('title')->all();

        expect($titles('courier orders'))->toBe(['Handling orders'])
            ->and($titles('start'))->toBe(['Welcome to Banij']);
    });
});

describe('video sources', function () {
    // A link into Banij's own R2 bucket, through R2's API address: private.
    $privateR2 = 'https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com/banij-media/lessons/intro.mp4';

    it('reads each source\'s link and keeps it in one form', function (string $source, string $input, string $url, ?string $providerId, ?string $thumbnail) {
        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['source' => $source, 'url' => $input]))
            ->assertSessionHasNoErrors();

        $video = LearningVideo::query()->sole();

        expect($video->source->value)->toBe($source)
            ->and($video->url)->toBe($url)
            ->and($video->provider_id)->toBe($providerId)
            ->and($video->storage_key)->toBeNull()
            ->and($video->thumbnail_url)->toBe($thumbnail);
    })->with([
        'Bunny Stream play link' => ['bunny', 'https://iframe.mediadelivery.net/play/12345/0F1E2D3C-4B5A-6978-8091-A2B3C4D5E6F7', 'https://iframe.mediadelivery.net/embed/12345/0f1e2d3c-4b5a-6978-8091-a2b3c4d5e6f7', '12345/0f1e2d3c-4b5a-6978-8091-a2b3c4d5e6f7', null],
        'Cloudflare Stream id' => ['cloudflare_stream', '0123456789ABCDEF0123456789abcdef', 'https://iframe.videodelivery.net/0123456789abcdef0123456789abcdef', '0123456789abcdef0123456789abcdef', 'https://videodelivery.net/0123456789abcdef0123456789abcdef/thumbnails/thumbnail.jpg?time=2s&height=360'],
        'Cloudflare Stream watch link' => ['cloudflare_stream', 'https://customer-abc123xyz.cloudflarestream.com/0123456789abcdef0123456789abcdef/watch', 'https://customer-abc123xyz.cloudflarestream.com/0123456789abcdef0123456789abcdef/iframe', '0123456789abcdef0123456789abcdef', 'https://customer-abc123xyz.cloudflarestream.com/0123456789abcdef0123456789abcdef/thumbnails/thumbnail.jpg?time=2s&height=360'],
        'public R2 link' => ['r2', 'https://pub-0a1b2c.r2.dev/lessons/intro.mp4', 'https://pub-0a1b2c.r2.dev/lessons/intro.mp4', null, null],
        'external HLS playlist' => ['url', 'https://cdn.example.com/lesson/index.m3u8', 'https://cdn.example.com/lesson/index.m3u8', null, null],
    ]);

    it('refuses a link that is not of its source, with that source\'s own message', function (string $source, string $input, string $error) use ($privateR2) {
        $input = $input === 'private-r2' ? $privateR2 : $input;

        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['source' => $source, 'url' => $input]))
            ->assertSessionHasErrors(['url' => __('learning.admin.errors.link.'.$error)]);

        expect(LearningVideo::query()->count())->toBe(0);
    })->with([
        'YouTube link as Bunny' => ['bunny', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'bunny'],
        'short Cloudflare id' => ['cloudflare_stream', 'abc123', 'cloudflare_stream'],
        'web page as a file' => ['url', 'https://example.com/lesson', 'url'],
        'plain http file' => ['url', 'http://cdn.example.com/lesson.mp4', 'url'],
        'private R2 link as external' => ['url', 'private-r2', 'url_is_private_r2'],
        'private R2 not connected' => ['r2', 'private-r2', 'r2_not_connected'],
    ]);

    it('takes a private R2 link only into the connected bucket, to a file that is there, never a playlist', function () use ($privateR2) {
        $bucket = learningR2(['lessons/intro/index.m3u8' => '#EXTM3U']);

        foreach (['intro' => 'missing', 'intro.mp4' => 'intro/index.m3u8'] as $from => $to) {
            $this->actingAs($this->staff)
                ->post(route('admin.learning-center.videos.store'), learningPayload(['source' => 'r2', 'url' => str_replace($from, $to, $privateR2)]))
                ->assertSessionHasErrors(['url' => __('learning.admin.errors.link.'.($to === 'missing' ? 'r2_missing' : 'r2_private_hls'))]);
        }

        expect(LearningVideo::query()->count())->toBe(0)->and($bucket->allFiles())->toBe(['lessons/intro/index.m3u8']);
    });

    it('moves a private R2 video to a name nobody can know, and never says it', function () use ($privateR2) {
        $bucket = learningR2(['lessons/intro.mp4' => $film = random_bytes(5000)]);

        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['source' => 'r2', 'url' => $privateR2]))
            ->assertSessionHasNoErrors();

        $video = LearningVideo::query()->sole();

        expect($video->storage_key)->toMatch('#^learning-private/[0-9a-f]{40}\.mp4$#')
            ->and($bucket->allFiles())->toBe([$video->storage_key])
            ->and($bucket->get($video->storage_key))->toBe($film)
            // Staff still see the link they gave.
            ->and($video->url)->toBe($privateR2);

        $pages = [
            $this->get(route('admin.learning-center.videos.index')),
            $this->get(route('admin.learning-center.videos.edit', $video->public_id)),
            $this->getJson(route('admin.learning-center.videos.metadata', ['url' => $privateR2]))
                ->assertJsonPath('data.read_url', route('admin.learning-center.videos.file', $video->public_id)),
            $this->get(route('admin.learning-center.videos.file', $video->public_id))->assertStatus(206),
            $this->actingAs($this->partner)->get(route('learning.show', $video->public_id))->assertInertia(fn (Assert $page) => $page
                ->where('video.player.private', true)
                ->where('video.player.src', route('learning.stream', $video->public_id))),
            $this->get(route('learning.stream', $video->public_id))->assertStatus(206),
        ];

        foreach ($pages as $page) {
            expect($page->baseResponse instanceof StreamedResponse ? '' : (string) $page->getContent())->not->toContain(basename($video->storage_key))
                ->and((string) $page->headers)->not->toContain('learning-private')->not->toContain('cloudflarestorage');
        }
    });

    it('keeps its place when the video is saved again, or its link is used for another', function () use ($privateR2) {
        $bucket = learningR2(['lessons/intro.mp4' => 'film']);
        $save = fn (array $with = []) => learningPayload(['source' => 'r2', 'url' => $privateR2, ...$with]);

        $this->actingAs($this->staff)->post(route('admin.learning-center.videos.store'), $save())->assertSessionHasNoErrors();
        $video = LearningVideo::query()->sole();
        $key = $video->storage_key;

        $this->patch(route('admin.learning-center.videos.update', $video->public_id), $save(['title' => 'A better title']))->assertSessionHasNoErrors();
        $this->post(route('admin.learning-center.videos.store'), $save(['title' => 'The same film again']))->assertSessionHasNoErrors();

        expect(LearningVideo::query()->pluck('storage_key')->unique()->all())->toBe([$key])
            ->and($bucket->allFiles())->toBe([$key]);
    });

    it('saves nothing, and loses nothing, when R2 will not move it', function () use ($privateR2) {
        $bucket = learningR2(['lessons/intro.mp4' => 'film'], copies: false);

        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['source' => 'r2', 'url' => $privateR2]))
            ->assertSessionHasErrors(['url' => __('learning.admin.errors.link.r2_not_moved')]);

        expect(LearningVideo::query()->count())->toBe(0)->and($bucket->allFiles())->toBe(['lessons/intro.mp4']);
    });

    it('leaves a file Banij shows somewhere else where it is', function () use ($privateR2) {
        $bucket = learningR2(['lessons/intro.mp4' => 'film']);
        learningVideo(['source' => 'url', 'url' => 'https://media.example/lessons/intro.mp4']);

        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['source' => 'r2', 'url' => $privateR2]))
            ->assertSessionHasNoErrors();

        expect($bucket->allFiles())->toHaveCount(2)->toContain('lessons/intro.mp4');
    });

    it('plays a private video through Banij, a part at a time, to signed-in Partners only', function () {
        $film = random_bytes(PrivateR2Videos::PART_BYTES + 1000);
        learningR2(['learning-private/abc.mp4' => $film]);
        $video = learningVideo(['source' => 'r2', 'url' => 'https://x.test/a.mp4', 'storage_key' => 'learning-private/abc.mp4']);
        $total = strlen($film);
        $part = fn (?string $range) => $this->actingAs($this->partner)->get(route('learning.stream', $video->public_id), $range === null ? [] : ['Range' => $range]);
        $most = PrivateR2Videos::PART_BYTES;

        foreach ([
            // Safari first asks for two bytes, to see that parts can be had.
            'bytes=0-1' => [0, 1],
            // Chrome and Firefox ask for all of it, and go on by themselves.
            'bytes=0-' => [0, $most - 1],
            'bytes='.$most.'-' => [$most, $total - 1],
            'bytes=0-'.($total - 1) => [0, $most - 1],
            'bytes=100-199' => [100, 199],
            // The index some films have at their end.
            'bytes=-500' => [$total - 500, $total - 1],
            'bytes=1-2,5-9' => [1, 2],
            'lines=1-2' => [0, $most - 1],
        ] as $range => [$from, $to]) {
            $answer = $part($range)->assertStatus(206)
                ->assertHeader('Content-Range', "bytes {$from}-{$to}/{$total}")
                ->assertHeader('Content-Length', (string) ($to - $from + 1))
                ->assertHeader('Content-Type', 'video/mp4')
                ->assertHeader('Cache-Control', 'no-store, private')
                ->assertHeader('Accept-Ranges', 'bytes');

            expect($answer->streamedContent() === substr($film, $from, $to - $from + 1))->toBeTrue();
        }

        $part("bytes={$total}-")->assertStatus(416);

        // A video that is not live, somebody signed out, and staff's own address.
        $this->get(route('admin.learning-center.videos.file', $video->public_id))->assertForbidden();
        $video->update(['status' => LearningVideoStatus::Unpublished]);
        $part(null)->assertNotFound();
        $video->update(['status' => LearningVideoStatus::Published]);
        auth()->logout();
        $this->get(route('learning.stream', $video->public_id))->assertRedirect();
    });

    it('is not for a video that is not a private R2 one, and says little when R2 is away', function () {
        $this->actingAs($this->partner)->get(route('learning.stream', learningVideo()->public_id))->assertNotFound();

        Exceptions::fake();
        learningR2([]);
        $video = learningVideo(['source' => 'r2', 'url' => 'https://x.test/a.mp4', 'storage_key' => 'learning-private/gone.mp4']);

        $this->get(route('learning.stream', $video->public_id))->assertStatus(503);
        Exceptions::assertReported(fn (RuntimeException $said) => ! str_contains($said->getMessage(), 'gone') && $said->getPrevious() === null);
    });

    it('moves the private videos from before to names nobody can know, once', function () {
        $bucket = learningR2(['lessons/one.mp4' => 'one', 'lessons/two.mp4' => 'two', 'learning-private/done.mp4' => 'done']);
        $one = learningVideo(['source' => 'r2', 'url' => 'https://x.test/one.mp4', 'storage_key' => 'lessons/one.mp4']);
        $same = learningVideo(['source' => 'r2', 'url' => 'https://x.test/one.mp4', 'storage_key' => 'lessons/one.mp4']);
        $lost = learningVideo(['source' => 'r2', 'url' => 'https://x.test/lost.mp4', 'storage_key' => 'lessons/lost.mp4']);
        $done = learningVideo(['source' => 'r2', 'url' => 'https://x.test/done.mp4', 'storage_key' => 'learning-private/done.mp4']);

        // One is not there: said, left as it is, and the others go on.
        $this->artisan('learning:hide-private-videos')->assertFailed()->doesntExpectOutputToContain('one.mp4')->doesntExpectOutputToContain('lost.mp4');

        expect($one->refresh()->storage_key)->toStartWith('learning-private/')->toBe($same->refresh()->storage_key)
            ->and($lost->refresh()->storage_key)->toBe('lessons/lost.mp4')
            ->and($done->refresh()->storage_key)->toBe('learning-private/done.mp4')
            ->and($bucket->get($one->storage_key))->toBe('one')
            // Nobody asked for the other file in that folder to be touched.
            ->and($bucket->exists('lessons/one.mp4'))->toBeFalse()->and($bucket->exists('lessons/two.mp4'))->toBeTrue();

        $lost->delete();
        $key = $one->storage_key;
        $this->artisan('learning:hide-private-videos')->assertSuccessful();
        expect($one->refresh()->storage_key)->toBe($key);
    });

    it('tells the admin form which source a link is, with a picture where the provider has one', function () {
        $this->actingAs($this->staff)
            ->getJson(route('admin.learning-center.videos.metadata', ['url' => 'https://iframe.videodelivery.net/0123456789abcdef0123456789abcdef']))
            ->assertOk()
            ->assertJsonPath('data.source', 'cloudflare_stream')
            ->assertJsonPath('data.thumbnail_url', 'https://videodelivery.net/0123456789abcdef0123456789abcdef/thumbnails/thumbnail.jpg?time=2s&height=360');

        $this->actingAs($this->staff)
            ->getJson(route('admin.learning-center.videos.metadata', ['url' => 'https://pub-0a1b2c.r2.dev/lessons/intro.mp4']))
            ->assertOk()
            ->assertJsonPath('data.source', 'r2')
            ->assertJsonPath('data.read_url', 'https://pub-0a1b2c.r2.dev/lessons/intro.mp4');
    });
});

describe('managing categories', function () {
    it('starts with the thirteen categories, in English and Bangla', function () {
        expect(LearningCategory::query()->count())->toBe(13)
            ->and(LearningCategory::query()->ordered()->first()->name)->toBe('Getting Started')
            ->and(LearningCategory::query()->where('slug', 'getting-started')->value('name_bn'))->toBe('শুরু করা');
    });

    it('adds, renames, moves, hides and deletes a category — but never one with videos', function () {
        $this->actingAs($this->staff)->post(route('admin.learning-center.categories.store'), ['name' => 'Live classes', 'name_bn' => 'লাইভ ক্লাস'])->assertRedirect();
        $new = LearningCategory::query()->where('name', 'Live classes')->sole();
        expect($new->sort_order)->toBe(14);

        $this->actingAs($this->staff)->post(route('admin.learning-center.categories.move', $new->public_id), ['direction' => 'up']);
        expect($new->refresh()->sort_order)->toBe(13);

        $video = learningVideo(['learning_category_id' => $new->id]);
        $this->actingAs($this->partner)->get(route('learning.show', $video->public_id))->assertOk();

        // Turned off, its videos are hidden.
        $this->actingAs($this->staff)->post(route('admin.learning-center.categories.toggle', $new->public_id), ['enabled' => 0]);
        $this->actingAs($this->partner)->get(route('learning.show', $video->public_id))->assertNotFound();

        $this->actingAs($this->staff)->delete(route('admin.learning-center.categories.destroy', $new->public_id))->assertSessionHasErrors('category');

        $video->forceDelete();
        $this->actingAs($this->staff)->delete(route('admin.learning-center.categories.destroy', $new->public_id))->assertSessionHasNoErrors();
        expect(LearningCategory::query()->whereKey($new->id)->exists())->toBeFalse();
    });
});

describe('the Partner\'s Learning Center', function () {
    it('lists only what is published, searches, filters by category and by the person\'s progress, and sorts', function () {
        $intro = learningVideo(['title' => 'Welcome to Banij', 'keywords' => ['start']]);
        $orders = learningVideo(['title' => 'Handling orders', 'learning_category_id' => LearningCategory::query()->where('slug', 'order-management')->value('id'), 'views_count' => 50, 'published_at' => now()->subDays(3)]);
        $done = learningVideo(['title' => 'Wallet basics', 'published_at' => now()->subDays(5)]);
        learningVideo(['title' => 'Draft lesson', 'status' => LearningVideoStatus::Draft]);
        learningVideo(['title' => 'Coming soon', 'status' => LearningVideoStatus::Scheduled, 'published_at' => now()->addDay()]);

        LearningVideoProgress::create(['learning_video_id' => $intro->id, 'user_id' => $this->partner->id, 'percent' => 40, 'watched_seconds' => 40, 'started_at' => now(), 'last_watched_at' => now()]);
        LearningVideoProgress::create(['learning_video_id' => $done->id, 'user_id' => $this->partner->id, 'percent' => 95, 'watched_seconds' => 95, 'started_at' => now(), 'last_watched_at' => now(), 'completed_at' => now()]);

        $titles = fn (array $query = []) => collect($this->actingAs($this->partner)->get(route('learning.index', $query))->assertOk()->viewData('page')['props']['videos'])->pluck('title')->all();

        expect($titles())->toBe(['Welcome to Banij', 'Handling orders', 'Wallet basics'])
            ->and($titles(['search' => 'start']))->toBe(['Welcome to Banij'])
            // A word of the title and a keyword, in either order.
            ->and($titles(['search' => 'start banij']))->toBe(['Welcome to Banij'])
            ->and($titles(['category' => LearningCategory::query()->where('slug', 'order-management')->value('public_id')]))->toBe(['Handling orders'])
            ->and($titles(['learning' => 'continue']))->toBe(['Welcome to Banij'])
            ->and($titles(['learning' => 'completed']))->toBe(['Wallet basics'])
            ->and($titles(['learning' => 'not_started']))->toBe(['Handling orders'])
            ->and($titles(['sort' => 'oldest']))->toBe(['Wallet basics', 'Handling orders', 'Welcome to Banij'])
            ->and($titles(['sort' => 'popular'])[0])->toBe('Handling orders');
    });

    it('loads more a page at a time', function () {
        foreach (range(1, 14) as $n) {
            learningVideo(['published_at' => now()->subMinutes($n)]);
        }

        $this->actingAs($this->partner)->get(route('learning.index'))
            ->assertInertia(fn (Assert $page) => $page->has('videos', 12)->where('pagination.last_page', 2));

        $this->actingAs($this->partner)->getJson(route('learning.more', ['page' => 2]))
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('page', 2);
    });

    it('opens a lesson with its player and notes, beside every lesson in category order and the person\'s own progress', function () {
        $orders = LearningCategory::query()->where('slug', 'order-management')->firstOrFail();
        $handling = learningVideo(['title' => 'Handling orders', 'learning_category_id' => $orders->id, 'priority' => 9]);
        $first = learningVideo(['title' => 'First', 'priority' => 3, 'description' => '<p>Watch it <strong>once</strong>.</p><ul><li>Then try it</li></ul>']);
        $second = learningVideo(['title' => 'Second', 'priority' => 2]);
        learningVideo(['title' => 'Draft', 'status' => LearningVideoStatus::Draft]);
        LearningVideoProgress::create(['learning_video_id' => $handling->id, 'user_id' => $this->partner->id, 'percent' => 95, 'watched_seconds' => 95, 'started_at' => now(), 'last_watched_at' => now(), 'completed_at' => now()]);

        $this->actingAs($this->partner)
            ->get(route('learning.show', $first->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('learning/show')
                ->where('video.player.source', 'youtube')
                ->where('video.player.provider_id', 'dQw4w9WgXcQ')
                ->where('video.notes', '<p>Watch it <strong>once</strong>.</p><ul><li>Then try it</li></ul>')
                ->where('lessons', fn ($lessons) => collect($lessons)->pluck('title')->all() === ['First', 'Second', 'Handling orders'])
                ->where('lessons.2.category.name', 'Order Management')
                ->where('lessons.2.duration_seconds', 100)
                ->where('lessons.2.url', route('learning.show', $handling->public_id))
                ->where("watched.{$handling->public_id}.completed", true)
                ->missing("watched.{$second->public_id}"));
    });

    it('sends the list of lessons once, and again only after a lesson changes', function () {
        $first = learningVideo(['title' => 'First']);
        $second = learningVideo(['title' => 'Second']);
        $visit = fn (?string $held) => $this->actingAs($this->partner)->get(route('learning.show', $second->public_id), array_filter([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Except-Once-Props' => $held,
        ]));

        $key = collect($visit(null)->assertOk()->json('onceProps'))->search(fn (array $once) => $once['prop'] === 'lessons');

        expect($key)->toStartWith('learning-lessons-partners-en-')
            ->and($visit($key)->json('props'))->not->toHaveKey('lessons')->toHaveKey('video');

        app(ChangeLearningVideoStatus::class)->handle($this->staff, $first, LearningVideoStatus::Unpublished);

        $again = $visit($key)->assertOk();

        expect(collect($again->json('props.lessons'))->pluck('title')->all())->toBe(['Second'])
            ->and($again->json('onceProps'))->not->toHaveKey($key);
    });

    it('opens on activation, like the rest of the Partner panel (D109)', function () {
        $video = learningVideo();
        $onboarding = testBusinessAccount(AccountStatus::KycPending);

        $this->actingAs($onboarding->owner)->get(route('learning.index'))->assertRedirect(route('onboarding.status'));
        $this->actingAs($onboarding->owner)->get(route('learning.show', $video->public_id))->assertRedirect(route('onboarding.status'));
    });

    it('puts the newest dashboard videos at the bottom of the dashboard', function () {
        foreach (range(1, 5) as $n) {
            learningVideo(['title' => 'Dash '.$n, 'published_at' => now()->subMinutes($n)]);
        }
        learningVideo(['title' => 'Hidden from dashboard', 'show_on_dashboard' => false]);

        $this->actingAs($this->partner)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->missing('learning')
                ->loadDeferredProps('learning', fn (Assert $loaded) => $loaded
                    ->has('learning.videos', 4)
                    ->where('learning.videos.0.title', 'Dash 1')));
    });
});

describe('watching', function () {
    /** The clock caps what a report may add, so every travel() below must move a frozen clock, not the real one. */
    beforeEach(fn () => $this->freezeTime());

    it('counts a view when playback starts — once in half an hour — never for opening the page', function () {
        $video = learningVideo();

        $this->actingAs($this->partner)->get(route('learning.show', $video->public_id))->assertOk();
        expect(LearningVideoView::query()->count())->toBe(0);

        $play = fn () => $this->actingAs($this->partner)->postJson(route('learning.progress', $video->public_id), ['event' => 'play', 'position' => 0, 'duration' => 100, 'watched' => 0]);

        $play()->assertOk();
        $play()->assertOk();

        expect(LearningVideoView::query()->count())->toBe(1)
            ->and($video->refresh()->views_count)->toBe(1);

        $this->travel(31)->minutes();
        $play();

        expect($video->refresh()->views_count)->toBe(2);
    });

    it('completes a video once 90% of it was played — replaying a part, or jumping to the end, is not watching it', function () {
        $video = learningVideo(['duration_seconds' => 100]);
        $report = fn (string $event, int $position, int $watched, array $segments = []) => $this->actingAs($this->partner)
            ->postJson(route('learning.progress', $video->public_id), ['event' => $event, 'position' => $position, 'duration' => 100, 'watched' => $watched, 'segments' => $segments]);

        $report('play', 0, 0);

        // Jumping to the end: nothing played, nothing finished.
        $this->travel(10)->seconds();
        $report('ended', 100, 0)->assertJsonPath('data.completed', false)->assertJsonPath('data.percent', 0);

        // The first twenty seconds, five times over, is still twenty seconds of the video.
        foreach (range(1, 5) as $time) {
            foreach ([[0, 10], [10, 20]] as $segment) {
                $this->travel(10)->seconds();
                $last = $report('progress', $segment[1], 10, [$segment]);
            }
        }

        $last->assertJsonPath('data.percent', 20)->assertJsonPath('data.completed', false);

        // The rest, played in real time.
        foreach (range(2, 9) as $step) {
            $this->travel(10)->seconds();
            $last = $report('progress', ($step + 1) * 10, 10, [[$step * 10, ($step + 1) * 10]]);
        }

        $last->assertJsonPath('data.completed', true)->assertJsonPath('data.percent', 100);

        $progress = LearningVideoProgress::query()->sole();
        expect($progress->watched_ranges)->toBe([[0, 100]])
            ->and($progress->watched_seconds)->toBe(180)
            ->and($progress->completed_at)->not->toBeNull()
            ->and($progress->business_account_id)->toBe($this->account->id);
    });

    it('adds no more than the clock allows, and never takes a player\'s length over Banij\'s', function () {
        $video = learningVideo(['duration_seconds' => 600]);
        $record = app(RecordLearningProgress::class);

        // Ten minutes claimed at once, with a ten-second "length": nothing gained, the position kept.
        $record->handle(LearningViewer::partner($this->partner, $this->account), $video, 'progress', 300, 10, 600, [[0, 600]]);
        $progress = LearningVideoProgress::query()->sole();

        expect($progress->watched_seconds)->toBe(0)
            ->and($progress->percent)->toBe(0)
            ->and($progress->duration_seconds)->toBe(600)
            ->and($progress->position_seconds)->toBe(300);

        // Ten seconds later, at most twenty (the fastest speed) can be added.
        $this->travel(10)->seconds();
        $record->handle(LearningViewer::partner($this->partner, $this->account), $video, 'progress', 320, 600, 600, [[0, 600]]);

        expect($progress->refresh()->watched_seconds)->toBe(20)
            ->and($progress->watched_ranges)->toBe([[0, 20]]);

        // A second tab reporting at the same moment adds nothing more.
        $record->handle(LearningViewer::partner($this->partner, $this->account), $video, 'progress', 330, 600, 10, [[20, 30]]);

        expect($progress->refresh()->watched_seconds)->toBe(20)
            ->and($progress->watched_ranges)->toBe([[0, 20]])
            ->and($progress->completed_at)->toBeNull();
    });

    it('joins the stretches played, whole seconds inside the video', function () {
        expect(RecordLearningProgress::join([[30, 40], [0, 10], [10, 20], [39, 45], [60, 70]]))->toBe([[0, 20], [30, 45], [60, 70]])
            ->and(RecordLearningProgress::clip([[-5, 10.7], [95.2, 140]], 100, 60))->toBe([[0, 10], [95, 100]])
            ->and(RecordLearningProgress::clip([[0, 50], [50, 100]], 100, 60))->toBe([[0, 50], [50, 60]]);
    });

    it('refuses progress on a video a Partner cannot see', function () {
        $draft = learningVideo(['status' => LearningVideoStatus::Draft]);

        $this->actingAs($this->partner)
            ->postJson(route('learning.progress', $draft->public_id), ['event' => 'play', 'position' => 0, 'watched' => 0])
            ->assertNotFound();
    });
});

describe('analytics', function () {
    it('reports views, unique viewers, completion and each Partner\'s activity from real playback', function () {
        $video = learningVideo(['duration_seconds' => 100]);
        $other = BusinessAccount::factory()->create();

        foreach ([$this->partner, $other->owner] as $user) {
            $account = $user->is($this->partner) ? $this->account : $other;
            app(RecordLearningProgress::class)->handle(LearningViewer::partner($user, $account), $video, 'play', 0, 100, 0);
        }

        foreach (range(0, 9) as $step) {
            $this->travel(10)->seconds();
            app(RecordLearningProgress::class)->handle(LearningViewer::partner($this->partner, $this->account), $video, 'progress', ($step + 1) * 10, 100, 10, [[$step * 10, ($step + 1) * 10]]);
        }

        $this->actingAs($this->staff)
            ->get(route('admin.learning-center.analytics', ['period' => 'all']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/learning-center/analytics')
                ->missing('report')
                ->loadDeferredProps(fn (Assert $loaded) => $loaded
                    ->where('report.totals.views', 2)
                    ->where('report.totals.viewers', 2)
                    ->where('report.totals.completion_rate', '50.0%')
                    ->where('report.top_videos.0.views', 2)
                    ->has('report.partners', 2)));
    });

    it('runs the publishing sweep every minute, on one server, never overlapping', function () {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'Publish learning videos whose scheduled time has come');

        expect($event)->not->toBeNull()
            ->and($event->onOneServer)->toBeTrue()
            ->and($event->withoutOverlapping)->toBeTrue();
    });
});

describe('who a video is for (D112)', function () {
    beforeEach(function () {
        $this->vendor = Supplier::factory()->create();
        $this->forPartners = learningVideo(['title' => 'For partners', 'audience' => LearningAudience::Partners]);
        $this->forVendors = learningVideo(['title' => 'For vendors', 'audience' => LearningAudience::Vendors]);
        $this->forEveryone = learningVideo(['title' => 'For everyone', 'audience' => LearningAudience::Everyone]);
    });

    it('saves who a video is for, and refuses anyone else', function () {
        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['title' => 'Vendor lesson', 'audience' => 'vendors']))
            ->assertSessionHasNoErrors();

        expect(LearningVideo::query()->where('title', 'Vendor lesson')->sole()->audience)->toBe(LearningAudience::Vendors);

        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['title' => 'Nobody', 'audience' => 'customers']))
            ->assertSessionHasErrors('audience');

        // Staff can list the videos by who they are for.
        $this->actingAs($this->staff)
            ->get(route('admin.learning-center.videos.index', ['audience' => 'vendors']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('videos.data', 2)
                ->where('videos.data.0.audience', 'vendors')
                ->where('videos.data.0.audience_label', 'Vendors'));
    });

    it('shows a partner only what is for partners, and nothing meant for vendors alone', function () {
        $this->actingAs($this->partner)
            ->get(route('learning.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('learning/index')
                ->where('index_url', route('learning.index'))
                ->where('videos', fn ($videos) => collect($videos)->pluck('title')->sort()->values()->all() === ['For everyone', 'For partners']));

        $this->actingAs($this->partner)->get(route('learning.show', $this->forVendors->public_id))->assertNotFound();
        $this->actingAs($this->partner)
            ->postJson(route('learning.progress', $this->forVendors->public_id), ['event' => 'play', 'position' => 0, 'watched' => 0])
            ->assertNotFound();
        $this->actingAs($this->partner)->get(route('learning.show', $this->forEveryone->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('lessons', fn ($lessons) => collect($lessons)->pluck('title')->sort()->values()->all() === ['For everyone', 'For partners']));
    });

    it('gives an approved vendor their own Learning Center, with only what is for vendors', function () {
        $this->actingAs($this->vendor, 'supplier')
            ->get(route('supplier.learning.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('supplier/learning/index')
                ->where('index_url', route('supplier.learning.index'))
                ->where('more_url', route('supplier.learning.more'))
                ->where('videos', fn ($videos) => collect($videos)->pluck('title')->sort()->values()->all() === ['For everyone', 'For vendors'])
                // The category counts only what vendors may watch.
                ->where('categories', fn ($categories) => collect($categories)->firstWhere('id', $this->category->public_id)['videos'] === 2)
                ->where('videos.0.url', fn (string $url) => str_starts_with($url, route('supplier.learning.index'))));

        $this->actingAs($this->vendor, 'supplier')
            ->get(route('supplier.learning.show', $this->forVendors->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('supplier/learning/show')
                ->where('progress_url', route('supplier.learning.progress', $this->forVendors->public_id))
                // Beside it, the lessons for vendors only, each opening in the vendor panel.
                ->where('lessons', fn ($lessons) => collect($lessons)->pluck('title')->sort()->values()->all() === ['For everyone', 'For vendors'])
                ->where('lessons.0.url', fn (string $url) => str_starts_with($url, route('supplier.learning.index'))));

        $this->actingAs($this->vendor, 'supplier')->get(route('supplier.learning.show', $this->forPartners->public_id))->assertNotFound();
        $this->actingAs($this->vendor, 'supplier')
            ->postJson(route('supplier.learning.progress', $this->forPartners->public_id), ['event' => 'play', 'position' => 0, 'watched' => 0])
            ->assertNotFound();

        // Not yet approved: not theirs to open.
        $pending = Supplier::factory()->underReview()->create();
        expect($this->actingAs($pending, 'supplier')->get(route('supplier.learning.index'))->isOk())->toBeFalse();
    });

    it('keeps a vendor\'s progress under their vendor login, and counts them in the analytics', function () {
        $this->actingAs($this->vendor, 'supplier')
            ->postJson(route('supplier.learning.progress', $this->forEveryone->public_id), ['event' => 'play', 'position' => 0, 'watched' => 0])
            ->assertOk();
        app(RecordLearningProgress::class)->handle(LearningViewer::partner($this->partner, $this->account), $this->forEveryone, 'play', 0, 100, 0);

        $vendorRow = LearningVideoProgress::query()->where('supplier_id', $this->vendor->id)->sole();
        expect($vendorRow->user_id)->toBeNull()
            ->and($vendorRow->business_account_id)->toBeNull()
            ->and(LearningVideoView::query()->where('supplier_id', $this->vendor->id)->count())->toBe(1);

        // The vendor sees their own progress, never the partner's.
        $this->actingAs($this->vendor, 'supplier')
            ->get(route('supplier.learning.show', $this->forEveryone->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('video.progress.position_seconds', 0));

        $this->actingAs($this->staff)
            ->get(route('admin.learning-center.analytics', ['period' => 'all']))
            ->assertInertia(fn (Assert $page) => $page
                ->loadDeferredProps(fn (Assert $loaded) => $loaded
                    ->where('report.totals.views', 2)
                    ->where('report.totals.viewers', 2)
                    ->where('report.totals.learners', 2)
                    // Partner activity lists businesses only.
                    ->has('report.partners', 1)));
    });

    it('tells only those a video is for, and the vendor\'s bell opens it in their panel', function () {
        Queue::fake();
        $suspended = Supplier::factory()->suspended()->create();

        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['title' => 'Vendors only', 'audience' => 'vendors', 'notify_partners' => '1']))
            ->assertSessionHasNoErrors();
        $video = LearningVideo::query()->where('title', 'Vendors only')->sole();

        Queue::assertPushed(DeliverLearningVideoNotification::class, 1);
        Queue::pushed(DeliverLearningVideoNotification::class)->each->handle();

        expect($this->vendor->notifications()->where('type', LearningVideoPublished::class)->count())->toBe(1)
            ->and($suspended->notifications()->count())->toBe(0)
            ->and($this->partner->notifications()->count())->toBe(0);

        $this->actingAs($this->vendor, 'supplier')
            ->get(route('supplier.notifications.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('notifications.0.href', route('supplier.learning.show', $video->public_id)));

        // For both: partners and vendors are each told, once.
        $this->actingAs($this->staff)
            ->post(route('admin.learning-center.videos.store'), learningPayload(['title' => 'Both', 'audience' => 'everyone', 'notify_partners' => '1']))
            ->assertSessionHasNoErrors();
        Queue::pushed(DeliverLearningVideoNotification::class)->each->handle();

        expect($this->vendor->notifications()->where('type', LearningVideoPublished::class)->count())->toBe(2)
            ->and($this->partner->notifications()->where('type', LearningVideoPublished::class)->count())->toBe(1);
    });

    it('keeps a video meant for vendors off the partner dashboard', function () {
        LearningVideo::query()->update(['show_on_dashboard' => true]);

        $this->actingAs($this->partner)
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->loadDeferredProps('learning', fn (Assert $loaded) => $loaded
                    ->where('learning.videos', fn ($videos) => ! collect($videos)->pluck('title')->contains('For vendors'))));
    });
});
