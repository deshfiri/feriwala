<?php

namespace App\Domain\ContentLibrary\Actions;

use App\Domain\Catalog\Models\ProductContent;
use App\Domain\ContentLibrary\Enums\ContentStatus;
use App\Domain\ContentLibrary\Enums\ContentType;
use App\Domain\ContentLibrary\Models\ContentItem;
use App\Domain\ContentLibrary\Models\ContentRelease;
use App\Domain\ContentLibrary\Support\ContentNumbers;
use App\Domain\Storage\Models\StoredFile;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Copies content of before D92 into releases and items: Content Library items
 * made of blocks, and updates published on a Product's own page.
 *
 * Each becomes one release for each Product it was released to, with its own
 * title and date, and each of its blocks one item, in the same order. Files are
 * pointed at, never copied. What went out first gets the first number.
 *
 * Only ever adds. The earlier rows are read and left as they are, a row that was
 * copied before is passed over, nobody is told, and nothing counts as new.
 *
 * @phpstan-type Report array{releases: int, items: int, already: int, to_review: int, missing_files: list<string>}
 */
class ImportEarlierContent
{
    public function __construct(
        protected ContentNumbers $numbers,
        protected DatabaseManager $database,
    ) {}

    /**
     * @return Report
     */
    public function handle(): array
    {
        $report = ['releases' => 0, 'items' => 0, 'already' => 0, 'to_review' => 0, 'missing_files' => []];

        foreach ($this->waiting() as $row) {
            $this->copy($row, $report);
        }

        return $report;
    }

    /** An update just published on a Product's own page, shown in the library too (D90). */
    public function productUpdate(ProductContent $update): void
    {
        $report = ['releases' => 0, 'items' => 0, 'already' => 0, 'to_review' => 0, 'missing_files' => []];

        $row = new stdClass;
        $row->source = ContentRelease::SOURCE_PRODUCT_UPDATE;
        $row->id = $update->id;
        $row->product_id = $update->product_id;

        $this->copy($row, $report);
    }

    /** That update taken down again: its item goes with it, and lets go of its file. */
    public function forgetProductUpdate(ProductContent $update): void
    {
        $this->database->transaction(function () use ($update): void {
            $this->numbers->hold([$update->product_id]);

            $copied = ContentRelease::withTrashed()
                ->where('source', ContentRelease::SOURCE_PRODUCT_UPDATE)
                ->where('legacy_id', $update->id);
            $types = ContentItem::query()->whereIn('content_release_id', $copied->clone()->select('id'))->whereNotNull('serial')
                ->distinct()->pluck('type')->map(fn (ContentType $type) => $type->value)->all();

            $copied->forceDelete();
            $this->numbers->close($update->product_id, array_values($types));
        });
    }

    /** Takes back everything that was copied; what was uploaded since stays. */
    public function undo(): int
    {
        return $this->database->transaction(function (): int {
            $gone = ContentRelease::withTrashed()->where('source', '!=', ContentRelease::SOURCE_UPLOAD)->forceDelete();

            DB::statement(<<<'SQL'
                DELETE FROM content_sequences s
                WHERE NOT EXISTS (SELECT 1 FROM content_items i WHERE i.product_id = s.product_id AND i.type = s.type)
            SQL);

            return (int) $gone;
        });
    }

    /**
     * What there is to copy, the earliest first, so numbers follow the dates.
     *
     * @return Collection<int, stdClass>
     */
    public function waiting(): Collection
    {
        $library = DB::table('content_library_items')
            ->join('content_library_item_product', 'content_library_item_product.content_library_item_id', '=', 'content_library_items.id')
            ->whereNull('content_library_items.deleted_at')
            ->select(['content_library_items.id', 'content_library_item_product.product_id', 'content_library_items.published_at'])
            ->selectRaw('? as source', [ContentRelease::SOURCE_LIBRARY]);

        $updates = DB::table('product_contents')
            ->select(['id', 'product_id', 'published_at'])
            ->selectRaw('? as source', [ContentRelease::SOURCE_PRODUCT_UPDATE]);

        return DB::query()->fromSub($library->unionAll($updates), 'earlier')
            ->orderBy('published_at')->orderBy('source')->orderBy('id')->orderBy('product_id')
            ->get();
    }

    /**
     * @param  Report  $report
     */
    protected function copy(stdClass $row, array &$report): void
    {
        $this->database->transaction(function () use ($row, &$report): void {
            $done = ContentRelease::withTrashed()
                ->where('source', $row->source)->where('legacy_id', $row->id)->where('product_id', $row->product_id)
                ->exists();

            if ($done) {
                $report['already']++;

                return;
            }

            $earlier = $row->source === ContentRelease::SOURCE_LIBRARY ? $this->libraryItem((int) $row->id) : $this->update((int) $row->id);
            $files = StoredFile::query()
                ->whereIn('public_id', array_filter(array_column($earlier['blocks'], 'file_id')))
                ->get()
                ->keyBy('public_id');

            $release = ContentRelease::create([
                'product_id' => $row->product_id,
                'source' => $row->source,
                'legacy_id' => $row->id,
                'legacy_title' => $earlier['title'],
                'status' => ContentStatus::Published,
                'notify_partners' => false,
                'published_at' => $earlier['published_at'],
                'created_by' => $earlier['created_by'],
                'created_at' => $earlier['published_at'],
            ]);

            $report['releases']++;
            $made = 0;

            foreach ($earlier['blocks'] as $place => $block) {
                $item = $this->itemOf($block, $files);

                if ($item === null) {
                    if (filled($block['file_id'] ?? null)) {
                        $report['missing_files'][] = "{$row->source} #{$row->id}: {$block['file_id']}";
                    }

                    continue;
                }

                ContentItem::create([
                    ...$item,
                    'product_id' => $row->product_id,
                    'content_release_id' => $release->id,
                    'serial' => $this->numbers->next((int) $row->product_id, $item['type'])[0],
                    'status' => ContentStatus::Published,
                    'sort_order' => $place,
                    'created_by' => $earlier['created_by'],
                    'published_at' => $earlier['published_at'],
                    'created_at' => $earlier['published_at'],
                ]);

                $made++;
                $report['to_review'] += isset($item['review_reason']) ? 1 : 0;
            }

            $report['items'] += $made;

            // Nothing in it could be shown before either: kept as the record of it.
            if ($made === 0) {
                $release->delete();
            }
        });
    }

    /**
     * @return array{title: string, blocks: list<array<string, mixed>>, published_at: CarbonImmutable, created_by: int|null}
     */
    protected function libraryItem(int $id): array
    {
        $row = DB::table('content_library_items')->where('id', $id)->sole();

        return [
            'title' => (string) $row->title,
            'blocks' => array_values(array_filter((array) json_decode((string) $row->blocks, true), is_array(...))),
            'published_at' => CarbonImmutable::parse((string) $row->published_at),
            'created_by' => $row->created_by === null ? null : (int) $row->created_by,
        ];
    }

    /**
     * @return array{title: string, blocks: list<array<string, mixed>>, published_at: CarbonImmutable, created_by: int|null}
     */
    protected function update(int $id): array
    {
        $update = ProductContent::query()->with('attachment')->findOrFail($id);
        $blocks = filled($update->body) ? [['type' => 'text', 'text' => $update->body]] : [];

        if ($update->attachment !== null) {
            $blocks[] = ['type' => 'file', 'file_id' => $update->attachment->public_id];
        }

        return [
            'title' => $update->title,
            // A title and nothing else is still news: its words are the text.
            'blocks' => $blocks === [] ? [['type' => 'text', 'text' => $update->title]] : $blocks,
            'published_at' => $update->published_at,
            'created_by' => $update->created_by,
        ];
    }

    /**
     * What a block becomes, or null when there is nothing left to show of it.
     *
     * @param  array<string, mixed>  $block
     * @param  Collection<string, StoredFile>  $files
     * @return array<string, mixed>|null
     */
    protected function itemOf(array $block, Collection $files): ?array
    {
        if (filled($block['file_id'] ?? null)) {
            $file = $files->get((string) $block['file_id']);

            if ($file === null) {
                return null;
            }

            $type = ContentType::forMime($file->mime_type)[0];

            return [
                'type' => $type,
                'stored_file_id' => $file->id,
                'description' => $block['caption'] ?? null,
                'alt' => $block['alt'] ?? null,
                // Only a library picture may have been a poster; an update's is what it was.
                'review_reason' => $type === ContentType::ProductImage && ($block['type'] ?? null) === 'image' ? ContentItem::REVIEW_POSTER_OR_IMAGE : null,
            ];
        }

        if (filled($block['text'] ?? null)) {
            return ['type' => ContentType::GeneralText, 'body' => (string) $block['text']];
        }

        if (filled($block['url'] ?? null)) {
            return [
                'type' => ($block['type'] ?? null) === 'video' ? ContentType::ProductVideo : ContentType::ExternalLink,
                'url' => (string) $block['url'],
                'label' => $block['label'] ?? null,
                'description' => $block['description'] ?? $block['caption'] ?? null,
            ];
        }

        return null;
    }
}
