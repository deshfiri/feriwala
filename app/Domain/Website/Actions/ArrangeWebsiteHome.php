<?php

namespace App\Domain\Website\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Home\HomeSections;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteHomeSection;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Queries\WebsiteCategories;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A partner arranging their storefront's home page (D52): which sections it
 * shows and in what order, each one's title and how many it shows, and the
 * products or categories they picked for it by hand.
 *
 * Saved whole, in the order given. A picked product must be one of this
 * website's own products, and a picked category one its products are in, so
 * nothing from another shop can be put on this one. The change is audited and
 * tells the storefront to read its site again.
 *
 * @phpstan-type SectionInput array{
 *     key: string,
 *     enabled: bool,
 *     title: string|null,
 *     limit: int,
 *     picked: list<string>,
 * }
 */
class ArrangeWebsiteHome
{
    /** The longest title a section may have. */
    public const TITLE_LENGTH = 80;

    public function __construct(
        protected RecordAuditLog $audit,
        protected AnnounceWebsiteUpdated $announce,
        protected WebsiteCategories $categories,
    ) {}

    /**
     * @param  list<SectionInput>  $sections  already validated for shape; every section, in order
     *
     * @throws WebsiteRefused
     */
    public function handle(Website $website, User $actor, array $sections): void
    {
        $keys = array_column($sections, 'key');
        sort($keys);
        $expected = HomeSections::keys();
        sort($expected);

        if ($keys !== $expected) {
            throw new WebsiteRefused(__('website_home.refused.sections_incomplete'), 'sections');
        }

        $resolved = [];

        foreach ($sections as $index => $section) {
            $limit = $section['limit'];

            if ($limit < 1 || $limit > HomeSections::MOST) {
                throw new WebsiteRefused(__('website_home.refused.limit', ['most' => HomeSections::MOST]), "sections.{$index}.limit");
            }

            $picked = array_values(array_unique($section['picked']));

            if (count($picked) > HomeSections::MOST) {
                throw new WebsiteRefused(__('website_home.refused.too_many_picked', ['most' => HomeSections::MOST]), "sections.{$index}.picked");
            }

            $resolved[] = [
                ...$section,
                'title' => $this->title($section['title'], $section['key']),
                'ids' => HomeSections::kind($section['key']) === HomeSections::CATEGORIES
                    ? $this->categoryIds($website, $picked, $index)
                    : $this->productIds($website, $picked, $index),
            ];
        }

        DB::transaction(function () use ($website, $resolved): void {
            foreach ($resolved as $position => $section) {
                /** @var WebsiteHomeSection $row */
                $row = WebsiteHomeSection::query()->updateOrCreate(
                    ['website_id' => $website->id, 'key' => $section['key']],
                    [
                        'title' => $section['title'],
                        'is_enabled' => $section['enabled'],
                        'item_limit' => $section['limit'],
                        'position' => $position,
                    ],
                );

                $row->items()->delete();

                $column = HomeSections::kind($section['key']) === HomeSections::CATEGORIES ? 'category_id' : 'website_product_id';

                foreach ($section['ids'] as $itemPosition => $id) {
                    $row->items()->create([$column => $id, 'position' => $itemPosition]);
                }
            }
        });

        $this->audit->handle(new AuditEntry(
            action: 'website.home_arranged',
            actorId: $actor->id,
            auditableType: Website::class,
            auditableId: $website->id,
            after: ['sections' => array_map(fn (array $section) => [
                'key' => $section['key'],
                'enabled' => $section['enabled'],
                'title' => $section['title'],
                'limit' => $section['limit'],
                'picked' => count($section['ids']),
            ], $resolved)],
            accountId: $website->business_account_id,
            module: 'website',
        ));

        $this->announce->handle($website);
    }

    /** No title, or the one it would have anyway, keeps following the language. */
    protected function title(?string $title, string $key): ?string
    {
        $title = $title === null ? '' : trim($title);

        if ($title === '' || $title === HomeSections::defaultTitle($key)) {
            return null;
        }

        return mb_substr($title, 0, self::TITLE_LENGTH);
    }

    /**
     * @param  list<string>  $publicIds
     * @return list<int>
     *
     * @throws WebsiteRefused
     */
    protected function productIds(Website $website, array $publicIds, int $index): array
    {
        if ($publicIds === []) {
            return [];
        }

        $ids = WebsiteProduct::query()
            ->where('website_id', $website->id)
            ->whereIn('public_id', $publicIds)
            ->pluck('id', 'public_id');

        return $this->inOrder($publicIds, $ids->all(), $index);
    }

    /**
     * @param  list<string>  $publicIds
     * @return list<int>
     *
     * @throws WebsiteRefused
     */
    protected function categoryIds(Website $website, array $publicIds, int $index): array
    {
        if ($publicIds === []) {
            return [];
        }

        $ids = $this->categories->chosen($website)
            ->whereIn('public_id', $publicIds)
            ->pluck('id', 'public_id');

        return $this->inOrder($publicIds, $ids->all(), $index);
    }

    /**
     * @param  list<string>  $publicIds
     * @param  array<string, int>  $found
     * @return list<int>
     *
     * @throws WebsiteRefused
     */
    protected function inOrder(array $publicIds, array $found, int $index): array
    {
        $ids = [];

        foreach ($publicIds as $publicId) {
            if (! isset($found[$publicId])) {
                throw new WebsiteRefused(__('website_home.refused.not_yours'), "sections.{$index}.picked");
            }

            $ids[] = (int) $found[$publicId];
        }

        return $ids;
    }
}
