<?php

namespace App\Http\Controllers\Concerns;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Order\ManualSalesChannel;
use App\Domain\Order\Queries\CreatableStorefronts;
use App\Domain\Website\Models\Website;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The store a person takes an order on, from what the New order form sent: one
 * of their account's own storefronts, or the business itself while it has none
 * (D144). A 404 for anyone else's, a 403 for one they may not run.
 */
trait ResolvesOrderStorefront
{
    use ResolvesBusinessAccount;

    protected function managedWebsite(Request $request, string $storefront): Website
    {
        $account = $this->businessAccountFor($request);
        $user = $request->user();

        if ($storefront === ManualSalesChannel::VALUE) {
            abort_unless($user instanceof User, 403);

            return app(CreatableStorefronts::class)->business($user, $account->id) ?? abort(404);
        }

        /** @var Website|null $website */
        $website = Website::query()
            ->where('business_account_id', $account->id)
            ->where('public_id', $storefront)
            ->first();

        abort_if($website === null, 404);
        abort_unless($user instanceof User && Gate::forUser($user)->allows('manage', $website), 403);

        return $website;
    }
}
