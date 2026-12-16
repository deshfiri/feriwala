<?php

namespace App\Domain\Storage\Actions;

use App\Domain\Account\Models\ContactVerificationEvent;
use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\Category;
use App\Domain\Courier\Models\ShipmentLabel;
use App\Domain\Settings\Enums\BrandingAsset;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Storage\MigrationSources;
use App\Domain\Storage\Models\StoredFile;
use App\Domain\Storage\R2StorageSettings;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCategory;
use App\Domain\Website\Models\WebsiteSlide;
use App\Integrations\Storage\R2Manager;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use RuntimeException;
use Throwable;

/**
 * Uploads live on Cloudflare R2 and nowhere else (D73; Project Owner,
 * 2026-12-17: "do not store any images locally"). Moving an older file there
 * used to leave its original behind on the server. This takes the originals away,
 * from the four folders uploads were ever kept in and from nowhere else.
 *
 * **Nothing is removed on trust.** A file goes only when R2 holds the very same
 * bytes under the same name, read back and compared now. It stays, and is
 * counted, when:
 *
 *   - `waiting`: its record still points here; {@see RunStorageMigration} moves it;
 *   - `needed`: a record that can never be changed says it is here (the proof kept
 *     of a checked contact, the logo frozen on a printed label). It is copied to
 *     R2 as well, and read from here;
 *   - `different`: R2 holds something else under that name;
 *   - `unknown`: nothing names it. Never sent to R2, as its record may have been
 *     deleted on purpose.
 *
 * A picture from before every file had a record -- a shop's or a brand's logo, a
 * slide, Banij's own -- is put on R2 first, where Banij already looks for it.
 */
class ClearServerCopies
{
    /** The folders uploads were kept in before R2 (config/filesystems.php). */
    public const DISKS = ['public', 'private', 'kyc', 'supplier-media'];

    /** At most this many files are read back from R2 in one run; the next takes the rest. */
    private const MOST = 1000;

    private const LAST = 'storage:server-copies';

    public function __construct(
        protected R2Manager $r2,
        protected R2StorageSettings $settings,
        protected SettingsRepository $values,
        protected FilesystemFactory $filesystem,
        protected Cache $cache,
    ) {}

    /** Only where R2 is the one place uploads are kept: never on a machine that keeps them itself. */
    public function applies(): bool
    {
        return $this->settings->isAvailable() && (bool) config('uploads.r2_only');
    }

    /**
     * @return array<string, int> how many files went which way; empty where it does not apply
     */
    public function handle(): array
    {
        if (! $this->applies()) {
            return [];
        }

        $r2 = $this->r2->disk($this->settings->toR2ManagerCredentials());
        $tally = ['removed' => 0, 'waiting' => 0, 'needed' => 0, 'different' => 0, 'unknown' => 0, 'left_for_later' => 0];
        $read = 0;

        foreach (self::DISKS as $disk) {
            $local = $this->filesystem->disk($disk);

            foreach ($local->allFiles() as $path) {
                // `.gitignore` and the like came with Banij, not from anybody.
                if (str_starts_with(basename($path), '.')) {
                    continue;
                }

                if ($read >= self::MOST) {
                    $tally['left_for_later']++;

                    continue;
                }

                try {
                    $went = $this->settle($local, $r2, $disk, $path);
                    $tally[$went]++;
                    $read += in_array($went, ['waiting', 'unknown'], true) ? 0 : 1;
                } catch (Throwable $exception) {
                    // R2 did not answer, say: it stays, and the next run looks again.
                    report($exception);
                    $tally['left_for_later']++;
                }
            }
        }

        $this->cache->forever(self::LAST, ['counts' => $tally, 'at' => CarbonImmutable::now()->toIso8601String()]);

        return $tally;
    }

    /**
     * What the last run found, for the storage page.
     *
     * @return array{counts: array<string, int>, at: string}|null
     */
    public function last(): ?array
    {
        $last = $this->cache->get(self::LAST);

        if (! is_array($last) || ! is_array($last['counts'] ?? null) || ! is_string($last['at'] ?? null)) {
            return null;
        }

        $counts = [];

        foreach ($last['counts'] as $kind => $files) {
            $counts[(string) $kind] = is_int($files) ? $files : 0;
        }

        return ['counts' => $counts, 'at' => $last['at']];
    }

    protected function settle(Filesystem $local, Filesystem $r2, string $disk, string $path): string
    {
        if ($this->recordedHere($disk, $path)) {
            return 'waiting';
        }

        $fixed = $this->fixedHere($disk, $path);

        if ($fixed || $this->namedByItsAddress($path)) {
            $this->copy($local, $r2, $path);
        }

        if (! $r2->exists($path)) {
            return 'unknown';
        }

        if (! hash_equals(hash('sha256', (string) $local->get($path)), hash('sha256', (string) $r2->get($path)))) {
            return 'different';
        }

        if ($fixed) {
            return 'needed';
        }

        // A folder may refuse without saying why: what is still there is not called gone.
        if (! $local->delete($path) || $local->exists($path)) {
            throw new RuntimeException('A copy of a file that is on Cloudflare R2 could not be removed from this server. Check who owns storage/app.');
        }

        return 'removed';
    }

    /** Never over something already there. */
    protected function copy(Filesystem $local, Filesystem $r2, string $path): void
    {
        if (! $r2->exists($path)) {
            $r2->put($path, (string) $local->get($path));
        }
    }

    /** A record that moves with its file still says it is on this server. */
    protected function recordedHere(string $disk, string $path): bool
    {
        foreach (MigrationSources::all() as $source) {
            $model = $source->modelClass;

            if ($model::query()->where($source->diskColumn, $disk)->where($source->pathColumn, $path)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** A record that is never changed once written says so. */
    protected function fixedHere(string $disk, string $path): bool
    {
        return ContactVerificationEvent::query()->where('evidence_disk', $disk)->where('evidence_path', $path)->exists()
            || ShipmentLabel::query()->where('store_logo_disk', $disk)->where('store_logo_path', $path)->exists();
    }

    /** A picture kept only by its address, with no record saying where it is. */
    protected function namedByItsAddress(string $path): bool
    {
        if (StoredFile::query()->where('path', $path)->exists()) {
            return false;
        }

        return Website::query()->where(fn ($query) => $query->where('logo_path', $path)->orWhere('banner_path', $path)->orWhere('favicon_path', $path))->exists()
            || WebsiteSlide::query()->where('image_path', $path)->exists()
            || WebsiteCategory::query()->where('image_path', $path)->exists()
            || Brand::query()->where('logo_path', $path)->exists()
            || Category::query()->where('image_path', $path)->exists()
            || collect(BrandingAsset::cases())->contains(fn (BrandingAsset $asset) => rescue(fn () => $this->values->get($asset->setting()), null, false) === $path);
    }
}
