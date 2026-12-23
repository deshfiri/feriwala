<?php

namespace App\Domain\Learning\Data;

use App\Domain\Learning\Enums\LearningAudience;
use App\Domain\Learning\Enums\LearningVideoSource;
use App\Domain\Learning\Enums\LearningVideoStatus;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;

/**
 * A learning video as staff filled it in (decided 2026-12-14). The thumbnail
 * is the one just uploaded; null keeps what the video already has.
 */
readonly class LearningVideoInput
{
    /**
     * @param  list<string>  $keywords
     */
    public function __construct(
        public string $title,
        public ?string $description,
        public int $categoryId,
        public LearningVideoSource $source,
        public string $url,
        public ?UploadedFile $thumbnail,
        public bool $removeThumbnail,
        public ?int $durationSeconds,
        public array $keywords,
        public int $priority,
        public ?CarbonImmutable $publishedAt,
        public bool $isFeatured,
        public bool $showOnDashboard,
        public bool $notifyPartners,
        public LearningVideoStatus $status,
        public LearningAudience $audience = LearningAudience::Partners,
    ) {}
}
