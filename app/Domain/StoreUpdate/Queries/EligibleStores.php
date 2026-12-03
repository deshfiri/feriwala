<?php

namespace App\Domain\StoreUpdate\Queries;

use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCredential;
use Illuminate\Database\Eloquent\Builder;

/** The stores there are to update: connected, and being served. */
class EligibleStores
{
    /**
     * @return Builder<Website>
     */
    public function query(): Builder
    {
        return Website::query()
            ->whereIn('status', array_filter(WebsiteStatus::cases(), fn (WebsiteStatus $status) => $status->isLive()
                || in_array($status, [WebsiteStatus::Development, WebsiteStatus::ApiConnectionPending, WebsiteStatus::Maintenance], true)))
            ->whereIn('id', WebsiteCredential::query()->active()->select('website_id'));
    }
}
