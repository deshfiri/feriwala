<?php

namespace App\Listeners;

use App\Domain\Order\Actions\RecoverOutstandingCharges;
use App\Domain\Wallet\Events\WalletCredited;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * Money arrived in a wallet: what the Partner owes for delivery outcomes and
 * return cases is collected from it now, oldest first (D55). Safe to repeat: a
 * charge already collected is never collected again.
 */
class RecoverOutstandingChargesOnWalletCredit
{
    public function __construct(
        protected RecoverOutstandingCharges $recover,
        protected LogManager $log,
    ) {}

    public function handle(WalletCredited $event): void
    {
        try {
            $this->recover->handle($event->businessAccountId);
        } catch (Throwable $throwable) {
            $this->log->channel('stack')->error('Could not collect owed charges after a wallet credit', [
                'business_account_id' => $event->businessAccountId,
                'error' => $throwable::class,
            ]);
        }
    }
}
