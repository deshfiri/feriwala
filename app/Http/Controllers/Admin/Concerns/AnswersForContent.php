<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Policies\ContentLibraryPolicy;
use App\Domain\Storage\Exceptions\DirectUploadRefused;
use App\Domain\Storage\Exceptions\UnacceptableFile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** What the Content Library's admin controllers share: who is asking, what for, and how a refusal is said. */
trait AnswersForContent
{
    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }

    protected function viewer(Request $request): User
    {
        $actor = $this->actor($request);

        abort_unless(ContentLibraryPolicy::canView($actor), 403);

        return $actor;
    }

    protected function product(string $publicId): Product
    {
        return Product::query()->where('public_id', $publicId)->firstOrFail();
    }

    protected function release(string $publicId): ContentRelease
    {
        return ContentRelease::query()->where('public_id', $publicId)->firstOrFail();
    }

    protected function item(string $publicId): ContentItem
    {
        return ContentItem::query()->with(['file', 'thumbnail', 'release', 'product'])->where('public_id', $publicId)->firstOrFail();
    }

    /** @return array{publish: bool, edit: bool, delete: bool} */
    protected function abilities(User $actor): array
    {
        return [
            'publish' => ContentLibraryPolicy::canPublish($actor),
            'edit' => ContentLibraryPolicy::canEdit($actor),
            'delete' => ContentLibraryPolicy::canDelete($actor),
        ];
    }

    /** @return array{video: list<string>, image: list<string>, document: list<string>, text: list<string>, link: list<string>, image_link: list<string>} */
    protected function typesByKind(): array
    {
        $values = fn (array $types): array => array_values(array_map(fn (ContentType $type) => $type->value, $types));

        return [
            'video' => $values(ContentType::forMime('video/mp4')),
            'image' => $values(ContentType::forMime('image/png')),
            'document' => $values(ContentType::forMime('application/pdf')),
            'text' => $values(ContentType::forText()),
            'link' => $values(ContentType::forLink()),
            'image_link' => $values(ContentType::forImageLink()),
        ];
    }

    /**
     * Does it, and says why not on `$field` when it is refused.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $work
     * @return TResult
     *
     * @throws ValidationException
     */
    protected function orSayWhy(string $field, callable $work): mixed
    {
        try {
            return $work();
        } catch (InvalidArgumentException|UnacceptableFile|DirectUploadRefused $refused) {
            throw ValidationException::withMessages([$field => $refused->getMessage()]);
        }
    }
}
