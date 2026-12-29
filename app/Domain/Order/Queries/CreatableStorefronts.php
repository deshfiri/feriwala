<?php

namespace App\Domain\Order\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\ManualSalesChannel;
use App\Domain\Website\Models\Website;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * The storefronts a person may take an order on for a customer: their own
 * account's, live, and ones their role is allowed to run.
 *
 * The one answer the "New order" button and the order page both use, so the
 * button and the server never disagree about who may place an order.
 */
class CreatableStorefronts
{
    public function __construct(
        protected ManualSalesChannel $channel,
    ) {}

    /**
     * Their live storefronts. With none, the business itself (D144): a manual
     * order needs no storefront, only a package that lets the business sell.
     *
     * @return list<array{value: string, label: string}>
     */
    public function for(User $user, int $accountId): array
    {
        $storefronts = array_values(Website::query()
            ->where('business_account_id', $accountId)
            ->orderBy('name')
            ->get()
            ->filter(fn (Website $website) => $website->status->isLive() && Gate::forUser($user)->allows('manage', $website))
            ->map(fn (Website $website) => ['value' => $website->public_id, 'label' => $website->name])
            ->all());

        if ($storefronts !== []) {
            return $storefronts;
        }

        $business = $this->business($user, $accountId);

        return $business === null ? [] : [['value' => ManualSalesChannel::VALUE, 'label' => $business->name]];
    }

    /**
     * The business as the store an order goes under, while it has no live
     * storefront and this person may take one for it; null otherwise.
     */
    public function business(User $user, int $accountId): ?Website
    {
        $account = BusinessAccount::query()->find($accountId);

        if ($account === null || ! $this->channel->allowedFor($account)) {
            return null;
        }

        $live = Website::query()->where('business_account_id', $accountId)->get()
            ->contains(fn (Website $website) => $website->status->isLive());

        $business = $this->channel->for($account);

        return ! $live && Gate::forUser($user)->allows('manage', $business) ? $business : null;
    }

    /**
     * The New order page, and where it sends its requests.
     *
     * @return array{create: string, products: string, quote: string, store: string}
     */
    public function urls(): array
    {
        return [
            'create' => route('store-orders.create'),
            'products' => route('store-orders.products'),
            'quote' => route('store-orders.quote'),
            'store' => route('store-orders.store'),
        ];
    }
}
