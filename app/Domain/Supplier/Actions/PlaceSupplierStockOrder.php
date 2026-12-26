<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableChangeSource;
use App\Domain\Supplier\Enums\PayableEarningRule;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Enums\SupplyMode;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierOfferPriceChange;
use App\Domain\Supplier\Models\SupplierOfferStock;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Domain\Supplier\SupplierStockLedger;
use App\Models\User;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Banij orders stock from a vendor for its own warehouse, with no customer
 * order behind it (D131, release 3).
 *
 * It is a vendor order like any other: the vendor accepts or rejects it,
 * prepares it, makes it ready and hands it over; Banij collects it and checks
 * it, the approved units go into the warehouse named here, and the vendor is
 * paid for them at once ({@see PaySupplierForApprovedGoods}). A ready-stock
 * offer's units are held for it from the moment it is placed, so the vendor
 * cannot sell them twice.
 *
 * Needs `supplier_stock.edit` (ordering stock) and `supplier_pricing.view`
 * (the vendor's rate is shown and owed).
 */
class PlaceSupplierStockOrder
{
    public function __construct(
        protected SupplierStockLedger $ledger,
        protected NotifySupplierOfOrder $notify,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function handle(SupplierOffer $offer, Warehouse $warehouse, int $quantity, User $actor, ?string $pickupInstructions = null): SupplierFulfilmentCommitment
    {
        if (! $actor->can(PermissionCatalogue::name(PermissionModule::SupplierStock, PermissionAction::Edit))
            || ! $actor->can(PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::View))) {
            throw new AuthorizationException('Ordering stock from a vendor needs supplier_stock.edit and supplier_pricing.view.');
        }

        if ($quantity < 1) {
            throw new InvalidArgumentException(__('supplier.admin.stock_orders.refused.quantity'));
        }

        if (! $warehouse->is_active) {
            throw new InvalidArgumentException(__('supplier.admin.stock_orders.refused.warehouse'));
        }

        return $this->database->transaction(function () use ($offer, $warehouse, $quantity, $actor, $pickupInstructions) {
            /** @var SupplierOffer $locked */
            $locked = SupplierOffer::query()->lockForUpdate()->with('supplier')->findOrFail($offer->id);

            if (! $locked->isActive() || ! $locked->is_available || ! $locked->supplier->isOperational()) {
                throw new InvalidArgumentException(__('supplier.admin.stock_orders.refused.offer'));
            }

            // Staff stopped this vendor supplying new orders (D137).
            if (app(FeatureRestrictions::class)->restricts($locked->supplier, RestrictedFeature::ProductSupply)) {
                throw new InvalidArgumentException((string) __('restriction.supply_restricted'));
            }

            /** @var SupplierOfferPriceChange|null $price */
            $price = $locked->priceHistory()->where('effective_from', '<=', now())->latest('effective_from')->latest('id')->first();

            if ($price === null) {
                throw new InvalidArgumentException(__('supplier.admin.stock_orders.refused.rate'));
            }

            $stock = null;

            if ($locked->supply_mode === SupplyMode::ReadyStock) {
                /** @var SupplierOfferStock|null $stock */
                $stock = SupplierOfferStock::query()->lockForUpdate()->where('supplier_offer_id', $locked->id)->first();

                if ($stock === null || $stock->quantity < $quantity) {
                    throw new InvalidArgumentException(__('supplier.admin.stock_orders.refused.stock', ['count' => (int) $stock?->quantity]));
                }
            }

            $text = trim((string) $pickupInstructions);

            $commitment = SupplierFulfilmentCommitment::create([
                'order_item_id' => null,
                'warehouse_id' => $warehouse->id,
                'requested_by' => $actor->id,
                'supplier_offer_id' => $locked->id,
                'quantity' => $quantity,
                'pickup_instructions' => $text === '' ? null : $text,
                'due_at' => $this->dueAt($locked),
                'confirmation_due_at' => CarbonImmutable::now()->addHours((int) config('supplier.fulfilment_confirmation_deadline_hours', 48)),
            ]);

            $commitment->recordStatusChange(
                null,
                FulfilmentCommitmentStatus::AwaitingConfirmation,
                new StatusChange(actorId: $actor->id, reason: "Banij ordered {$quantity} for {$warehouse->name}; waiting for the vendor to accept."),
                ['source' => SupplierStatusChangeSource::Staff],
            );

            if ($stock !== null) {
                $this->ledger->move(
                    $stock,
                    StockBucket::Available,
                    StockBucket::Reserved,
                    $quantity,
                    'stock_order_held',
                    idempotencyKey: 'stock-order-held:'.$commitment->public_id,
                    reason: 'Held for Banij\'s stock order '.$commitment->reference,
                );
            }

            $payable = SupplierPayable::create([
                'supplier_id' => $locked->supplier_id,
                'order_id' => null,
                'order_item_id' => null,
                'supplier_fulfilment_commitment_id' => $commitment->id,
                'supplier_offer_id' => $locked->id,
                'supplier_offer_price_change_id' => $price->id,
                'quantity' => $quantity,
                'supplier_rate' => $price->supplier_rate,
                'gross_amount' => $price->supplier_rate->multipliedBy($quantity),
                'currency_code' => $price->supplier_rate->currency->value,
                'status' => PayableStatus::Pending->value,
                'triggering_event' => 'stock_order',
                'earning_rule' => PayableEarningRule::GoodsApproval->value,
                'idempotency_key' => 'supplier-payable:stock-order:'.$commitment->public_id,
            ]);

            $payable->recordStatusChange(
                null,
                PayableStatus::Pending,
                new StatusChange(actorId: $actor->id, reason: 'Banij ordered stock from this vendor.'),
                ['source' => PayableChangeSource::Staff],
            );

            $this->audit->handle(new AuditEntry(
                action: 'supplier_stock_order.placed',
                actorId: $actor->id,
                auditableType: SupplierFulfilmentCommitment::class,
                auditableId: $commitment->id,
                after: [
                    'offer' => $locked->public_id,
                    'quantity' => $quantity,
                    'warehouse' => $warehouse->code,
                    'supplier_rate' => $price->supplier_rate->toDecimal(),
                    'payable' => $payable->reference,
                ],
                accountId: $locked->supplier_id,
                module: PermissionModule::SupplierStock->value,
            ));

            $this->notify->handle($payable);

            return $commitment;
        });
    }

    protected function dueAt(SupplierOffer $offer): ?CarbonImmutable
    {
        if ($offer->expected_availability_at !== null) {
            return $offer->expected_availability_at;
        }

        return $offer->lead_time_days !== null ? CarbonImmutable::now()->addDays($offer->lead_time_days) : null;
    }
}
