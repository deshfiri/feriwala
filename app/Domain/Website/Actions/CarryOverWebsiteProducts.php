<?php

namespace App\Domain\Website\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The products a partner had published on a closed website, put on the website
 * that replaced it (2026-12-18).
 *
 * A partner who closed a website and opened another lost every product they had
 * chosen, priced and published: the new website started empty. Now each one is
 * chosen again for the new website through the same steps a partner takes,
 * with the price they had set where it is still allowed, and published where
 * it may be. One that may not (no stock left, no longer offered, the limit
 * reached) is left chosen but not published, with the reason, for the partner
 * to finish. One already on the new website is left as it is, and one the
 * partner has deleted from it stays deleted.
 *
 * Only ever adds to the new website. The closed website's rows are not changed:
 * they keep their orders and history.
 */
class CarryOverWebsiteProducts
{
    public const PUBLISHED = 'published';

    public const CHOSEN = 'chosen';

    public const ALREADY_THERE = 'already_there';

    public const REFUSED = 'refused';

    public function __construct(
        protected SelectProductForWebsite $select,
        protected UpdateWebsiteProduct $update,
        protected SetWebsiteProductPublication $publication,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * What a closed website had on sale, in its own order.
     *
     * @return Collection<int, WebsiteProduct>
     */
    public static function onSaleAt(Website $from): Collection
    {
        return WebsiteProduct::query()
            ->where('website_id', $from->id)
            ->published()
            ->withLiveProduct()
            ->with('product')
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  list<int>|null  $only  the closed website's rows to carry, for a large shop done in parts; all of them when null
     * @return list<array{product: string, outcome: string, reason: string|null}>
     */
    public function handle(Website $from, Website $to, ?User $actor = null, ?array $only = null): array
    {
        if ($from->status !== WebsiteStatus::Closed
            || $to->status->isTerminal()
            || $from->business_account_id !== $to->business_account_id
            || $from->is($to)) {
            return [];
        }

        $onSale = self::onSaleAt($from)
            ->when($only !== null, fn (Collection $rows) => $rows->whereIn('id', $only ?? []));

        if ($onSale->isEmpty()) {
            return [];
        }

        $there = self::knownTo($to);
        $outcomes = [];

        foreach ($onSale as $old) {
            $name = $old->product->name;

            if ($there->has($old->product_id)) {
                $outcomes[] = ['product' => $name, 'outcome' => self::ALREADY_THERE, 'reason' => null];

                continue;
            }

            try {
                $new = $this->select->handle($to, $old->product, $actor);
            } catch (WebsiteRefused $refused) {
                $outcomes[] = ['product' => $name, 'outcome' => self::REFUSED, 'reason' => $refused->getMessage()];

                continue;
            } catch (Throwable $exception) {
                // One product that fails does not cost the partner the rest.
                report($exception);
                $outcomes[] = ['product' => $name, 'outcome' => self::REFUSED, 'reason' => $exception->getMessage()];

                continue;
            }

            $note = $this->copyChoices($old, $new, $actor);

            try {
                $this->publication->publish($new, $actor);
                $outcomes[] = ['product' => $name, 'outcome' => self::PUBLISHED, 'reason' => $note];
            } catch (WebsiteRefused $refused) {
                $outcomes[] = ['product' => $name, 'outcome' => self::CHOSEN, 'reason' => $refused->getMessage()];
            } catch (Throwable $exception) {
                report($exception);
                $outcomes[] = ['product' => $name, 'outcome' => self::CHOSEN, 'reason' => $exception->getMessage()];
            }
        }

        $counts = array_count_values(array_column($outcomes, 'outcome'));

        $this->audit->handle(new AuditEntry(
            action: 'website.products_carried_over',
            actorId: $actor?->id,
            actorType: $actor === null ? 'system' : 'user',
            auditableType: Website::class,
            auditableId: $to->id,
            before: ['website_id' => $from->id],
            after: $counts,
            accountId: $to->business_account_id,
            module: 'website',
        ));

        return $outcomes;
    }

    /**
     * Every product the website has, or had and the partner deleted from it:
     * neither is put on it again.
     *
     * @return Collection<int, int> keyed by product id
     */
    public static function knownTo(Website $website): Collection
    {
        return WebsiteProduct::withTrashed()->where('website_id', $website->id)->pluck('product_id')->flip();
    }

    /**
     * The partner's own choices for the product, where they are still allowed:
     * the price first, then how it is shown. A price no longer allowed leaves
     * the one Banij suggests, and says so.
     */
    protected function copyChoices(WebsiteProduct $old, WebsiteProduct $new, ?User $actor): ?string
    {
        $note = null;

        if ($old->price !== null) {
            try {
                $this->update->handle($new, $actor, ['price' => $old->price->toDecimal()]);
            } catch (WebsiteRefused $refused) {
                $note = $refused->getMessage();
            }
        }

        try {
            $this->update->handle($new, $actor, array_filter([
                'display_order' => $old->display_order,
                'is_featured' => $old->is_featured ?: null,
                'promo_title' => $old->promo_title,
                'marketing_description' => $old->marketing_description,
            ], fn ($value) => $value !== null));
        } catch (WebsiteRefused) {
            // How it is shown is the partner's to set again; the product is there.
        }

        return $note;
    }
}
