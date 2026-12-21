<?php

namespace App\Http\Requests\ContentLibrary;

use App\Domain\ContentLibrary\Actions\SaveContentRelease;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Policies\ContentLibraryPolicy;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The shape of a release as the upload form posts it. There is no title: the
 * Product has one. What each item may hold is judged by the action, which is the
 * only way in.
 */
class SaveContentReleaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && (ContentLibraryPolicy::canPublish($user) || ($this->isMethod('patch') && ContentLibraryPolicy::canEdit($user)));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // A draft is one Product's; new content may be for several at once.
            'product_ids' => ['required', 'array', 'list', 'min:1', $this->isMethod('patch') ? 'max:1' : 'max:100'],
            'product_ids.*' => ['required', 'string', 'distinct', Rule::exists('products', 'public_id')->withoutTrashed()],
            'action' => ['required', Rule::in([SaveContentRelease::DRAFT, SaveContentRelease::SCHEDULE, SaveContentRelease::PUBLISH])],
            'scheduled_at' => ['nullable', 'required_if:action,'.SaveContentRelease::SCHEDULE, 'date'],
            'request_key' => ['nullable', 'uuid'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'internal_notes' => ['nullable', 'string', 'max:5000'],
            'notify_partners' => ['boolean'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:500'],
            'items.*.id' => ['nullable', 'string'],
            'items.*.type' => ['required', Rule::enum(ContentType::class)],
            'items.*.file_id' => ['nullable', 'string'],
            'items.*.thumbnail_id' => ['nullable', 'string'],
            'items.*.original_name' => ['nullable', 'string'],
            'items.*.body' => ['nullable', 'string'],
            'items.*.url' => ['nullable', 'string', 'max:2048'],
            'items.*.label' => ['nullable', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:20000'],
            'items.*.alt' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'product_ids.required' => (string) __('content_library.errors.no_product'),
            'product_ids.min' => (string) __('content_library.errors.no_product'),
            'product_ids.*.exists' => (string) __('content_library.errors.no_product'),
            'items.required' => (string) __('content_library.errors.nothing_to_publish'),
            'scheduled_at.required_if' => (string) __('content_library.errors.schedule_past'),
        ];
    }

    /**
     * @return array{scheduled_at: CarbonImmutable|null, notes: string|null, internal_notes: string|null, notify_partners: bool, request_key: string|null}
     */
    public function settings(): array
    {
        $at = $this->validated('scheduled_at');

        return [
            'scheduled_at' => $at === null ? null : CarbonImmutable::parse((string) $at)->setTimezone((string) config('app.timezone')),
            'notes' => $this->validated('notes'),
            'internal_notes' => $this->validated('internal_notes'),
            'notify_partners' => $this->boolean('notify_partners', true),
            'request_key' => $this->validated('request_key'),
        ];
    }
}
