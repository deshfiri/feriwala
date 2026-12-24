<?php

namespace App\Console\Commands;

use App\Domain\ContentLibrary\Actions\ImportEarlierContent;
use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\ContentLibrary\Jobs\MakeContentThumbnail;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\Storage\ManagedStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The copy of earlier content into the redesigned Content Library (D92), by hand.
 *
 * `import` copies what is not copied yet and may be run any time; `check` changes
 * nothing and compares both sides, with `--files` also asking the storage for
 * every file; `thumbnails` draws small pictures for images without one; `undo`
 * takes the copies back. None of them touches the earlier tables or a file.
 */
class ContentLibraryCommand extends Command
{
    protected $signature = 'content-library {do : import, check, thumbnails or undo} {--files : check that every file can be found} {--force : undo without asking}';

    protected $description = 'Import, check or undo the copy of earlier Content Library content (D92)';

    public function handle(ImportEarlierContent $earlier, ManagedStorage $storage): int
    {
        return match ($this->argument('do')) {
            'import' => $this->import($earlier),
            'check' => $this->check($earlier, $storage),
            'thumbnails' => $this->thumbnails(),
            'undo' => $this->undo($earlier),
            default => $this->refuse(),
        };
    }

    protected function import(ImportEarlierContent $earlier): int
    {
        $report = $earlier->handle();

        $this->info("Copied {$report['releases']} releases with {$report['items']} items; {$report['already']} were copied before.");
        $this->line("{$report['to_review']} pictures are to be checked: poster or image?");

        foreach ($report['missing_files'] as $missing) {
            $this->warn("No such file, left out: {$missing}");
        }

        return self::SUCCESS;
    }

    protected function check(ImportEarlierContent $earlier, ManagedStorage $storage): int
    {
        $waiting = $earlier->waiting();
        $copied = ContentRelease::withTrashed()->where('source', '!=', ContentRelease::SOURCE_UPLOAD)->get(['source', 'legacy_id', 'product_id', 'published_at']);
        $have = $copied->keyBy(fn (ContentRelease $release) => "{$release->source}:{$release->legacy_id}:{$release->product_id}");
        $missing = $waiting->reject(fn (object $row) => $have->has("{$row->source}:{$row->id}:{$row->product_id}"));
        $twice = DB::query()->fromSub(DB::table('content_items')->selectRaw('product_id, type, serial')->whereNotNull('serial')->whereNull('deleted_at')
            ->groupBy('product_id', 'type', 'serial')->havingRaw('count(*) > 1'), 'twice')->count();
        $astray = DB::table('content_items')->join('content_releases', 'content_releases.id', '=', 'content_items.content_release_id')
            ->whereColumn('content_items.product_id', '!=', 'content_releases.product_id')->count();
        $told = ContentRelease::query()->where('source', '!=', ContentRelease::SOURCE_UPLOAD)->whereNotNull('notified_at')->count();

        $this->table(['Check', 'Found'], [
            ['Earlier releases, one for each product', $waiting->count()],
            ['Copied', $copied->count()],
            ['Not copied yet', $missing->count()],
            ['Items', ContentItem::query()->count()],
            ['Items under another product than their release', $astray],
            ['Numbers given twice', $twice],
            ['Earlier releases partners were told of', $told],
            ['Pictures to check: poster or image?', ContentItem::query()->whereNotNull('review_reason')->count()],
            ['Storage used, MB', (int) round(DB::table('stored_files')->whereIn('purpose', [ContentFiles::PURPOSE, ContentFiles::THUMBNAIL_PURPOSE, ContentFiles::ARCHIVE_PURPOSE])->sum('size_bytes') / 1048576)],
        ]);

        $lost = 0;

        if ($this->option('files')) {
            ContentItem::query()->with('file')->whereNotNull('stored_file_id')->orderBy('id')->each(function (ContentItem $item) use ($storage, &$lost): void {
                if ($item->file === null || ! rescue(fn () => $storage->diskForFile($item->file)->exists($item->file->path), false, false)) {
                    $lost++;
                    $this->warn("The file of item {$item->public_id} cannot be found.");
                }
            });

            $this->line("{$lost} files cannot be found.");
        }

        return $missing->isEmpty() && $twice === 0 && $astray === 0 && $told === 0 && $lost === 0 ? self::SUCCESS : self::FAILURE;
    }

    protected function thumbnails(): int
    {
        $asked = 0;

        ContentItem::query()->whereNull('thumbnail_file_id')
            ->where(fn ($items) => $items->whereHas('file', fn ($files) => $files->where('mime_type', 'like', 'image/%'))
                ->orWhereNotNull('link_mime_type'))
            ->select('id')->orderBy('id')
            ->each(function (ContentItem $item) use (&$asked): void {
                MakeContentThumbnail::dispatch($item->id);
                $asked++;
            });

        $this->info("{$asked} thumbnails are being made in the background.");

        return self::SUCCESS;
    }

    protected function undo(ImportEarlierContent $earlier): int
    {
        if (! $this->option('force') && ! $this->confirm('Take back every release copied from the earlier library? The earlier tables stay as they are.')) {
            return self::FAILURE;
        }

        $this->info("{$earlier->undo()} copied releases were taken back.");

        return self::SUCCESS;
    }

    protected function refuse(): int
    {
        $this->error('Say what to do: import, check, thumbnails or undo.');

        return self::INVALID;
    }
}
