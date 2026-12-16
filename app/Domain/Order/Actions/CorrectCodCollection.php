<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Enums\DeliveryChargeKind;
use App\Domain\Order\Enums\DeliveryChargeStatus;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Queries\DeliveryOutcomeSettlement;
use App\Models\User;
use App\Support\Money\Money;
use InvalidArgumentException;

/**
 * The cash actually collected on a delivered Storefront COD order, corrected
 * by staff from the order page's "COD collected" box.
 *
 * It is not a second record of the money. The correction is saved as the
 * order's next delivery outcome, through {@see RecordDeliveryOutcome}, keeping
 * everything else the current outcome says (delivered or partly, the units
 * kept, the delivery charge collected). The owner's rules then work it out:
 * Banij's charges first, the rest is the Partner's profit, a shortfall is the
 * Partner's to cover, and the profit is credited when its hold ends.
 *
 * It may be corrected until the profit is credited, or until a shortfall has
 * been charged to the Partner; after that the money has moved and it is locked.
 */
class CorrectCodCollection
{
    public function __construct(
        protected RecordDeliveryOutcome $record,
        protected DeliveryOutcomeSettlement $settlement,
    ) {}

    /**
     * Why the collection cannot be corrected now, in words; null when it can.
     */
    public function refusal(Order $order): ?string
    {
        if (! $order->isCashOnDelivery() || $order->cancelled_at !== null) {
            return __('storefront_profit.cod.refused.not_cod');
        }

        if (! in_array($order->delivery_status, [OrderDeliveryStatus::Delivered, OrderDeliveryStatus::PartiallyDelivered], true)) {
            return __('storefront_profit.cod.refused.not_delivered');
        }

        // Recorded together with what the customer kept (D74), never before it.
        if (OrderDeliveryOutcome::awaitsCount($order)) {
            return __('storefront_profit.cod.refused.kept_not_recorded');
        }

        if (OrderDeliveryOutcome::currentFor($order)?->nothingKept() === true) {
            return __('storefront_profit.cod.refused.nothing_kept');
        }

        $profit = PartnerStorefrontProfit::query()->where('order_id', $order->id)->first();

        if ($profit !== null && ! $profit->status->isUnsettled()) {
            return __('storefront_profit.cod.refused.credited');
        }

        // Once a loss is charged its figures stand, whatever case is open on the order since.
        if ($this->shortfallCharged($order) || PartnerPayable::query()->where('order_id', $order->id)->exists()) {
            return __('storefront_profit.cod.refused.shortfall_charged');
        }

        return null;
    }

    /**
     * What the correction would mean, worked out and written nowhere.
     *
     * @return array<string, mixed>
     */
    public function preview(Order $order, Money $collected, ?string $reason): array
    {
        $this->guard($order);

        return $this->settlement->plan($order, $this->submission($order, $collected, $reason));
    }

    public function handle(User $actor, Order $order, Money $collected, ?string $reason): OrderDeliveryOutcome
    {
        $this->guard($order);

        return $this->record->handle($actor, $order, $this->submission($order, $collected, $reason));
    }

    /**
     * The current outcome again, with only the cash collected and its reason
     * changed. An order delivered without an outcome of its own is Delivered.
     */
    protected function submission(Order $order, Money $collected, ?string $reason): DeliveryOutcomeSubmission
    {
        $current = OrderDeliveryOutcome::currentFor($order);
        $partial = $current?->outcome === DeliveryOutcome::PartiallyDelivered;
        $kept = [];
        $split = [];

        if ($partial) {
            foreach ((array) $current->responsibility_split as $party => $amount) {
                $split[(string) $party] = Money::fromDecimal((string) $amount, $collected->currency);
            }

            $byId = (array) $current->kept_quantities;

            foreach ($order->items()->get(['id', 'public_id']) as $item) {
                /** @var OrderItem $item */
                $kept[$item->public_id] = (int) ($byId[$item->id] ?? 0);
            }
        }

        return new DeliveryOutcomeSubmission(
            outcome: $partial ? DeliveryOutcome::PartiallyDelivered : DeliveryOutcome::Delivered,
            collectedCod: $collected,
            adjustmentReason: $reason,
            deliveryChargeCollected: $current?->delivery_charge_collected,
            productAcceptance: $current?->product_acceptance,
            returnStatus: $partial ? $current->return_status : null,
            responsibility: $partial ? $current->responsibility : null,
            split: $split,
            courierReference: $current?->courier_reference,
            remarks: $current?->remarks,
            evidencePath: $current?->evidence_path,
            keptQuantities: $kept,
        );
    }

    protected function guard(Order $order): void
    {
        if (($refusal = $this->refusal($order)) !== null) {
            throw new InvalidArgumentException($refusal);
        }
    }

    protected function shortfallCharged(Order $order): bool
    {
        return OrderDeliveryCharge::query()
            ->where('order_id', $order->id)
            ->where('kind', DeliveryChargeKind::CodShortfall->value)
            ->where('entry_type', OrderDeliveryCharge::CHARGE)
            ->where('status', '!=', DeliveryChargeStatus::Reversed->value)
            ->exists();
    }
}
