<?php

namespace App\Domain\Website\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Home\ProductLabels;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteLabel;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The labels a partner puts on their storefront's products (D52): the built-in
 * ones every shop starts with, renamed and recoloured as they like, and their
 * own. A built-in label is never deleted, because a home page section finds
 * "its" products by it.
 *
 * A product's labels are part of what the storefront reads for it, so changing
 * them makes that product new to `updated_since` again; renaming or recolouring
 * a label does the same for every product carrying it.
 */
class ManageWebsiteLabels
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected AnnounceWebsiteUpdated $announce,
        protected SyncWebsiteProduct $sync,
    ) {}

    /**
     * This website's labels, the built-in ones made the first time they are asked for.
     *
     * @return Collection<int, WebsiteLabel>
     */
    public function all(Website $website): Collection
    {
        $have = $website->labels()->whereNotNull('key')->pluck('key')->all();
        $missing = array_diff(array_keys(ProductLabels::BUILT_IN), $have);

        if ($missing !== []) {
            $position = (int) $website->labels()->max('position');

            foreach (ProductLabels::BUILT_IN as $key => $colours) {
                if (! in_array($key, $missing, true)) {
                    continue;
                }

                // Two first visits at once must not make the label twice.
                WebsiteLabel::query()->firstOrCreate(
                    ['website_id' => $website->id, 'key' => $key],
                    [
                        'name' => ProductLabels::defaultName($key),
                        'background' => $colours['background'],
                        'color' => $colours['color'],
                        'position' => ++$position,
                    ],
                );
            }
        }

        return $website->labels()->get();
    }

    /**
     * @param  array{name: string, background: string, color: string}  $details  already validated
     *
     * @throws WebsiteRefused
     */
    public function add(Website $website, User $actor, array $details): WebsiteLabel
    {
        $this->assertColours($details);

        $label = DB::transaction(function () use ($website, $details): WebsiteLabel {
            Website::query()->whereKey($website->id)->lockForUpdate()->first();

            $labels = $this->all($website);

            if ($labels->count() >= ProductLabels::MOST) {
                throw new WebsiteRefused(__('website_home.refused.too_many_labels', ['most' => ProductLabels::MOST]), 'name');
            }

            $this->assertNameFree($labels, $details['name']);

            return $website->labels()->create([
                'name' => trim($details['name']),
                'background' => strtolower($details['background']),
                'color' => strtolower($details['color']),
                'position' => (int) $labels->max('position') + 1,
            ]);
        });

        $this->record($website, $actor, 'website.label_added', $label->payload());

        return $label;
    }

    /**
     * @param  array{name: string, background: string, color: string}  $details  already validated
     *
     * @throws WebsiteRefused
     */
    public function update(Website $website, User $actor, string $label, array $details): WebsiteLabel
    {
        $this->assertColours($details);

        $record = $this->find($website, $label);

        $this->assertNameFree($this->all($website)->except([$record->id]), $details['name']);

        $record->fill([
            'name' => trim($details['name']),
            'background' => strtolower($details['background']),
            'color' => strtolower($details['color']),
        ]);

        if (! $record->isDirty()) {
            return $record;
        }

        $record->save();

        $this->record($website, $actor, 'website.label_updated', $record->payload());
        $this->productsChanged($website, $this->productIds($record));

        return $record;
    }

    /**
     * @throws WebsiteRefused
     */
    public function remove(Website $website, User $actor, string $label): void
    {
        $record = $this->find($website, $label);

        if ($record->isBuiltIn()) {
            throw new WebsiteRefused(__('website_home.refused.built_in'), 'label');
        }

        $products = $this->productIds($record);

        $record->delete();

        $this->record($website, $actor, 'website.label_removed', $record->payload());
        $this->productsChanged($website, $products);
    }

    /**
     * The labels on one of this website's products, replaced by these.
     *
     * @param  list<string>  $labels  label public ids
     *
     * @throws WebsiteRefused
     */
    public function assign(Website $website, User $actor, WebsiteProduct $selection, array $labels): void
    {
        abort_unless($selection->website_id === $website->id, 404);

        $labels = array_values(array_unique($labels));

        if (count($labels) > ProductLabels::MOST_PER_PRODUCT) {
            throw new WebsiteRefused(__('website_home.refused.too_many_on_product', ['most' => ProductLabels::MOST_PER_PRODUCT]), 'labels');
        }

        $ids = $this->all($website)->whereIn('public_id', $labels)->pluck('id')->all();

        if (count($ids) !== count($labels)) {
            throw new WebsiteRefused(__('website_home.refused.not_yours'), 'labels');
        }

        $changes = $selection->labels()->sync($ids);

        if ($changes['attached'] === [] && $changes['detached'] === []) {
            return;
        }

        $this->audit->handle(new AuditEntry(
            action: 'website.product_labelled',
            actorId: $actor->id,
            auditableType: WebsiteProduct::class,
            auditableId: $selection->id,
            after: ['labels' => $selection->labels()->pluck('name')->all()],
            accountId: $website->business_account_id,
            module: 'website',
        ));

        $this->productsChanged($website, [$selection->id]);
    }

    /**
     * @return list<int>
     */
    protected function productIds(WebsiteLabel $label): array
    {
        return array_values($label->products()->pluck('website_products.id')->map(fn (mixed $id) => (int) $id)->all());
    }

    /**
     * @throws WebsiteRefused
     */
    protected function find(Website $website, string $label): WebsiteLabel
    {
        $this->all($website);

        $record = $website->labels()->where('public_id', $label)->first();

        abort_if($record === null, 404);

        return $record;
    }

    /**
     * @param  array{background: string, color: string}  $details
     *
     * @throws WebsiteRefused
     */
    protected function assertColours(array $details): void
    {
        foreach (['background', 'color'] as $field) {
            if (preg_match(ProductLabels::COLOUR, $details[$field]) !== 1) {
                throw new WebsiteRefused(__('website_home.refused.colour'), $field);
            }
        }
    }

    /**
     * @param  Collection<int, WebsiteLabel>  $others
     *
     * @throws WebsiteRefused
     */
    protected function assertNameFree(Collection $others, string $name): void
    {
        $name = mb_strtolower(trim($name));

        if ($others->contains(fn (WebsiteLabel $label) => mb_strtolower($label->name) === $name)) {
            throw new WebsiteRefused(__('website_home.refused.name_taken'), 'name');
        }
    }

    /**
     * What the storefront reads for these products changed: they are new to
     * `updated_since`, a published one is announced, and the home page —
     * which sections fill by label — is read again.
     *
     * @param  list<int>  $ids
     */
    protected function productsChanged(Website $website, array $ids): void
    {
        if ($ids !== []) {
            WebsiteProduct::query()->whereIn('id', $ids)->toBase()->update([
                'updated_at' => CarbonImmutable::now(),
                'sync_status' => WebsiteSyncStatus::Pending->value,
            ]);

            // One announcement each is cheap for a handful; a label on hundreds
            // is left to the site announcement and `updated_since`.
            if (count($ids) <= 20) {
                WebsiteProduct::query()
                    ->whereIn('id', $ids)
                    ->where('status', WebsiteProductStatus::Published->value)
                    ->get()
                    ->each(fn (WebsiteProduct $selection) => $this->sync->handle($selection, WebhookEvent::ProductUpdated));
            }
        }

        $this->announce->handle($website);
    }

    /**
     * @param  array<string, mixed>  $after
     */
    protected function record(Website $website, User $actor, string $action, array $after): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: Website::class,
            auditableId: $website->id,
            after: $after,
            accountId: $website->business_account_id,
            module: 'website',
        ));
    }
}
