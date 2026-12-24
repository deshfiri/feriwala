<?php

namespace App\Domain\ContentLibrary\Jobs;

use App\Domain\ContentLibrary\ContentFiles;
use App\Domain\ContentLibrary\Models\ContentArchive;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Support\ContentFileNames;
use App\Domain\ContentLibrary\Support\ExternalImage;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Storage\Models\StoredFile;
use App\Support\Files\StoredZip;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Puts a ZIP together (D92), a turn at a time.
 *
 * After half a minute it goes back in the queue and continues later, so a large
 * ZIP never keeps payments and messages waiting for a worker. Each file is
 * passed from where it is kept into the ZIP as it is read; the finished ZIP goes
 * to the same storage and the server's copy is removed.
 *
 * A file that cannot be read is left out and named, and the rest still arrives.
 * So is a picture's link that gives no picture now (D123): each is fetched from
 * where it is as its turn comes.
 */
class BuildContentArchive implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Turns are not failures; only what goes wrong is counted. */
    public int $tries = 0;

    public int $maxExceptions = 3;

    /** One turn: the file it is on, and at the end the whole ZIP on its way to R2. */
    public int $timeout = 1200;

    public function __construct(public readonly int $archiveId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        // The queue hands a job out again when it takes longer than its patience.
        // The second worker finds the first at work, and leaves it to it.
        return [(new WithoutOverlapping("content-archive:{$this->archiveId}"))->dontRelease()->expireAfter($this->timeout + 60)];
    }

    public function handle(ManagedStorage $storage, ExternalImage $links): void
    {
        $archive = ContentArchive::query()->find($this->archiveId);

        if ($archive === null || ! in_array($archive->status, [ContentArchive::PENDING, ContentArchive::PREPARING], true)) {
            return;
        }

        if (! $this->thereIsRoom($archive)) {
            $this->giveUp($archive, 'no_room');

            return;
        }

        $archive->forceFill(['status' => ContentArchive::PREPARING])->save();

        $state = $this->state($archive);
        $zip = new StoredZip(self::path($archive), $state['entries']);

        try {
            $finished = $this->turn($archive, $storage, $links, $zip, $state);
        } finally {
            $zip->close();
        }

        if (! $finished) {
            $this->release();

            return;
        }

        if ($zip->entries() === []) {
            $this->giveUp($archive, 'no_files');

            return;
        }

        $archive->forceFill([
            'stored_file_id' => $this->keep($archive, $storage)->id,
            'status' => ContentArchive::READY,
            'bytes_done' => $archive->bytes_total,
            'expires_at' => now()->addHours((int) config('content_library.archives.keep_hours')),
        ])->save();

        self::clear($archive);
    }

    public function failed(?Throwable $exception): void
    {
        $archive = ContentArchive::query()->find($this->archiveId);

        if ($archive !== null && $archive->status !== ContentArchive::READY) {
            $this->giveUp($archive, 'stopped');
        }
    }

    /** Where a ZIP is put together on this server. */
    public static function path(ContentArchive $archive): string
    {
        File::ensureDirectoryExists(self::folder());

        return self::folder().'/'.$archive->public_id.'.zip';
    }

    public static function folder(): string
    {
        return storage_path('app/content-archives');
    }

    public static function clear(ContentArchive $archive): void
    {
        File::delete([self::path($archive), self::path($archive).'.json']);
    }

    /**
     * Adds files until all are in or its time is up.
     *
     * @param  array{next: int, entries: list<array<string, mixed>>}  $state
     * @return bool whether every file has had its turn
     */
    protected function turn(ContentArchive $archive, ManagedStorage $storage, ExternalImage $links, StoredZip $zip, array $state): bool
    {
        $started = hrtime(true);
        $items = ContentItem::query()->with(['file', 'product'])->whereIn('id', $archive->item_ids)
            ->orderBy('type')->orderBy('serial')->orderBy('id')->get()->values();
        $skipped = $archive->skipped;
        $done = $archive->bytes_done;
        $told = hrtime(true);

        for ($next = $state['next']; $next < $items->count(); $next++) {
            // At least one file each turn, so it always gets somewhere.
            if ($next > $state['next'] && (hrtime(true) - $started) / 1e9 > (int) config('content_library.archives.seconds_per_turn')) {
                return false;
            }

            /** @var ContentItem $item */
            $item = $items[$next];
            $name = $item->type->group()->folder().'/'.ContentFileNames::of($item, $item->product);
            $at = $zip->bytes();
            $from = null;
            $copy = null;

            try {
                if ($item->body !== null) {
                    $zip->add($name, self::asText($item->body));
                } else {
                    if ($item->isImageLink()) {
                        $copy = $links->copy((string) $item->url)['path'];
                        $from = fopen($copy, 'rb');
                    } else {
                        $from = $item->file === null ? null : $storage->diskForFile($item->file)->readStream($item->file->path);
                    }

                    if (! is_resource($from)) {
                        throw new RuntimeException('The file is not there.');
                    }

                    $zip->add($name, $from, function (int $bytes) use ($archive, &$done, &$told): void {
                        $done += $bytes;

                        if ((hrtime(true) - $told) / 1e9 > 1) {
                            $told = hrtime(true);
                            $archive->forceFill(['bytes_done' => $done])->save();
                        }
                    });
                }
            } catch (InvalidArgumentException) {
                // Another website's, and gone or down: nothing of Banij's to look into.
                $zip->backTo($at);
                $skipped[] = $item->name();
            } catch (Throwable $exception) {
                report($exception);
                $zip->backTo($at);
                $skipped[] = $item->name();
            } finally {
                if (is_resource($from)) {
                    fclose($from);
                }

                if ($copy !== null) {
                    @unlink($copy);
                }
            }

            $archive->forceFill(['files_done' => $next + 1, 'bytes_done' => $done, 'skipped' => $skipped])->save();
            File::put(self::path($archive).'.json', (string) json_encode(['next' => $next + 1, 'entries' => $zip->entries()]));
        }

        if ($zip->entries() !== []) {
            $zip->finish();
        }

        return true;
    }

    /** Text as Windows' Notepad also reads it, Bangla included. */
    public static function asText(string $body): string
    {
        return "\u{FEFF}".str_replace("\n", "\r\n", $body);
    }

    /**
     * How far earlier turns came; from the start when their work is gone.
     *
     * @return array{next: int, entries: list<array{name: string, crc: int, bytes: int, at: int, time: int}>}
     */
    protected function state(ContentArchive $archive): array
    {
        $path = self::path($archive);
        $state = is_file($path) && is_file($path.'.json') ? json_decode(File::get($path.'.json'), true) : null;

        if (is_array($state) && is_int($state['next'] ?? null) && is_array($state['entries'] ?? null) && ($state['entries'] !== [] || $state['next'] > 0)) {
            /** @var array{next: int, entries: list<array{name: string, crc: int, bytes: int, at: int, time: int}>} */
            return $state;
        }

        $archive->forceFill(['files_done' => 0, 'bytes_done' => 0, 'skipped' => []])->save();

        return ['next' => 0, 'entries' => []];
    }

    protected function keep(ContentArchive $archive, ManagedStorage $storage): StoredFile
    {
        $made = self::path($archive);
        $path = ContentFiles::ARCHIVE_PURPOSE.'/'.bin2hex(random_bytes(16)).'.zip';

        $disk = $storage->keep(new UploadedFile($made, $archive->name, 'application/zip', UPLOAD_ERR_OK, true), $path, 'public');

        return StoredFile::query()->create([
            'purpose' => ContentFiles::ARCHIVE_PURPOSE,
            'disk' => $disk,
            'path' => $path,
            'visibility' => StorageVisibility::Public,
            'mime_type' => 'application/zip',
            'size_bytes' => (int) filesize($made),
            'checksum' => null,
            'is_encrypted' => false,
            'created_by' => $archive->requested_by,
        ]);
    }

    protected function thereIsRoom(ContentArchive $archive): bool
    {
        $free = @disk_free_space(dirname(self::path($archive)));
        $left = $archive->bytes_total - $archive->bytes_done;

        return $free === false || $free > $left + (int) config('content_library.archives.spare_megabytes') * 1024 * 1024;
    }

    protected function giveUp(ContentArchive $archive, string $why): void
    {
        $archive->forceFill(['status' => ContentArchive::FAILED, 'failure' => $why])->save();
        self::clear($archive);
    }
}
