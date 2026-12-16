<?php

namespace App\Domain\Website\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Website\Models\WebsiteHomeSectionItem;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use Illuminate\Database\DatabaseManager;

/**
 * Deleting a product from one storefront (§15).
 *
 * It leaves the website's list, its home page and its labels. What it was sold
 * as stays: every order line names its selection, so the row is kept, unlisted,
 * and the orders, returns and exchanges that read it go on working. The
 * catalogue product, the owner's stock and their other websites are untouched,
 * and choosing the product again starts a new selection.
 *
 * Like unpublishing, never refused. A product still on sale is taken off first,
 * so the storefront is told to stop showing it.
 */
class DeleteProductFromWebsite
{
    public function __construct(
        protected SetWebsiteProductPublication $publication,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    public function handle(WebsiteProduct $selection, User $actor): void
    {
        $this->database->transaction(function () use ($selection, $actor) {
            /** @var WebsiteProduct|null $current */
            $current = WebsiteProduct::query()->whereKey($selection->id)->lockForUpdate()->first();

            // Deleted a moment ago, by a second click or another tab.
            if ($current === null) {
                return;
            }

            $before = ['status' => $current->status->value, 'price' => $current->price?->toDecimal()];

            $this->publication->unpublish($current, $actor);

            WebsiteHomeSectionItem::query()->where('website_product_id', $current->id)->delete();
            $current->labels()->detach();
            $current->delete();

            $this->audit->handle(new AuditEntry(
                action: 'website.product_deleted',
                actorId: $actor->id,
                auditableType: WebsiteProduct::class,
                auditableId: $current->id,
                before: $before,
                after: ['website_id' => $current->website_id, 'product_id' => $current->product_id],
                accountId: $current->business_account_id,
                module: 'website',
            ));
        });
    }
}
