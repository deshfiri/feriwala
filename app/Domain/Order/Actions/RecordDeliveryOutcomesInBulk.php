<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Queries\DeliveryOutcomeSettlement;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * The same delivery outcome for many orders at once (D60): a courier's daily
 * delivered list, say, or the parcels it could not deliver.
 *
 * Each order is recorded on its own through {@see RecordDeliveryOutcome}, under
 * its own lock and with every figure worked out again, exactly as the order's
 * own delivery modal does. One order refused never stops the rest: the answer
 * says what was recorded, what already stood there, and what was refused and
 * why.
 *
 * Only outcomes that need no per-order figures are offered. A delivered COD
 * order collected its full amount; a failed one collected nothing from the
 * customer. Anything else — a partial delivery, a reduced COD, a delivery charge
 * the customer paid — is recorded on the order itself.
 */
class RecordDeliveryOutcomesInBulk
{
    public const LIMIT = 100;

    /** The outcomes that can be recorded for many orders at once. */
    public const OUTCOMES = [
        DeliveryOutcome::OutForDelivery,
        DeliveryOutcome::Delivered,
        DeliveryOutcome::PartiallyDelivered,
        DeliveryOutcome::FailedDelivery,
    ];

    public function __construct(
        protected RecordDeliveryOutcome $record,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  list<string>  $publicIds
     * @param  array<string, string>  $amounts  what each order's customer paid, by order public id, when partially delivered
     * @return array{changed: int, unchanged: int, refused: list<array{id: string, reference: string, reason: string}>}
     */
    public function handle(
        User $actor,
        array $publicIds,
        DeliveryOutcome $outcome,
        ?ChargeResponsibility $responsibility = null,
        ?ReturnProgress $returnStatus = null,
        ?string $remarks = null,
        ?string $partialKind = null,
        array $amounts = [],
    ): array {
        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw new InvalidArgumentException(__('delivery_outcome.bulk.outcome_not_offered'));
        }

        if ($responsibility === ChargeResponsibility::Shared) {
            throw new InvalidArgumentException(__('delivery_outcome.bulk.no_shared'));
        }

        $publicIds = array_values(array_unique($publicIds));

        if (count($publicIds) > self::LIMIT) {
            throw new InvalidArgumentException(__('orders.admin.bulk.too_many', ['count' => self::LIMIT]));
        }

        $orders = Order::query()->whereIn('public_id', $publicIds)->get()->keyBy('public_id');
        $result = ['changed' => 0, 'unchanged' => 0, 'refused' => []];

        foreach ($publicIds as $id) {
            $order = $orders->get($id);

            if (! $order instanceof Order) {
                $result['refused'][] = ['id' => $id, 'reference' => $id, 'reason' => __('orders.admin.bulk.not_found')];

                continue;
            }

            if (! Gate::forUser($actor)->allows('transition', $order)) {
                $result['refused'][] = ['id' => $id, 'reference' => $order->reference, 'reason' => __('orders.admin.bulk.not_allowed')];

                continue;
            }

            $submission = $this->submission($outcome, $responsibility, $returnStatus, $remarks, $order, $partialKind, $amounts[$id] ?? null);

            // Already recorded as this: nothing to do, and no second set of charges.
            // A partial delivery carries the amount paid, so it is recorded even then.
            if ($order->delivery_status === $submission->outcome->deliveryStatus() && $outcome !== DeliveryOutcome::PartiallyDelivered) {
                $result['unchanged']++;

                continue;
            }

            // What the customer kept is counted item by item, on the order itself (D74).
            if (OrderDeliveryOutcome::awaitsCount($order)) {
                $result['refused'][] = ['id' => $id, 'reference' => $order->reference, 'reason' => __('delivery_outcome.refused.count_on_order')];

                continue;
            }

            // Updated only while shipped (2026-12-14): once delivered there is nothing to update.
            if (($refusal = DeliveryOutcomeSettlement::refusal($order)) !== null) {
                $result['refused'][] = ['id' => $id, 'reference' => $order->reference, 'reason' => $refusal];

                continue;
            }

            try {
                $this->record->handle($actor, $order, $submission, updating: true);
                $result['changed']++;
            } catch (InvalidArgumentException|IllegalStateTransition $refused) {
                $result['refused'][] = ['id' => $id, 'reference' => $order->reference, 'reason' => $refused->getMessage()];
            }
        }

        $this->audit->handle(new AuditEntry(
            action: 'order.bulk_delivery_outcome',
            actorId: $actor->id,
            after: [
                'outcome' => $outcome->value,
                'responsibility' => $responsibility?->value,
                'orders' => count($publicIds),
                'changed' => $result['changed'],
                'unchanged' => $result['unchanged'],
                'refused' => array_map(fn (array $refusal) => $refusal['reference'], $result['refused']),
            ],
            module: PermissionModule::Order->value,
        ));

        return $result;
    }

    /**
     * What staff would have entered in the order's own modal for this outcome.
     */
    protected function submission(DeliveryOutcome $outcome, ?ChargeResponsibility $responsibility, ?ReturnProgress $returnStatus, ?string $remarks, Order $order, ?string $partialKind = null, ?string $amount = null): DeliveryOutcomeSubmission
    {
        $remarks = $remarks === null || trim($remarks) === '' ? null : trim($remarks);
        $money = $amount === null ? null : Money::fromDecimal($amount, Currency::from($order->currency_code));

        // Partially delivered (D55, amended 2026-12-14), recorded as what it is:
        // the customer kept nothing and paid the delivery charge or less — a
        // failed delivery that waits for its parcel; or kept it all and paid
        // less — delivered, with what was collected and why.
        if ($outcome === DeliveryOutcome::PartiallyDelivered) {
            if ($partialKind === 'all') {
                if ($money === null) {
                    throw new InvalidArgumentException(__('delivery_outcome.bulk.amount_required'));
                }

                return new DeliveryOutcomeSubmission(
                    outcome: DeliveryOutcome::Delivered,
                    collectedCod: $money,
                    adjustmentReason: $remarks ?? throw new InvalidArgumentException(__('delivery_outcome.bulk.reason_required')),
                    responsibility: $responsibility,
                    remarks: $remarks,
                );
            }

            // Kept nothing and paid the whole delivery charge, or paid what was entered.
            if ($partialKind === 'none' && $money === null) {
                throw new InvalidArgumentException(__('delivery_outcome.bulk.amount_required'));
            }

            return new DeliveryOutcomeSubmission(
                outcome: DeliveryOutcome::FailedDelivery,
                deliveryChargeCollected: $order->isCashOnDelivery() ? ($partialKind === 'paid_delivery' ? $order->delivery : $money) : null,
                returnStatus: ReturnProgress::Pending,
                responsibility: $responsibility,
                remarks: $remarks,
            );
        }

        // Nothing per order: a delivered COD order collected its full amount, and
        // a failed one nothing from the customer — the settlement's own defaults.
        return new DeliveryOutcomeSubmission(
            outcome: $outcome,
            returnStatus: $outcome === DeliveryOutcome::FailedDelivery ? ($returnStatus ?? ReturnProgress::Pending) : null,
            responsibility: $outcome->isUndelivered() ? $responsibility : null,
            remarks: $remarks,
        );
    }
}
