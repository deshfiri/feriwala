<?php

namespace App\Listeners;

use App\Domain\Notification\Website\CollectSmsCharges;
use App\Domain\Wallet\Events\WalletCredited;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * Money arrived in a wallet — a top-up, a profit, a sale: what the account
 * owes for website SMS is taken from it now, in one go (D42). Safe to repeat:
 * a charge already taken is never taken again.
 */
class CollectSmsChargesOnWalletCredit
{
    public function __construct(
        protected CollectSmsCharges $collect,
        protected LogManager $log,
    ) {}

    public function handle(WalletCredited $event): void
    {
        try {
            $this->collect->forAccount($event->businessAccountId);
        } catch (Throwable $throwable) {
            $this->log->channel('stack')->error('Could not collect website SMS charges after a wallet credit', [
                'business_account_id' => $event->businessAccountId,
                'error' => $throwable::class,
            ]);
        }
    }
}
