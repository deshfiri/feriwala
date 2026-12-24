<?php

namespace App\Domain\ContentLibrary\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\ProductDescription;
use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Jobs\MakeContentThumbnail;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Policies\ContentLibraryPolicy;
use App\Domain\ContentLibrary\Support\ExternalImage;
use App\Domain\Storage\Models\StoredFile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

/**
 * Puts a release together from the upload form (D92): saved as a draft, set to go
 * out later, or published at once. A draft or a scheduled release is changed the
 * same way; one that is out is changed item by item instead.
 *
 * Nothing in an item is taken on the browser's word: a file must be a library
 * upload nobody else's item holds, its type must fit what the file is, and a link
 * must be http(s). A picture's link must give a JPG, PNG or WebP picture when it
 * is saved (D123): it is looked at before anything is written, never while rows
 * are held.
 */
class SaveContentRelease
{
    public const DRAFT = 'draft';

    public const SCHEDULE = 'schedule';

    public const PUBLISH = 'publish';

    /** @var array<string, string> what each picture's link gave, by its address */
    protected array $pictures = [];

    public function __construct(
        protected PublishContentRelease $publish,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected ExternalImage $images,
    ) {}

    /**
     * @param  'draft'|'schedule'|'publish'  $then
     * @param  list<array<string, mixed>>  $items  in the order they are to be shown
     * @param  array{scheduled_at?: CarbonImmutable|null, notes?: string|null, internal_notes?: string|null, notify_partners?: bool, request_key?: string|null, batch?: string|null}  $settings
     * @param  list<int>  $together  releases saved in the same press, which hold the same files
     *
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function handle(User $actor, ?ContentRelease $release, Product $product, string $then, array $items, array $settings = [], array $together = []): ContentRelease
    {
        ContentLibraryPolicy::authorize(
            ContentLibraryPolicy::canPublish($actor) || ($release !== null && $then === self::DRAFT && ContentLibraryPolicy::canEdit($actor)),
            'You may not publish library content.',
        );

        $key = $release === null ? ($settings['request_key'] ?? null) : null;

        // The same press, sent again after its answer was lost.
        if ($key !== null && ($made = $this->madeBy($actor, $key)) !== null) {
            return $made;
        }

        $scheduledAt = $settings['scheduled_at'] ?? null;

        if ($then === self::SCHEDULE && ($scheduledAt === null || ! $scheduledAt->isFuture())) {
            throw new InvalidArgumentException((string) __('content_library.errors.schedule_past'));
        }

        if ($items === []) {
            throw new InvalidArgumentException((string) __('content_library.errors.nothing_to_publish'));
        }

        $this->checkPictureLinks($items, $release);

        try {
            return $this->database->transaction(function () use ($actor, $release, $product, $then, $items, $settings, $key, $scheduledAt, $together): ContentRelease {
                $status = $then === self::SCHEDULE ? ContentStatus::Scheduled : ContentStatus::Draft;

                if ($release === null) {
                    $release = new ContentRelease(['request_key' => $key, 'batch' => $settings['batch'] ?? null, 'created_by' => $actor->id, 'status' => $status]);
                } else {
                    /** @var ContentRelease $release */
                    $release = ContentRelease::query()->lockForUpdate()->findOrFail($release->id);

                    if (! $release->status->isWaiting()) {
                        throw new InvalidArgumentException((string) __('content_library.errors.already_out'));
                    }
                }

                if ($release->status !== $status) {
                    $release->transitionTo($status);
                }

                $release->forceFill([
                    'product_id' => $product->id,
                    'scheduled_at' => $status === ContentStatus::Scheduled ? $scheduledAt : null,
                    'notes' => $this->optional($settings['notes'] ?? null),
                    'internal_notes' => $this->optional($settings['internal_notes'] ?? null),
                    'notify_partners' => $settings['notify_partners'] ?? true,
                    'updated_by' => $actor->id,
                ])->save();

                $this->putItems($actor, $release, $items, $status, $together);

                if ($then === self::PUBLISH) {
                    return $this->publish->handle($actor, $release);
                }

                $this->audit->handle(new AuditEntry(
                    action: $status === ContentStatus::Scheduled ? 'content_library.scheduled' : 'content_library.draft_saved',
                    actorId: $actor->id,
                    auditableType: ContentRelease::class,
                    auditableId: $release->id,
                    after: ['product_id' => $product->id, 'items' => count($items), 'scheduled_at' => $release->scheduled_at?->toIso8601String()],
                    module: 'content_library',
                ));

                return $release;
            });
        } catch (UniqueConstraintViolationException $twice) {
            // Two of the same press at the same moment: the first one's stands.
            $made = $key === null ? null : $this->madeBy($actor, $key);

            return $made ?? throw $twice;
        }
    }

    /**
     * The same content for several Products in one press: a release for each,
     * with its own numbers, all of them or none.
     *
     * @param  Collection<int, Product>  $products
     * @param  'draft'|'schedule'|'publish'  $then
     * @param  list<array<string, mixed>>  $items
     * @param  array{scheduled_at?: CarbonImmutable|null, notes?: string|null, internal_notes?: string|null, notify_partners?: bool, request_key?: string|null}  $settings
     * @return Collection<int, ContentRelease>
     *
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function forProducts(User $actor, Collection $products, string $then, array $items, array $settings = []): Collection
    {
        $key = $settings['request_key'] ?? null;
        $batch = $products->count() > 1 ? ($key ?? (string) Str::uuid()) : null;

        // Once for all the Products, and before anything is held.
        $this->checkPictureLinks($items, null);

        return $this->database->transaction(function () use ($actor, $products, $then, $items, $settings, $key, $batch): Collection {
            $releases = collect();

            foreach ($products as $product) {
                $releases->push($this->handle($actor, null, $product, $then, $items, [
                    ...$settings,
                    'batch' => $batch,
                    // Its own for each Product, and the same when the press is sent again.
                    'request_key' => $key === null ? null : Uuid::uuid5(Uuid::NAMESPACE_URL, "banij:content:{$key}:{$product->public_id}")->toString(),
                ], array_values($releases->map(fn (ContentRelease $release) => $release->id)->all())));
            }

            return $releases;
        });
    }

    protected function madeBy(User $actor, string $key): ?ContentRelease
    {
        return ContentRelease::query()->where('request_key', $key)->where('created_by', $actor->id)->first();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<int>  $together
     */
    protected function putItems(User $actor, ContentRelease $release, array $items, ContentStatus $status, array $together): void
    {
        $kept = $release->items()->with('file')->get()->keyBy('public_id');
        $files = $this->files($items, $release, $together);
        $stays = [];

        foreach ($items as $place => $given) {
            $item = $kept->get((string) ($given['id'] ?? '')) ?? new ContentItem(['created_by' => $actor->id, 'status' => $status]);

            if ($item->status !== $status) {
                $item->transitionTo($status);
            }

            $values = $this->clean($given, $files);

            // The same picture's link as before keeps the small picture made from it.
            if ($values['link_mime_type'] !== null && $item->exists && $item->url === $values['url']) {
                $values['thumbnail_file_id'] = $item->thumbnail_file_id;
            }

            $item->forceFill([
                ...$values,
                'product_id' => $release->product_id,
                'content_release_id' => $release->id,
                'sort_order' => $place,
            ])->save();

            $stays[] = $item->id;

            if ($item->thumbnail_file_id === null && ($item->stored_file_id !== null || $item->link_mime_type !== null)) {
                DB::afterCommit(fn () => MakeContentThumbnail::dispatch($item->id));
            }
        }

        // Never numbered, never seen by anybody: nothing to remember them by.
        ContentItem::query()->where('content_release_id', $release->id)->whereNotIn('id', $stays)->forceDelete();
    }

    /**
     * The uploads the items name, by their public id.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<int>  $together
     * @return Collection<string, StoredFile>
     */
    protected function files(array $items, ContentRelease $release, array $together): Collection
    {
        $named = array_values(array_filter(array_map(fn (array $item) => (string) ($item['file_id'] ?? ''), $items)));

        if (count($named) !== count(array_unique($named))) {
            throw new InvalidArgumentException((string) __('content_library.errors.file_twice'));
        }

        // Held until this is saved: two releases cannot both take one upload.
        $files = StoredFile::query()
            ->whereIn('public_id', $named)
            ->where('purpose', ContentFiles::PURPOSE)
            ->lockForUpdate()
            ->get();

        // One it holds already may be shared with the releases it was saved with.
        $own = $release->items()->whereNotNull('stored_file_id')->pluck('stored_file_id');

        $taken = ContentItem::withTrashed()
            ->whereIn('stored_file_id', $files->pluck('id')->diff($own))
            ->whereNotIn('content_release_id', [$release->id, ...$together])
            ->exists();

        if ($files->count() !== count($named) || $taken) {
            throw new InvalidArgumentException((string) __('content_library.errors.file_missing'));
        }

        $thumbnails = StoredFile::query()
            ->whereIn('public_id', array_filter(array_map(fn (array $item) => (string) ($item['thumbnail_id'] ?? ''), $items)))
            ->where('purpose', ContentFiles::THUMBNAIL_PURPOSE)
            ->get();

        return $files->concat($thumbnails)->toBase()->keyBy('public_id');
    }

    /**
     * An item rebuilt from what its own kind may hold.
     *
     * @param  array<string, mixed>  $given
     * @param  Collection<string, StoredFile>  $files
     * @return array<string, mixed>
     */
    protected function clean(array $given, Collection $files): array
    {
        $type = ContentType::tryFrom((string) ($given['type'] ?? ''));
        $file = $files->get((string) ($given['file_id'] ?? ''));
        $body = self::text($given['body'] ?? null);

        $picture = self::isPictureLink($given);

        $allowed = match (true) {
            $file !== null => ContentType::forMime($file->mime_type),
            $body !== '' => ContentType::forText(),
            $picture => ContentType::forImageLink(),
            filled($given['url'] ?? null) => ContentType::forLink(),
            default => throw new InvalidArgumentException((string) __('content_library.errors.empty_item')),
        };

        if (! in_array($type, $allowed, true)) {
            throw new InvalidArgumentException((string) __('content_library.errors.wrong_type'));
        }

        $url = $file === null && $body === '' ? self::link($given['url']) : null;

        return [
            'type' => $type,
            'stored_file_id' => $file?->id,
            'thumbnail_file_id' => $file === null ? null : $files->get((string) ($given['thumbnail_id'] ?? ''))?->id,
            'original_name' => $file === null ? null : self::fileName($given['original_name'] ?? null),
            'body' => $file === null && $body !== '' ? $body : null,
            'url' => $url,
            'link_mime_type' => $picture && $url !== null ? ($this->pictures[$url] ?? throw new InvalidArgumentException((string) __('content_library.errors.bad_link'))) : null,
            'label' => $this->optional($given['label'] ?? null),
            'description' => self::words($given['description'] ?? null),
            'alt' => $this->optional($given['alt'] ?? null),
        ];
    }

    /**
     * Looks at every picture's link once, before anything is saved. One that a
     * draft already holds, at the same address, was looked at when it was saved.
     *
     * @param  list<array<string, mixed>>  $items
     *
     * @throws InvalidArgumentException
     */
    protected function checkPictureLinks(array $items, ?ContentRelease $release): void
    {
        $held = $release === null ? collect() : $release->items()->whereNotNull('link_mime_type')->pluck('link_mime_type', 'url');

        foreach ($items as $given) {
            if (! self::isPictureLink($given)) {
                continue;
            }

            $url = self::link($given['url']);
            $this->pictures[$url] ??= $held->get($url) ?? $this->images->check($url);
        }
    }

    /**
     * A picture by its address: a link, saved as a picture.
     *
     * @param  array<string, mixed>  $given
     */
    public static function isPictureLink(array $given): bool
    {
        return blank($given['file_id'] ?? null) && self::text($given['body'] ?? null) === '' && filled($given['url'] ?? null)
            && in_array(ContentType::tryFrom((string) ($given['type'] ?? '')), ContentType::forImageLink(), true);
    }

    /** A description as the editor sends it, cleaned the way a product's own is. */
    public static function words(mixed $value): ?string
    {
        return ProductDescription::forStorage(is_string($value) ? $value : null);
    }

    /** Text as typed, line breaks kept; it is data, and shown as text wherever it is shown. */
    public static function text(mixed $value): string
    {
        return trim(str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], is_string($value) ? $value : ''));
    }

    /** @throws InvalidArgumentException */
    public static function link(mixed $value): string
    {
        $url = trim(is_string($value) ? $value : '');

        if (! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException((string) __('content_library.errors.bad_link'));
        }

        return $url;
    }

    /** Only to be shown: what somebody called the file on their own computer. */
    public static function fileName(mixed $value): ?string
    {
        $name = trim(preg_replace('/[\p{C}\/\\\\]+/u', ' ', is_string($value) ? $value : '') ?? '');

        return $name === '' ? null : mb_substr($name, 0, 255);
    }

    protected function optional(mixed $value): ?string
    {
        $text = self::text($value);

        return $text === '' ? null : $text;
    }
}
