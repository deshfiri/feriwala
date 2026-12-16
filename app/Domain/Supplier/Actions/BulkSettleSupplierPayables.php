<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Supplier\Exceptions\SupplierPayableSettlementRefused;
use App\Domain\Supplier\Models\SupplierPayable;
use Throwable;

/**
 * Settle several Supplier payables in one request, each on its own (D25, P13-23).
 *
 * Every payable is processed in {@see SettleSupplierPayable}'s own
 * transaction — never one transaction around the whole batch — so a payable
 * that cannot be settled is reported and skipped rather than rolling back
 * every payable that already succeeded beside it.
 */
class BulkSettleSupplierPayables
{
    public function __construct(
        protected SettleSupplierPayable $settle,
    ) {}

    /**
     * `already` marks one that was settled before: it is fine as it is, and
     * nothing was paid for it now.
     *
     * @param  iterable<SupplierPayable>  $payables
     * @return array<int, array{payable_id: int, reference: string, ok: bool, already: bool, message: ?string}>
     */
    public function handle(iterable $payables, ?int $actorId = null): array
    {
        $results = [];

        foreach ($payables as $payable) {
            // Read before: settling works on a copy of its own.
            $already = $payable->settled_at !== null;
            $message = null;

            try {
                $this->settle->handle($payable, $actorId);
            } catch (SupplierPayableSettlementRefused $refused) {
                $message = $refused->getMessage();
            } catch (Throwable $exception) {
                // A fault, not a refusal: logged, and never shown as it is.
                report($exception);
                $message = trans_choice('supplier.admin.payables.refused.failed', 1);
            }

            $results[] = [
                'payable_id' => $payable->id,
                'reference' => $payable->reference,
                'ok' => $message === null,
                'already' => $message === null && $already,
                'message' => $message,
            ];
        }

        return $results;
    }
}
