<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Notifications\Supplier\SupplierFulfilmentCommitmentExpired;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * The scheduled sweep over Supplier fulfilment commitments nobody confirmed
 * in time (Advanced Order Management batch, Commit 2).
 *
 * A Supplier who declines or simply never answers must not corrupt the
 * order, its payable or its inventory state: the commitment is cancelled
 * (freeing the capacity it held, the same release every other terminal move
 * already gives back), its pending payable is cancelled with it, the
 * allocation is marked {@see AllocationStatus::Released} — released, not
 * superseded, since nothing replaces it yet — and the line's fulfilment
 * status returns to {@see OrderFulfillmentStatus::SourceAllocationPending}
 * for staff to choose again. Every move is `System`-sourced; there is no
 * human actor behind a scheduled sweep.
 *
 * Idempotent and safe to re-run: each commitment is re-read and re-checked
 * under its own lock, so a second pass or a confirmation racing the sweep
 * finds nothing left to expire.
 */
class ExpireOverdueFulfilmentCommitments
{
    public function __construct(
        protected ReleaseSupplierCommitment $release,
        protected DatabaseManager $database,
        protected LogManager $log,
    ) {}

    public function handle(): int
    {
        $expired = 0;

        SupplierFulfilmentCommitment::query()
            ->where('status', FulfilmentCommitmentStatus::AwaitingConfirmation->value)
            ->whereNotNull('confirmation_due_at')
            ->where('confirmation_due_at', '<=', CarbonImmutable::now())
            ->orderBy('id')
            ->chunkById(100, function ($commitments) use (&$expired) {
                foreach ($commitments as $commitment) {
                    try {
                        if ($this->expireOne($commitment)) {
                            $expired++;
                        }
                    } catch (Throwable $exception) {
                        $this->log->channel('supplier')->error('Could not expire an overdue fulfilment commitment', [
                            'commitment' => $commitment->reference,
                            'error' => $exception->getMessage(),
                        ]);
                    }
                }
            });

        return $expired;
    }

    protected function expireOne(SupplierFulfilmentCommitment $commitment): bool
    {
        return $this->database->transaction(function () use ($commitment) {
            /** @var SupplierFulfilmentCommitment|null $locked */
            $locked = SupplierFulfilmentCommitment::query()->lockForUpdate()->find($commitment->id);

            if ($locked === null
                || $locked->status !== FulfilmentCommitmentStatus::AwaitingConfirmation
                || $locked->confirmation_due_at === null
                || $locked->confirmation_due_at->isAfter(CarbonImmutable::now())) {
                return false;
            }

            $reason = 'The Vendor confirmation deadline passed without a response.';

            $this->release->handle($locked, $reason, null, SupplierStatusChangeSource::System);

            $supplier = $commitment->offer->supplier;

            Notification::send($supplier, (new SupplierFulfilmentCommitmentExpired($commitment))->locale($supplier->locale));

            return true;
        });
    }
}
