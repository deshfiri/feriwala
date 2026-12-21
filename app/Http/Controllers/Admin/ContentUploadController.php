<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Catalog\Models\Product;
use App\Domain\ContentLibrary\Actions\StoreContentFile;
use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\Storage\DirectUploads;
use App\Domain\Storage\LargeUploads;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\Models\StoredFile;
use App\Http\Controllers\Admin\Concerns\AnswersForContent;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ReceiveDirectUploads;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Files on their way into the Content Library (D92). Each is sent and kept by
 * itself as soon as it is chosen, so one that fails takes no other with it, and
 * publishing has nothing left to send.
 *
 * A file goes straight to Cloudflare R2 (D73): a small one in one piece through
 * the ordinary form, a large one in parts.
 */
class ContentUploadController extends Controller
{
    use AnswersForContent;

    public function __construct(
        protected StoreContentFile $files,
        protected LargeUploads $large,
        protected ManagedStorage $storage,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $actor = $this->uploader($request);

        $request->validate([
            'file' => ['required', 'file'],
            'thumbnail' => ['nullable', 'file'],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');
        $stored = $this->orSayWhy('file', fn () => $this->files->handle($actor, $file));

        return $this->kept($request, $actor, $stored, $file->getClientOriginalName());
    }

    /**
     * Begins a large file, or goes on with one that was cut off. `parts: false`
     * when it has to go the ordinary way.
     */
    public function begin(Request $request): JsonResponse
    {
        $this->uploader($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:500'],
            'type' => ['nullable', 'string', 'max:100'],
            'size' => ['required', 'integer', 'min:1'],
            'ticket' => ['nullable', 'string'],
        ]);

        $type = DirectUploads::typeOf($validated['name'], (string) ($validated['type'] ?? ''), true);

        if ($type === null || ! in_array($type, ContentFiles::types(), true)) {
            throw ValidationException::withMessages(['file' => __('content_library.errors.format')]);
        }

        if ($validated['size'] > ContentFiles::maxBytes()) {
            throw ValidationException::withMessages(['file' => __('content_library.errors.too_large', ['size' => (int) config('content_library.max_file_megabytes')])]);
        }

        if (! $this->large->isReady()) {
            return response()->json(['parts' => false]);
        }

        $session = ReceiveDirectUploads::sessionOf($request);

        if (isset($validated['ticket'])) {
            return response()->json($this->orSayWhy('ticket', fn () => $this->large->resume($validated['ticket'], $session)));
        }

        return response()->json($this->large->begin(
            $validated['name'], $type, $validated['size'], (int) config('content_library.parts.megabytes') * 1024 * 1024, $session,
        ));
    }

    /** Addresses for the next parts of a large file. */
    public function parts(Request $request): JsonResponse
    {
        $this->uploader($request);

        $validated = $request->validate([
            'ticket' => ['required', 'string'],
            'numbers' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'numbers.*' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json(['addresses' => (object) $this->orSayWhy('file', fn () => $this->large->addresses(
            $validated['ticket'], ReceiveDirectUploads::sessionOf($request), array_values(array_map(intval(...), $validated['numbers'])),
        ))]);
    }

    /** All parts are there: the file is made whole and judged. */
    public function finish(Request $request): JsonResponse
    {
        $actor = $this->uploader($request);

        $validated = $request->validate([
            'ticket' => ['required', 'string'],
            'name' => ['required', 'string', 'max:500'],
            'thumbnail' => ['nullable', 'file'],
        ]);

        $stored = $this->orSayWhy('file', fn () => $this->large->finish(
            $validated['ticket'], ReceiveDirectUploads::sessionOf($request),
            ContentFiles::PURPOSE, ContentFiles::types(), ContentFiles::maxBytes(), $actor->id, ContentFiles::EXTENSIONS,
        ));

        return $this->kept($request, $actor, $stored, $validated['name']);
    }

    public function abandon(Request $request): JsonResponse
    {
        $this->uploader($request);

        $validated = $request->validate(['ticket' => ['required', 'string']]);
        $this->large->abandon($validated['ticket'], ReceiveDirectUploads::sessionOf($request));

        return response()->json(['message' => 'ok']);
    }

    protected function kept(Request $request, User $actor, StoredFile $stored, string $name): JsonResponse
    {
        $picture = $request->file('thumbnail');
        // A picture that is no good costs the picture, not the file it is of.
        $thumbnail = $picture instanceof UploadedFile ? rescue(fn () => $this->files->thumbnail($actor, $picture), null, false) : null;

        $product = $request->filled('product')
            ? Product::query()->where('public_id', $request->string('product')->toString())->first()
            : null;

        return response()->json([
            'id' => $stored->public_id,
            'mime' => $stored->mime_type,
            'size' => $stored->size_bytes,
            'url' => $this->storage->url($stored),
            'thumbnail_id' => $thumbnail?->public_id,
            'same_as' => $product === null ? null : $this->files->sameIn($product, $stored, $name)?->name(),
        ], 201);
    }

    protected function uploader(Request $request): User
    {
        $actor = $this->actor($request);
        StoreContentFile::authorize($actor);

        return $actor;
    }
}
