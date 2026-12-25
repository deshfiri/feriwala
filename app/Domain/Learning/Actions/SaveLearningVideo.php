<?php

namespace App\Domain\Learning\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Learning\Data\LearningVideoInput;
use App\Domain\Learning\Enums\LearningVideoSource;
use App\Domain\Learning\Enums\LearningVideoStatus;
use App\Domain\Learning\LearningCache;
use App\Domain\Learning\LessonNotes;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\Policies\LearningCenterPolicy;
use App\Domain\Learning\PrivateR2Videos;
use App\Domain\Learning\VideoLinks;
use App\Domain\Storage\Actions\StoreManagedFile;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Add or change a learning video (decided 2026-12-14).
 *
 * The status staff pick is made true to the clock: "published" with a time
 * still to come is scheduled, "published" with no time is published now, and
 * "scheduled" needs a time to come. The link is checked for its source and
 * kept canonical with the provider's id (decided 2026-12-15: YouTube, Vimeo,
 * Bunny Stream, Cloudflare Stream, Cloudflare R2 or another MP4/HLS link; no
 * upload). A link into Banij's own R2 bucket must be one Banij can sign and
 * must lead to a file. The provider's thumbnail is used unless staff
 * uploaded one to Banij's managed storage. Partners are told once, when the
 * video first goes live with "Notify partners" ticked.
 */
class SaveLearningVideo
{
    public const PURPOSE_THUMBNAIL = 'learning-thumbnails';

    public function __construct(
        protected StoreManagedFile $files,
        protected NotifyPartnersOfLearningVideo $notify,
        protected LearningCache $cache,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @throws ValidationException
     */
    public function handle(User $actor, LearningVideoInput $input, ?LearningVideo $video = null): LearningVideo
    {
        LearningCenterPolicy::authorize($video === null ? LearningCenterPolicy::canCreate($actor) : LearningCenterPolicy::canEdit($actor));

        [$status, $publishedAt] = $this->settle($input->status, $input->publishedAt, $video);

        // Anything but a draft or the status it already had is a publication decision.
        if ($status !== LearningVideoStatus::Draft && $status !== $video?->status) {
            LearningCenterPolicy::authorize(LearningCenterPolicy::canPublish($actor), 'You may not publish learning videos.');
        }

        $link = $this->link($input);

        // Vimeo says what its thumbnail and length are; asked once, outside the transaction.
        $vimeo = $input->source === LearningVideoSource::Vimeo ? app(FetchVideoMetadata::class)->handle($link['url']) : null;

        $before = $video === null ? null : $this->snapshot($video);
        $wasLive = $video?->status === LearningVideoStatus::Published;

        $saved = $this->database->transaction(function () use ($actor, $input, $video, $status, $publishedAt, $link, $vimeo): LearningVideo {
            $video ??= new LearningVideo(['created_by' => $actor->id]);

            $video->fill([
                'learning_category_id' => $input->categoryId,
                'title' => trim($input->title),
                'description' => LessonNotes::forStorage($input->description),
                'source' => $input->source,
                'url' => $link['url'],
                'provider_id' => $link['provider_id'],
                'storage_key' => $link['storage_key'],
                'duration_seconds' => $input->durationSeconds,
                'keywords' => $input->keywords,
                'priority' => $input->priority,
                'published_at' => $publishedAt,
                'is_featured' => $input->isFeatured,
                'show_on_dashboard' => $input->showOnDashboard,
                'notify_partners' => $input->notifyPartners,
                'audience' => $input->audience,
                'status' => $status,
                'updated_by' => $actor->id,
            ]);

            if ($input->thumbnail !== null) {
                $video->thumbnail_file_id = $this->files->handle(
                    file: $input->thumbnail,
                    purpose: self::PURPOSE_THUMBNAIL,
                    visibility: StorageVisibility::Public,
                    allowedMimeTypes: VideoLinks::IMAGE_TYPES,
                    maxBytes: VideoLinks::THUMBNAIL_MAX_BYTES,
                    createdBy: $actor->id,
                )->id;
            } elseif ($input->removeThumbnail) {
                $video->thumbnail_file_id = null;
            }

            // The provider's own thumbnail, found from the link; an uploaded one is shown first.
            $video->thumbnail_url = $input->source === LearningVideoSource::Vimeo
                ? ($vimeo['thumbnail_url'] ?? $video->thumbnail_url)
                : $link['thumbnail_url'];

            // Vimeo tells the length; fill it when staff left it empty.
            if ($video->duration_seconds === null && $vimeo !== null) {
                $video->duration_seconds = $vimeo['duration_seconds'];
            }

            $video->save();

            return $video;
        });

        $this->audit->handle(new AuditEntry(
            action: $before === null ? 'learning.video_created' : 'learning.video_updated',
            actorId: $actor->id,
            auditableType: LearningVideo::class,
            auditableId: $saved->id,
            before: $before,
            after: $this->snapshot($saved),
            module: 'learning_center',
        ));

        $this->cache->bump();

        // A private video plays from its own place now, so the name in its link may go.
        $named = $saved->storage_key === null ? null : VideoLinks::privateR2($saved->url);

        if ($named !== null) {
            DB::afterCommit(fn () => app(PrivateR2Videos::class)->forget($named['key']));
        }

        if ($saved->status === LearningVideoStatus::Published && ! $wasLive) {
            DB::afterCommit(fn () => $this->notify->handle($saved));
        }

        return $saved;
    }

    /**
     * The status and publication time as they really are.
     *
     * @return array{0: LearningVideoStatus, 1: CarbonImmutable|null}
     *
     * @throws ValidationException
     */
    /**
     * The link as it is kept: canonical, with the provider's id, the key of a
     * private R2 file, and the provider's thumbnail where it needs no request.
     *
     * @return array{url: string, provider_id: string|null, storage_key: string|null, thumbnail_url: string|null}
     *
     * @throws ValidationException
     */
    protected function link(LearningVideoInput $input): array
    {
        $url = trim($input->url);

        switch ($input->source) {
            case LearningVideoSource::Youtube:
                $id = VideoLinks::youtubeId($url) ?? $this->refuse('youtube');

                return ['url' => $url, 'provider_id' => $id, 'storage_key' => null, 'thumbnail_url' => VideoLinks::youtubeThumbnail($id)];

            case LearningVideoSource::Vimeo:
                $id = VideoLinks::vimeoId($url) ?? $this->refuse('vimeo');

                return ['url' => $url, 'provider_id' => $id, 'storage_key' => null, 'thumbnail_url' => null];

            case LearningVideoSource::Bunny:
                $id = VideoLinks::bunnyId($url) ?? $this->refuse('bunny');

                return ['url' => VideoLinks::bunnyEmbedUrl($id), 'provider_id' => $id, 'storage_key' => null, 'thumbnail_url' => null];

            case LearningVideoSource::CloudflareStream:
                $stream = VideoLinks::cloudflareStream($url) ?? $this->refuse('cloudflare_stream');

                return [
                    'url' => VideoLinks::cloudflareEmbedUrl($stream['id'], $stream['customer']),
                    'provider_id' => $stream['id'],
                    'storage_key' => null,
                    'thumbnail_url' => VideoLinks::cloudflareThumbnail($stream['id'], $stream['customer']),
                ];

            case LearningVideoSource::R2:
                if (! VideoLinks::isFileLink($url)) {
                    $this->refuse('r2');
                }

                $private = VideoLinks::privateR2($url);

                return [
                    'url' => $url,
                    'provider_id' => null,
                    'storage_key' => $private === null ? null : $this->privatePlace($url, $private),
                    'thumbnail_url' => null,
                ];

            case LearningVideoSource::Url:
                if (! VideoLinks::isFileLink($url)) {
                    $this->refuse('url');
                }

                if (VideoLinks::privateR2($url) !== null) {
                    $this->refuse('url_is_private_r2');
                }

                return ['url' => $url, 'provider_id' => null, 'storage_key' => null, 'thumbnail_url' => null];
        }
    }

    /**
     * Where a private R2 file is kept: under a name nobody can know, which it is
     * given the first time it is saved ({@see PrivateR2Videos}).
     *
     * @param  array{bucket: string, key: string}  $private
     *
     * @throws ValidationException
     */
    protected function privatePlace(string $url, array $private): string
    {
        // Saved before, by this video or another: it no longer has the name in the link.
        $saved = LearningVideo::query()->where('url', $url)->whereNotNull('storage_key')->value('storage_key');

        if (is_string($saved) && PrivateR2Videos::isHidden($saved)) {
            return $saved;
        }

        $r2 = app(PrivateR2Videos::class);

        match (true) {
            VideoLinks::isHls($url) => $this->refuse('r2_private_hls'),
            ! $r2->isConnected($private['bucket']) => $this->refuse('r2_not_connected'),
            ! $r2->exists($private['key']) => $this->refuse('r2_missing'),
            default => null,
        };

        // A link to a file Banij has hidden already: it stays where it is.
        if (PrivateR2Videos::isHidden($private['key'])) {
            return $private['key'];
        }

        try {
            return $r2->hide($private['key']);
        } catch (RuntimeException $exception) {
            report($exception);
            $this->refuse('r2_not_moved');
        }
    }

    /**
     * @throws ValidationException
     */
    protected function refuse(string $error): never
    {
        throw ValidationException::withMessages(['url' => __('learning.admin.errors.link.'.$error)]);
    }

    /**
     * The status a save really leads to, and its date: a future date schedules it.
     *
     * @return array{LearningVideoStatus, CarbonImmutable|null}
     */
    protected function settle(LearningVideoStatus $status, ?CarbonImmutable $at, ?LearningVideo $video): array
    {
        $now = CarbonImmutable::now();

        return match ($status) {
            LearningVideoStatus::Published => $at !== null && $at->isFuture()
                ? [LearningVideoStatus::Scheduled, $at]
                : [LearningVideoStatus::Published, $at ?? ($video?->published_at !== null && ! $video->published_at->isFuture() ? $video->published_at : $now)],
            LearningVideoStatus::Scheduled => $at !== null && $at->isFuture()
                ? [LearningVideoStatus::Scheduled, $at]
                : throw ValidationException::withMessages(['published_at' => __('learning.admin.errors.schedule_in_future')]),
            default => [$status, $at],
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function snapshot(LearningVideo $video): array
    {
        return [
            'title' => $video->title,
            'category' => $video->learning_category_id,
            'source' => $video->source->value,
            'url' => $video->url,
            'status' => $video->status->value,
            'published_at' => $video->published_at?->toIso8601String(),
            'featured' => $video->is_featured,
            'dashboard' => $video->show_on_dashboard,
            'notify' => $video->notify_partners,
            'audience' => $video->audience->value,
        ];
    }
}
