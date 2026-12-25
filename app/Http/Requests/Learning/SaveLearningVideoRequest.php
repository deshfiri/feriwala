<?php

namespace App\Http\Requests\Learning;

use App\Domain\Learning\Data\LearningVideoInput;
use App\Domain\Learning\Enums\LearningAudience;
use App\Domain\Learning\Enums\LearningVideoSource;
use App\Domain\Learning\Enums\LearningVideoStatus;
use App\Domain\Learning\LessonNotes;
use App\Domain\Learning\Models\LearningCategory;
use App\Domain\Learning\Policies\LearningCenterPolicy;
use App\Domain\Learning\VideoLinks;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A learning video as the admin form sends it (decided 2026-12-14).
 */
class SaveLearningVideoRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User
            && ($this->isMethod('post') ? LearningCenterPolicy::canCreate($user) : LearningCenterPolicy::canEdit($user));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:'.LessonNotes::MAX_LENGTH],
            'category' => ['required', 'string', Rule::exists('learning_categories', 'public_id')],
            'source' => ['required', Rule::in(LearningVideoSource::values())],
            // A link, or for Cloudflare Stream the bare video id; each source's own rules are SaveLearningVideo's.
            'url' => ['required', 'string', 'max:2048'],
            'thumbnail' => ['nullable', 'file', 'mimetypes:'.implode(',', VideoLinks::IMAGE_TYPES), 'max:'.(int) (VideoLinks::THUMBNAIL_MAX_BYTES / 1024)],
            'remove_thumbnail' => ['boolean'],
            // Seconds, "m:ss" or "h:mm:ss".
            'duration' => ['nullable', 'string', 'max:10', 'regex:/^(\d{1,5}|\d{1,3}:[0-5]\d|\d{1,2}:[0-5]\d:[0-5]\d)$/'],
            'keywords' => ['nullable', 'string', 'max:500'],
            'priority' => ['nullable', 'integer', 'min:-1000', 'max:1000'],
            'published_at' => ['nullable', 'date'],
            'is_featured' => ['boolean'],
            'show_on_dashboard' => ['boolean'],
            'notify_partners' => ['boolean'],
            // Who it is for (D112): partners, vendors, or both.
            'audience' => ['required', Rule::in(LearningAudience::values())],
            'status' => ['required', Rule::in(LearningVideoStatus::values())],
        ];
    }

    public function toInput(): LearningVideoInput
    {
        $source = LearningVideoSource::from((string) $this->validated('source'));
        $keywords = array_values(collect(explode(',', (string) $this->validated('keywords')))
            ->map(fn (string $keyword) => mb_substr(trim($keyword), 0, 60))
            ->filter(fn (string $keyword) => $keyword !== '')
            ->unique()
            ->take(20)
            ->all());

        return new LearningVideoInput(
            title: (string) $this->validated('title'),
            description: $this->validated('description'),
            categoryId: (int) LearningCategory::query()->where('public_id', $this->validated('category'))->value('id'),
            source: $source,
            url: (string) $this->validated('url'),
            thumbnail: $this->file('thumbnail'),
            removeThumbnail: $this->boolean('remove_thumbnail'),
            durationSeconds: self::seconds($this->validated('duration')),
            keywords: $keywords,
            priority: (int) ($this->validated('priority') ?? 0),
            publishedAt: $this->validated('published_at') === null ? null : CarbonImmutable::parse((string) $this->validated('published_at')),
            isFeatured: $this->boolean('is_featured'),
            showOnDashboard: $this->boolean('show_on_dashboard'),
            notifyPartners: $this->boolean('notify_partners'),
            status: LearningVideoStatus::from((string) $this->validated('status')),
            audience: LearningAudience::from((string) $this->validated('audience')),
        );
    }

    /** "1:05:30" is 3,930 seconds; a bare number is seconds. */
    public static function seconds(?string $duration): ?int
    {
        if ($duration === null || trim($duration) === '') {
            return null;
        }

        return array_reduce(explode(':', trim($duration)), fn (int $total, string $part) => $total * 60 + (int) $part, 0);
    }
}
