<?php

namespace App\Domain\ContentLibrary\Actions;

use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\ContentLibrary\Jobs\BuildContentArchive;
use App\Domain\ContentLibrary\Models\ContentArchive;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\Models\StoredFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Deletes library files nothing refers to (D92): uploads no release ever named,
 * files that were replaced, and ZIPs past their time.
 *
 * What refers to a file is asked for each one again, just before it goes: an
 * item, a deleted item, a ZIP, or a block of the library of before D92. The
 * files of deleted content stay with its record.
 */
class ClearUnusedContentFiles
{
    public function __construct(protected ManagedStorage $storage) {}

    /** @return array{files: int, archives: int} */
    public function handle(): array
    {
        return ['archives' => $this->archives(), 'files' => $this->files()];
    }

    protected function archives(): int
    {
        $gone = 0;

        ContentArchive::query()->with('file')->where('expires_at', '<', now())->orderBy('id')->each(function (ContentArchive $archive) use (&$gone): void {
            BuildContentArchive::clear($archive);
            $file = $archive->file;
            $archive->delete();

            if ($file !== null) {
                $this->remove($file);
            }

            $gone++;
        });

        // What a stopped worker left on this server.
        foreach (is_dir(BuildContentArchive::folder()) ? File::files(BuildContentArchive::folder()) : [] as $left) {
            if ($left->getMTime() < now()->subHours((int) config('content_library.archives.keep_hours'))->getTimestamp()) {
                File::delete($left->getPathname());
            }
        }

        return $gone;
    }

    protected function files(): int
    {
        $gone = 0;

        StoredFile::query()
            ->whereIn('purpose', [ContentFiles::PURPOSE, ContentFiles::THUMBNAIL_PURPOSE, ContentFiles::ARCHIVE_PURPOSE])
            ->where('updated_at', '<', now()->subHours((int) config('content_library.abandoned_hours')))
            ->whereNotExists(fn ($items) => $items->selectRaw('1')->from('content_items')->whereColumn('content_items.stored_file_id', 'stored_files.id'))
            ->whereNotExists(fn ($items) => $items->selectRaw('1')->from('content_items')->whereColumn('content_items.thumbnail_file_id', 'stored_files.id'))
            ->whereNotExists(fn ($archives) => $archives->selectRaw('1')->from('content_archives')->whereColumn('content_archives.stored_file_id', 'stored_files.id'))
            ->orderBy('id')
            ->chunkById(200, function ($files) use (&$gone): void {
                foreach ($files as $file) {
                    if (! $this->isNamedInABlock($file) && $this->remove($file)) {
                        $gone++;
                    }
                }
            });

        return $gone;
    }

    protected function isNamedInABlock(StoredFile $file): bool
    {
        return DB::table('content_library_items')
            ->whereRaw('blocks @> ?::jsonb', [json_encode([['file_id' => $file->public_id]])])
            ->exists();
    }

    protected function remove(StoredFile $file): bool
    {
        try {
            // The row first, under the items' own foreign key: a file taken by an
            // item since it was looked at refuses to go, and its bytes stay.
            return DB::transaction(function () use ($file): bool {
                StoredFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
                DB::table('stored_files')->where('id', $file->id)->delete();
                $this->storage->diskForFile($file)->delete($file->path);

                return true;
            });
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
