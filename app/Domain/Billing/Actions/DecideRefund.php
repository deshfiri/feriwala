<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\Refundability;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Exceptions\RefundRefused;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Billing\RefundabilityPolicy;
use App\Domain\Catalog\Policies\CatalogPolicy;
use App\Domain\Notification\Actions\NotifyRequesterOfDecision;
use App\Domain\Notification\Enums\StaffQueue;
use App\Models\User;
use App\Notifications\Requests\RequestDecided;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * An administrator's answer to a refund request (D17).
 *
 * Approve and reject are one action with two outcomes, unlike the activation
 * decisions of D22 — because here they mean the same thing to the account
 * holder's money (nothing has moved yet) and differ only in what follows.
 * Approval is not payment: {@see RefundStatus} keeps `Approved` and `Processed`
 * apart so a gateway refund that fails cannot look like money that went back.
 *
 * Eligibility is **re-checked at the moment of approval**. Between the request
 * and the decision the account can be activated, and a package fee that was
 * refundable on Monday is not on Wednesday. Trusting the request would pay out
 * against a rule that had already stopped applying.
 *
 * Money a customer paid for an order is not judged by that rule (D75): it is owed
 * because of what happened to the order, which was settled when the request was
 * opened. What is checked again is that the money arrived at Banij and is still there.
 */
class DecideRefund
{
    public function __construct(
        protected RefundabilityPolicy $policy,
        protected RefundableAmount $refundable,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public function approve(RefundRequest $request, User $by, ?string $note = null): RefundRequest
    {
        $decided = $this->database->transaction(function () use ($request, $by, $note) {
            $locked = $this->lock($request);

            if ($locked->allocation_type->isOrderMoney() && $locked->refundability === Refundability::Always) {
                $this->checkStillThere($locked);

                return $this->settle($locked, RefundStatus::Approved, $by, $note, 'billing.refund_approved');
            }

            // Re-checked here, inside the lock, against the state as it is now.
            $eligibility = $this->policy->evaluate(
                $locked->payment()->with('allocations')->firstOrFail(),
                $locked->allocation_type,
            );

            if (! $eligibility->isRefundable) {
                throw new InvalidArgumentException(
                    $eligibility->reason ?? 'This can no longer be refunded.'
                );
            }

            return $this->settle($locked, RefundStatus::Approved, $by, $note, 'billing.refund_approved');
        });

        $this->tellRequester($decided);

        return $decided;
    }

    /**
     * The money is Banij's to give back, and this much of it is left.
     *
     * @throws InvalidArgumentException
     */
    protected function checkStillThere(RefundRequest $request): void
    {
        // Locked: two requests on one payment never both take the last of it.
        $payment = $request->payment()->lockForUpdate()->firstOrFail();

        if ($payment->isPartnerOwned()) {
            throw new InvalidArgumentException(RefundRefused::partnerOwnedPayment()->getMessage());
        }

        if (! $payment->status->isSettled() && $payment->status !== PaymentStatus::PartiallyRefunded) {
            throw new InvalidArgumentException(RefundRefused::notSettled($payment->status->label())->getMessage());
        }

        $remaining = $this->refundable->handle($payment, excluding: $request);

        if ($request->amount->greaterThan($remaining)) {
            throw new InvalidArgumentException(RefundRefused::exceedsRemaining($request->amount, $remaining)->getMessage());
        }
    }

    /**
     * @param  bool  $withdrawing  an approval is taken back, rather than a request refused
     *
     * @throws InvalidArgumentException
     */
    public function reject(RefundRequest $request, User $by, string $note, bool $withdrawing = false): RefundRequest
    {
        if (trim($note) === '') {
            // A refusal with no explanation is the one a chargeback dispute
            // cannot be defended with.
            throw new InvalidArgumentException('A rejection needs a reason.');
        }

        $decided = $this->database->transaction(
            fn () => $this->settle(
                $this->lock($request, $withdrawing),
                RefundStatus::Rejected,
                $by,
                $note,
                'billing.refund_rejected',
            )
        );

        $this->tellRequester($decided);

        return $decided;
    }

    /**
     * Tells whoever asked for the refund that it was decided.
     *
     * A staff member who raised it on an account's behalf is sent to the
     * platform's payments screen; an account's own user to their receipt. The
     * reviewer's note stays in the audit trail — it is not copied into the bell.
     */
    protected function tellRequester(RefundRequest $decided): void
    {
        $requester = $decided->requestedBy;

        if ($requester === null) {
            return;
        }

        $isStaff = $requester->hasPlatformAccess() && ! CatalogPolicy::isBusinessIdentity($requester);

        app(NotifyRequesterOfDecision::class)->handle(
            $requester,
            RequestDecided::REFUND,
            $decided->status === RefundStatus::Approved,
            $decided->public_id,
            StaffQueue::RefundRequest->referenceFor($decided),
            [
                'audience' => $isStaff ? 'staff' : 'account',
                'payment' => $decided->payment->public_id,
                'refund' => $decided->public_id,
            ],
        );
    }

    protected function lock(RefundRequest $request, bool $withdrawing = false): RefundRequest
    {
        /** @var RefundRequest $locked */
        $locked = RefundRequest::query()->lockForUpdate()->findOrFail($request->id);

        // An approval nobody has sent yet, or that the gateway turned down, can be taken
        // back (D75), by somebody who means to: never by a decision made at the same time.
        if (! ($withdrawing ? $locked->canBeRejected() && ! $locked->isOpen() : $locked->isOpen())) {
            // Two administrators deciding at once: one wins, and the loser is
            // told rather than silently overwriting a decision already taken.
            throw new InvalidArgumentException(
                'This refund has already been decided.'
            );
        }

        return $locked;
    }

    protected function settle(
        RefundRequest $request,
        RefundStatus $to,
        User $by,
        ?string $note,
        string $action,
    ): RefundRequest {
        $from = $request->status;

        $request->transitionTo($to);

        $request->forceFill([
            'decided_by' => $by->id,
            'decided_at' => now(),
            'decision_note' => $note === null ? null : trim($note),
        ])->save();

        /*
         * D17 requires every refund decision in the financial ledger as well as
         * the audit log. The audit entry is written here; the ledger posting
         * attaches when the ledger lands (Phase 2) — an approval moves no money
         * on its own, so nothing is unrecorded in the meantime.
         */
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $by->id,
            auditableType: RefundRequest::class,
            auditableId: $request->id,
            before: ['status' => $from->value],
            after: [
                'status' => $to->value,
                'amount' => $request->amount->jsonSerialize(),
                'allocation_type' => $request->allocation_type->value,
            ],
            reason: $request->reason,
            note: $request->decision_note,
            accountId: $request->business_account_id,
            module: 'billing',
        ));

        return $request;
    }
}
