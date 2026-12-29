<?php

namespace App\Domain\Website\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\Order\WholesaleFloor;
use App\Domain\Package\Entitlements;
use App\Domain\Website\Data\WebsitePricingTerms;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Queries\ResolveWebsitePriceRule;
use App\Domain\Website\Queries\WebsiteSuccession;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The products a partner had on sale on a closed website, put on the website
 * that took its place (D84).
 *
 * A partner who closed a website and opened another lost every product they had
 * chosen, priced and published: the new website started empty. Now each one is
 * chosen again for the new website through the same steps a partner takes, with
 * every check they have, and published where it may be.
 *
 * **Nothing goes on sale at a price the partner never set.** A product whose
 * price Banij no longer allows is chosen, not published, for the partner to
 * price again; so is one that may not be published now (no stock left, the limit
 * reached). One Banij no longer offers, or the account may no longer sell, is
 * not added.
 *
 * **Only ever adds, and only to the website in the closed one's place**
 * ({@see WebsiteSuccession}). A product any shop since has had is left alone,
 * one the partner deleted there included: they have decided about it since. The
 * closed website's own rows are not changed; they keep their orders and history.
 */
class CarryOverWebsiteProducts
{
    /** On sale on the new website. */
    public const PUBLISHED = 'published';

    /** On the new website, for the partner to finish; the reason says why. */
    public const CHOSEN = 'chosen';

    /** Not added: no longer the account's to sell. */
    public const REFUSED = 'refused';

    /** Something broke on this one; the rest went on. */
    public const FAILED = 'failed';

    public function __construct(
        protected WebsiteSuccession $succession,
        protected SelectProductForWebsite $select,
        protected UpdateWebsiteProduct $update,
        protected SetWebsiteProductPublication $publication,
        protected ResolveWebsitePriceRule $pricing,
        protected Entitlements $entitlements,
        protected DatabaseManager $database,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * What a closed website had on sale, in its own order.
     *
     * @return Collection<int, WebsiteProduct>
     */
    public function onSaleAt(Website $closed): Collection
    {
        return WebsiteProduct::query()
            ->where('website_id', $closed->id)
            ->published()
            ->withLiveProduct()
            ->with('product')
            ->orderBy('display_order')
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    /**
     * What it had on sale that no shop in its place has ever had, nor the
     * website it is going to.
     *
     * What the platform itself chose on a shop since closed, and never put on
     * sale, was nobody's decision: it does not count as had.
     *
     * @return Collection<int, WebsiteProduct>
     */
    public function missing(Website $closed, ?Website $to = null): Collection
    {
        $shops = $this->succession->after($closed);

        if ($to !== null && ! $shops->contains(fn (Website $shop): bool => $shop->is($to))) {
            $shops->push($to);
        }

        $since = WebsiteProduct::withTrashed()
            ->whereIn('website_id', $shops->pluck('id'))
            ->whereNot(fn ($query) => $query
                ->whereNull('created_by')
                ->whereNull('published_at')
                // Deleted is the partner's decision, whoever chose it.
                ->whereNull('deleted_at')
                ->whereIn('website_id', $shops->where('status', WebsiteStatus::Closed)->pluck('id')))
            ->pluck('product_id')
            ->flip();

        return $this->onSaleAt($closed)
            ->reject(fn (WebsiteProduct $row): bool => $since->has($row->product_id))
            ->values();
    }

    /**
     * @param  list<int>|null  $only  the closed website's rows to carry, for a large shop done in parts; all of them when null
     * @param  bool  $again  this part's earlier try was cut short: what it chose and never came to publish is finished
     * @param  list<int>|null  $finish  products an earlier run left failed, to finish now
     * @param  bool  $named  staff named the website it goes to, where time cannot tell
     * @return list<array{product: string, product_id: int, outcome: string, reason: string|null}>
     */
    public function handle(Website $closed, Website $to, ?User $actor = null, ?array $only = null, bool $again = false, ?array $finish = null, bool $named = false): array
    {
        $allowed = $named
            ? $closed->status === WebsiteStatus::Closed
                && ! $to->status->isTerminal()
                && $closed->business_account_id === $to->business_account_id
                && ! $closed->is($to)
            : $this->succession->now($closed)?->is($to) === true;

        if (! $allowed) {
            return [];
        }

        $outcomes = [];

        if ($again || $finish !== null) {
            foreach ($this->cutShort($closed, $to, $only, $again ? null : $finish) as [$old, $new]) {
                $outcomes[] = $this->attempt($old, fn (): array => $this->publish($old, $new, $actor));
            }
        }

        $rows = $this->missing($closed, $to)
            ->when($only !== null, fn (Collection $rows) => $rows->whereIn('id', $only ?? []));

        foreach ($rows as $old) {
            $outcomes[] = $this->attempt($old, function () use ($old, $to, $actor): array {
                // Chosen with the partner's own price, or not at all: a run cut
                // short between the two would leave it at somebody else's.
                $new = $this->database->transaction(function () use ($old, $to, $actor): WebsiteProduct {
                    $new = $this->select->handle($to, $old->product, $actor);
                    $choices = $this->choicesFor($old, $this->termsFor($old, $to));

                    return $choices === [] ? $new : $this->update->handle($new, $actor, $choices);
                });

                return $this->publish($old, $new, $actor);
            });
        }

        if ($outcomes !== []) {
            $this->record($closed, $to, $actor, $outcomes, $named);
        }

        return $outcomes;
    }

    /**
     * The products the last run from this closed website to this one left
     * failed (something broke, not a refusal), as the activity log has them.
     *
     * @return list<int>
     */
    public function failedLastTime(Website $closed, Website $to): array
    {
        $last = AuditLog::query()
            ->where('action', 'website.products_carried_over')
            ->where('auditable_type', Website::class)
            ->where('auditable_id', $to->id)
            ->where('before->website_id', $closed->id)
            ->latest('id')
            ->first();

        $left = is_array($last?->after) && is_array($last->after['not_on_sale'] ?? null) ? $last->after['not_on_sale'] : [];

        return array_values(array_unique(array_map(
            fn (array $one): int => (int) $one['product_id'],
            array_filter($left, fn (mixed $one): bool => is_array($one) && ($one['outcome'] ?? null) === self::FAILED && isset($one['product_id'])),
        )));
    }

    /**
     * One product, on its own: one that breaks does not cost the rest.
     *
     * @param  callable(): array{0: string, 1: string|null}  $step
     * @return array{product: string, product_id: int, outcome: string, reason: string|null}
     */
    protected function attempt(WebsiteProduct $old, callable $step): array
    {
        try {
            [$outcome, $reason] = $step();
        } catch (WebsiteRefused $refused) {
            [$outcome, $reason] = [self::REFUSED, $refused->getMessage()];
        } catch (Throwable $exception) {
            report($exception);
            [$outcome, $reason] = [self::FAILED, $exception->getMessage()];
        }

        return ['product' => $old->product->name, 'product_id' => $old->product_id, 'outcome' => $outcome, 'reason' => $reason];
    }

    /**
     * Put on sale, if it carries the price the partner set and may be published.
     *
     * @return array{0: string, 1: string|null}
     */
    protected function publish(WebsiteProduct $old, WebsiteProduct $new, ?User $actor): array
    {
        $terms = $this->termsFor($old, $new->website);

        if ($this->partnerSetsThePriceUnder($terms) && ($old->price === null || $new->price === null || ! $new->price->equals($old->price))) {
            $refusal = $old->price === null ? null : $terms->refusalFor($old->price);

            return [self::CHOSEN, ($refusal === null ? WebsiteRefused::priceRequired() : WebsiteRefused::priceRefused($refusal, $terms))->getMessage()];
        }

        try {
            $this->publication->publish($new, $actor);
        } catch (WebsiteRefused $refused) {
            return [self::CHOSEN, $refused->getMessage()];
        }

        return [self::PUBLISHED, null];
    }

    /**
     * The partner's own choices for the product that they may still make: its
     * price, a promotion not yet over, and how it is shown. Where Banij sets
     * the price, the one it suggests is already on the new row.
     *
     * @return array<string, mixed>
     */
    protected function choicesFor(WebsiteProduct $old, WebsitePricingTerms $terms): array
    {
        $choices = array_filter([
            'display_order' => $old->display_order,
            'is_featured' => $old->is_featured ?: null,
            'promo_title' => $old->promo_title,
            'marketing_description' => $old->marketing_description,
        ], fn (mixed $value, string $field): bool => $value !== null && ! $terms->locks($field), ARRAY_FILTER_USE_BOTH);

        if (! $this->partnerSetsThePriceUnder($terms) || $old->price === null || $terms->refusalFor($old->price) !== null) {
            return $choices;
        }

        $choices['price'] = $old->price->toDecimal();

        $promotion = $old->promotional_price;

        if ($promotion !== null
            && ! $terms->locks('promotional_price')
            && $terms->refusalFor($promotion) === null
            && $promotion->lessThan($old->price)
            // No longer a discount the partner can afford: the price alone goes over (D144).
            && ! $promotion->lessThan(app(WholesaleFloor::class)->leastPrice($old->product, app(WholesalePriceResolver::class)->highestUnitPrice($old->product)))
            && ! ($old->promotion_ends_at?->isPast() ?? false)) {
            $choices['promotional_price'] = $promotion->toDecimal();
            $choices['promotion_starts_at'] = $old->promotion_starts_at?->toIso8601String();
            $choices['promotion_ends_at'] = $old->promotion_ends_at?->toIso8601String();
        }

        return $choices;
    }

    protected function partnerSetsThePriceUnder(WebsitePricingTerms $terms): bool
    {
        return $terms->allowsUserPricing && ! $terms->locks('price');
    }

    protected function termsFor(WebsiteProduct $old, Website $to): WebsitePricingTerms
    {
        return $this->pricing->for($old->product, $this->entitlements->activePackage($to->businessAccount)?->package);
    }

    /**
     * Products an earlier run of this part chose and never came to publish:
     * chosen by the platform, not by a person, and never on sale since.
     *
     * @param  list<int>|null  $only
     * @param  list<int>|null  $products  only these products, where named
     * @return list<array{0: WebsiteProduct, 1: WebsiteProduct}>
     */
    protected function cutShort(Website $closed, Website $to, ?array $only, ?array $products = null): array
    {
        $chosen = WebsiteProduct::query()
            ->where('website_id', $to->id)
            ->where('status', WebsiteProductStatus::Selected->value)
            ->whereNull('created_by')
            ->whereNull('published_at')
            ->when($products !== null, fn ($query) => $query->whereIn('product_id', $products ?? []))
            ->with(['website.businessAccount', 'product'])
            ->get()
            ->keyBy('product_id');

        $pairs = [];

        foreach ($this->onSaleAt($closed)->when($only !== null, fn (Collection $rows) => $rows->whereIn('id', $only ?? [])) as $old) {
            $new = $chosen->get($old->product_id);

            if ($new !== null) {
                $pairs[] = [$old, $new];
            }
        }

        return $pairs;
    }

    /**
     * What came across and what did not, each with its reason, so that anyone
     * asked about it later can answer.
     *
     * @param  list<array{product: string, product_id: int, outcome: string, reason: string|null}>  $outcomes
     */
    protected function record(Website $closed, Website $to, ?User $actor, array $outcomes, bool $named): void
    {
        $this->audit->handle(new AuditEntry(
            action: 'website.products_carried_over',
            actorId: $actor?->id,
            actorType: $actor === null ? 'system' : 'user',
            auditableType: Website::class,
            auditableId: $to->id,
            before: ['website_id' => $closed->id],
            after: [
                ...array_count_values(array_column($outcomes, 'outcome')),
                // Staff named the website, where time could not tell.
                'named_by_staff' => $named,
                'not_on_sale' => array_values(array_filter($outcomes, fn (array $one): bool => $one['outcome'] !== self::PUBLISHED)),
            ],
            accountId: $to->business_account_id,
            module: 'website',
        ));
    }
}
