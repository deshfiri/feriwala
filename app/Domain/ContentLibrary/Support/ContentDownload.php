<?php

namespace App\Domain\ContentLibrary\Support;

use App\Domain\ContentLibrary\Jobs\BuildContentArchive;
use App\Domain\ContentLibrary\Models\ContentArchive;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\Models\StoredFile;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The answer that saves an item or a ZIP under its own name (D92). Who may have
 * it is settled before this is asked. A file that is not there says so on the
 * page the person is on, instead of an error page in its place.
 */
class ContentDownload
{
    public function __construct(protected ManagedStorage $storage) {}

    /** Null when its file is not there. */
    public function respond(ContentItem $item): ?Response
    {
        abort_unless($item->isDownloadable(), 404);

        $disposition = ContentFileNames::disposition(ContentFileNames::of($item, $item->product));

        if ($item->body !== null) {
            return response(BuildContentArchive::asText($item->body), 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Content-Disposition' => $disposition,
            ]);
        }

        return $this->file($item->file, $disposition);
    }

    /** Null when the ZIP is not there. */
    public function archive(ContentArchive $archive): ?Response
    {
        abort_unless($archive->status === ContentArchive::READY, 404);

        return $this->file($archive->file, ContentFileNames::disposition($archive->name));
    }

    /** Back to where the person was, with the reason. */
    public function missing(): Response
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => __('content_library.errors.file_unavailable')]);

        return back();
    }

    protected function file(?StoredFile $file, string $disposition): ?Response
    {
        try {
            return $this->storage->download($file ?? throw new FileNotFoundException('An item without its file.'), $disposition);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
