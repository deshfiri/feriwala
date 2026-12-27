<?php

namespace App\Listeners;

use App\Domain\Order\Actions\FollowPlatformFeeRate;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\PlatformFee\Events\PlatformFeeRatesChanged;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * The Platform fee's rate changed: the Storefront profits still awaiting payment
 * follow it. The newest at once, while the person who saved it waits, and the rest in
 * the minute sweep ({@see ReleaseDueStorefrontProfits}). A failure never reaches the
 * change that caused it.
 */
class RecalculateStorefrontProfitsOnPlatformFeeChange
{
    protected const AT_ONCE = 50;

    public function __construct(
        protected FollowPlatformFeeRate $follow,
        protected LogManager $log,
    ) {}

    public function handle(PlatformFeeRatesChanged $event): void
    {
        try {
            $this->follow->handle(self::AT_ONCE);
        } catch (Throwable $throwable) {
            $this->log->channel('wallet')->error('Storefront profits could not follow a Platform fee change', [
                'error' => $throwable->getMessage(),
            ]);
        }
    }
}
