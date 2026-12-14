<?php

namespace App\Domain\Learning\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Learning\Data\LearningVideoInput;
use App\Domain\Learning\Enums\LearningVideoSource;
use App\Domain\Learning\Enums\LearningVideoStatus;
use App\Domain\Learning\LearningCache;
use App\Domain\Learning\Models\LearningVideo;
use App\Domain\Learning\Policies\LearningCenterPolicy;
use App\Domain\Learning\VideoLinks;
use App\Domain\Storage\Actions\StoreManagedFile;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Add or change a learning video (decided 2026-12-14).
 *
 * The status staff pick is made true to the clock: "published" with a time
 * still to come is scheduled, "published" with no time is published now, and
 * "scheduled" needs a time to come. The link is read for its provider and id,
 * and a provider's thumbnail is used unless staff uploaded one. Uploads go to
 * Banij's managed storage (Cloudflare R2 when it is set up), publicly
 * readable, as a player needs. Partners are told once, when the video first
 * goes live with "Notify partners" ticked.
 */
class SaveLearningVideo
{
    public const PURPOSE_VIDEO = 'learning-videos';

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

        $providerId = VideoLinks::providerId($input->source, $input->url);

        if (in_array($input->source, [LearningVideoSource::Youtube, LearningVideoSource::Vimeo], true) && $providerId === null) {
            throw ValidationException::withMessages(['url' => __('learning.admin.errors.link_not_recognised')]);
        }

        if ($input->source === LearningVideoSource::Upload && $input->videoFile === null && $video?->video_file_id === null) {
            throw ValidationException::withMessages(['video_file' => __('learning.admin.errors.video_file_required')]);
        }

        // Vimeo says what its thumbnail and length are; asked once, outside the transaction.
        $vimeo = $input->source === LearningVideoSource::Vimeo ? app(FetchVideoMetadata::class)->handle((string) $input->url) : null;

        $before = $video === null ? null : $this->snapshot($video);
        $wasLive = $video?->status === LearningVideoStatus::Published;

        $saved = $this->database->transaction(function () use ($actor, $input, $video, $status, $publishedAt, $providerId, $vimeo): LearningVideo {
            $video ??= new LearningVideo(['created_by' => $actor->id]);

            $video->fill([
                'learning_category_id' => $input->categoryId,
                'title' => trim($input->title),
                'description' => $input->description === null ? null : trim($input->description),
                'source' => $input->source,
                'url' => $input->source->isLink() ? trim((string) $input->url) : null,
                'provider_id' => $providerId,
                'duration_seconds' => $input->durationSeconds,
                'keywords' => $input->keywords,
                'priority' => $input->priority,
                'published_at' => $publishedAt,
                'is_featured' => $input->isFeatured,
                'show_on_dashboard' => $input->showOnDashboard,
                'notify_partners' => $input->notifyPartners,
                'status' => $status,
                'updated_by' => $actor->id,
            ]);

            if ($input->source === LearningVideoSource::Upload && $input->videoFile !== null) {
                $video->video_file_id = $this->files->handle(
                    file: $input->videoFile,
                    purpose: self::PURPOSE_VIDEO,
                    visibility: StorageVisibility::Public,
                    allowedMimeTypes: VideoLinks::VIDEO_TYPES,
                    maxBytes: PHP_INT_MAX,
                    createdBy: $actor->id,
                )->id;
            }

            if ($input->source !== LearningVideoSource::Upload) {
                $video->video_file_id = null;
            }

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
            $video->thumbnail_url = match ($input->source) {
                LearningVideoSource::Youtube => VideoLinks::youtubeThumbnail((string) $providerId),
                LearningVideoSource::Vimeo => $vimeo['thumbnail_url'] ?? $video->thumbnail_url,
                default => null,
            };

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
        ];
    }
}
