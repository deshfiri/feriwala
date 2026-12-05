<?php

namespace App\Listeners;

use App\Domain\Catalog\Events\WholesalePriceChanged;
use App\Domain\Order\Actions\FollowWholesalePriceChange;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * A product's wholesale price changed: the Storefront profits on it not yet
 * credited follow it. A failure never reaches the price change that caused it,
 * and the payout works the profit out again on the price of that moment anyway.
 */
class RecalculateStorefrontProfitsOnPriceChange
{
    public function __construct(
        protected FollowWholesalePriceChange $follow,
        protected LogManager $log,
    ) {}

    public function handle(WholesalePriceChanged $event): void
    {
        try {
            $this->follow->handle($event->productId);
        } catch (Throwable $throwable) {
            $this->log->channel('wallet')->error('Storefront profits could not follow a wholesale price change', [
                'product' => $event->productId,
                'error' => $throwable->getMessage(),
            ]);
        }
    }
}
