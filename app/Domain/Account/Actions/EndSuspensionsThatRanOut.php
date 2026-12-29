<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Supplier\Actions\ReactivateSupplier;
use App\Domain\Supplier\Models\Supplier;
use Throwable;

/**
 * Lifts every suspension whose period is over (D149), through the same actions
 * staff use, so the history, the audit log and the notice are the same too.
 *
 * Both look again under their lock, so one extended, lifted or closed in the
 * meantime is left as it is, and two sweeps at once lift it once.
 */
class EndSuspensionsThatRanOut
{
    protected const REASON = 'The suspension period is over.';

    public function __construct(
        protected ReactivateAccount $reactivateAccount,
        protected ReactivateSupplier $reactivateSupplier,
    ) {}

    /** How many were lifted. */
    public function sweep(): int
    {
        $lifted = 0;

        foreach (BusinessAccount::query()->suspensionRanOut()->orderBy('id')->get() as $account) {
            $lifted += $this->lift(fn () => $this->reactivateAccount->handle($account, null, self::REASON));
        }

        foreach (Supplier::query()->suspensionRanOut()->orderBy('id')->get() as $supplier) {
            $lifted += $this->lift(fn () => $this->reactivateSupplier->handle($supplier, null, self::REASON));
        }

        return $lifted;
    }

    /** One that cannot be lifted is reported, and never keeps the others suspended. */
    protected function lift(callable $reactivate): int
    {
        try {
            $reactivate();

            return 1;
        } catch (Throwable $throwable) {
            report($throwable);

            return 0;
        }
    }
}
