<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Cases\Queries\AdminOrderCases;
use App\Domain\Cases\Queries\CaseLinks;
use App\Domain\Catalog\Policies\CatalogPolicy;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Courier\Actions\EndCourierBooking;
use App\Domain\Courier\Exceptions\CourierHoldsParcel;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Courier\Queries\ParcelBeforeCancelling;
use App\Domain\Courier\Queries\ShipmentLabelPanel;
use App\Domain\Courier\Queries\StoreOrderCourierPanel;
use App\Domain\Order\Actions\AdvanceOrderCourierStatus;
use App\Domain\Order\Actions\AdvanceOrderDeliveryStatus;
use App\Domain\Order\Actions\AdvanceOrderFulfilmentStatus;
use App\Domain\Order\Actions\AdvanceOrderStep;
use App\Domain\Order\Actions\AllocateOrderLineSource;
use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\CancelUnpaidOrderByStaff;
use App\Domain\Order\Actions\CorrectCodCollection;
use App\Domain\Order\Actions\EvaluateOrderProceedsEligibility;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Actions\KeepLegacyPurchaseStored;
use App\Domain\Order\Actions\RecordCodCollection;
use App\Domain\Order\Actions\RecordDeliveryOutcomesInBulk;
use App\Domain\Order\Actions\ReviseOrderDetails;
use App\Domain\Order\Actions\TakeOrderStep;
use App\Domain\Order\Data\AllocationCandidate;
use App\Domain\Order\Data\RevisableOrderState;
use App\Domain\Order\DispatchGate;
use App\Domain\Order\Enums\AdminOrderTab;
use App\Domain\Order\Enums\AllocationSourceType;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderPaymentState;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStepAction;
use App\Domain\Order\Exceptions\AllocationRefused;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderCourierStatusChange;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderDeliveryStatusChange;
use App\Domain\Order\Models\OrderFulfillmentStatusChange;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Order\Models\OrderNote;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Models\OrderStatusChange;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Queries\AdminOrderIndex;
use App\Domain\Order\Queries\AllocationSourceCandidates;
use App\Domain\Order\Queries\CodConfirmationState;
use App\Domain\Order\Queries\OrderAddressPlace;
use App\Domain\Order\Queries\OrderCustomerDetails;
use App\Domain\Order\Queries\OrderDeliveryPanel;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Order\Queries\OrderRevisionEligibility;
use App\Domain\Order\Queries\OrderSteps;
use App\Domain\Order\Queries\RefundBook;
use App\Domain\Order\Queries\StorefrontProductOptions;
use App\Domain\Order\Queries\StorefrontProfitSummary;
use App\Domain\Order\Queries\StoreOrderTimeline;
use App\Domain\Order\Queries\WholesaleChangePanel;
use App\Domain\Order\Queries\WholesaleOrderPayments;
use App\Domain\Order\StuckOrderThresholds;
use App\Domain\Risk\Queries\CustomerSuccessRates;
use App\Domain\Supplier\Actions\AdvanceSupplierFulfilmentCommitment;
use App\Domain\Supplier\Actions\HandOverSupplierGoods;
use App\Domain\Supplier\Actions\RecordSupplierGoodsReceipt;
use App\Domain\Supplier\Actions\ReleaseSupplierCommitment;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\SupplierStatusChangeSource;
use App\Domain\Supplier\Enums\SupplyMode;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierGoodsReceipt;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Tax\Enums\TaxMode;
use App\Http\Controllers\Controller;
use App\Integrations\Courier\CourierManager;
use App\Models\User;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\Localization\InternationalMobile;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use App\Support\Money\Rules\DecimalAmountRule;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use App\Support\StateMachine\TransitionableState;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The platform's review of orders (§18.4, §18.5, P4-12).
 *
 * Reading every order is `order.view`; cancelling one nobody has paid for is
 * `order.edit`. Both are platform permissions the `Gate::before` refuses to a
 * business identity, so owning an order is never a way into this screen — the
 * account follows its own orders on its own page, without the staff notes shown
 * here.
 *
 * Held orders and payments waiting on reconciliation are shown for what they are,
 * with the reason recorded. Resolving them — finding the stock again or refunding —
 * belongs to the fulfilment and refund work that follows; nothing here pretends to.
 */
class OrderController extends Controller
{
    public const PER_PAGE = 25;

    /**
     * The orderings staff may ask the allocation panel for. None is ever
     * applied on their behalf.
     *
     * @var list<string>
     */
    public const CANDIDATE_SORTS = ['cost_asc', 'cost_desc', 'availability_desc', 'lead_time_asc', 'name_asc'];

    public function __construct(
        protected CancelUnpaidOrderByStaff $cancel,
        protected CodConfirmationState $confirmations,
        protected AllocationSourceCandidates $candidates,
        protected AllocateOrderLineSource $allocate,
        protected AdvanceSupplierFulfilmentCommitment $advanceCommitment,
        protected ReleaseSupplierCommitment $releaseCommitment,
        protected HandOverSupplierGoods $handover,
        protected AdvanceOrderFulfilmentStatus $advanceFulfilment,
        protected AdvanceOrderDeliveryStatus $advanceDelivery,
        protected AdvanceOrderCourierStatus $advanceCourier,
        protected DispatchGate $dispatchGate,
        protected CourierManager $courier,
        protected CaseLinks $caseLinks,
        protected StoreOrderTimeline $storeTimeline,
        protected StoreOrderCourierPanel $storeCourier,
        protected OrderRevisionEligibility $revisionEligibility,
    ) {}

    public function index(Request $request, AdminOrderIndex $index, CustomerSuccessRates $successRates, StuckOrderThresholds $stuck): Response|RedirectResponse
    {
        // Each list has its own address (D68); the older ?section= moves there.
        if ($request->route('section') === null && is_string($section = $request->query('section'))) {
            $route = ['store' => 'admin.orders.storefront', 'wholesale' => 'admin.orders.wholesale'][$section] ?? 'admin.orders.index';

            return redirect()->route($route, $request->except('section'), 301);
        }

        $actor = $this->actor($request);

        Gate::forUser($actor)->authorize('viewAny', Order::class);

        $filters = AdminOrderIndex::filters($request);

        $orders = $index->paginate($filters, self::PER_PAGE);
        // The couriers' last word on each customer, read once for the page (D47).
        $rates = $successRates->for($orders->getCollection());

        $orders = $orders
            ->through(function (Order $order) use ($rates, $stuck): array {
                $shipment = $order->shipments->last();

                return [
                    'id' => $order->public_id,
                    'reference' => $order->reference,
                    'account' => $order->businessAccount->name,
                    'source' => $order->source->value,
                    // Which shop took it, for an order that came through one (§18.5).
                    'website' => $order->website?->name,
                    'storefront_reference' => $order->storefront_order_reference,
                    // Who it is for, so staff can find an order by its customer.
                    'customer' => OrderCustomerDetails::of($order)['name'],
                    'customer_phone' => OrderCustomerDetails::of($order)['phone'],
                    'status' => $order->status->value,
                    'status_tone' => $order->status->tone(),
                    // The one status everybody sees (D50).
                    'stage' => $order->stage->value,
                    'stage_tone' => $order->stage->tone(),
                    // Days standing in its stage, once that is past the stage's limit (D58).
                    'stuck_days' => $stuck->stuckFor($order),
                    'needs_attention' => $order->status === OrderStatus::OnHold
                        || ($order->payment?->status->needsReconciliation() ?? false),
                    'payment' => OrderPaymentState::withProfit($order)?->value,
                    'payment_method' => $this->paymentMethod($order),
                    // The latest parcel's courier and tracking number, when one was raised.
                    'courier' => $shipment?->courierProvider->name,
                    'courier_logo' => $shipment?->courierProvider->code->logoPath(),
                    'tracking' => $shipment?->tracking_number,
                    'district' => is_array($order->shipping_address) ? ($order->shipping_address['district'] ?? null) : null,
                    // Delivered parcels in a hundred; null until the couriers were asked.
                    'success_rate' => $rates[$order->id] ?? null,
                    // Booked with a courier: the only time a shipping label can be printed.
                    'parcel_booked' => OrderBulkController::isBooked($order),
                    // The one step it can take next, for the bulk "Move to next step".
                    'next_step' => ($next = TakeOrderStep::nextFor($order)) === null ? null : ['key' => $next->value, 'label' => $next->label()],
                    'total' => $order->total->jsonSerialize(),
                    'placed_at' => $order->placed_at->toIso8601String(),
                ];
            });

        return Inertia::render('admin/orders/index', [
            'orders' => $orders,
            'filters' => $filters,
            // How many orders each tab would show under the other filters.
            'counts' => $index->counts($filters),
            // Store orders and wholesale orders, each its own section of the list.
            'section_counts' => $index->sectionCounts($filters),
            // One tab per stage (D50): the steps in order, then the exceptions.
            'tabs' => array_map(fn (AdminOrderTab $tab) => [
                'value' => $tab->value,
                'kind' => $tab->stage() === null ? 'all' : ($tab->stage()->isStep() ? 'step' : 'exception'),
            ], AdminOrderTab::cases()),
            'statuses' => array_map(fn (OrderStatus $status) => $status->value, OrderStatus::cases()),
            'sources' => array_map(fn (OrderSource $source) => $source->value, OrderSource::cases()),
            'payment_states' => array_map(fn (OrderPaymentState $state) => $state->value, OrderPaymentState::cases()),
            'payment_methods' => AdminOrderIndex::METHODS,
            'printing_options' => AdminOrderIndex::PRINTING,
            // One delivery outcome for many orders at once (D60).
            'bulk_delivery' => [
                'outcomes' => array_map(fn (DeliveryOutcome $outcome) => $outcome->value, RecordDeliveryOutcomesInBulk::OUTCOMES),
                'responsibilities' => array_map(fn (ChargeResponsibility $party) => $party->value, OrderBulkController::bulkResponsibilities()),
                'undelivered' => array_values(array_map(fn (DeliveryOutcome $outcome) => $outcome->value, array_filter(RecordDeliveryOutcomesInBulk::OUTCOMES, fn (DeliveryOutcome $outcome) => $outcome->isUndelivered()))),
            ],
            'can_bulk' => [
                'step' => $actor->can(PermissionCatalogue::name(PermissionModule::Order, PermissionAction::Edit)),
                'labels' => Gate::forUser($actor)->allows('viewAny', Shipment::class),
                // Booking the courier for orders left in Processing or Packed unbooked.
                'book' => Gate::forUser($actor)->allows('manageShipments', Shipment::class),
            ],
            'areas' => array_map(fn (DeliveryArea $area) => ['value' => $area->value, 'label' => $area->label()], DeliveryArea::cases()),
            ...$index->options(app()->getLocale()),
        ]);
    }

    /**
     * An order's quick view: everything the list's side drawer shows, as JSON,
     * so the list stays where it is while one order is looked at (and acted on
     * through the same panels its own page uses).
     */
    public function quickView(Request $request, string $order): JsonResponse
    {
        $actor = $this->actor($request);

        Gate::forUser($actor)->authorize('viewAny', Order::class);

        $record = $this->order($order);
        $record->load([
            'businessAccount:id,name',
            'items.product:id,public_id,deleted_at',
            'items.product.media',
            'items.activeAllocations.warehouse', 'items.activeAllocations.supplier', 'items.activeAllocations.offer',
            'items.activeAllocations.fulfilmentCommitment.statusHistory.changedBy:id,name',
            'items.activeAllocations.payable',
            'payment.invoice',
            'website:id,public_id,name',
            'statusHistory.changedBy:id,name',
            'shipments.courierProvider:id,code,name',
            'notes.author:id,name',
        ]);

        $payment = $record->payment;
        $canManageShipments = Gate::forUser($actor)->allows('manageShipments', Shipment::class);
        $mediaStore = app(ProductMediaStore::class);
        // The same sources, redacted the same way, as the order's own page (D25).
        $allocation = [
            'can' => $actor->can('transition', $record),
            'supplier_pricing' => $actor->can(PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::View)),
            'catalog_pricing' => $actor->can(PermissionCatalogue::name(PermissionModule::Catalog, PermissionAction::View)),
            'commitments' => Gate::forUser($actor)->allows('manageFulfilmentCommitment', $record),
        ];

        return response()->json([
            'order' => [
                'id' => $record->public_id,
                'reference' => $record->reference,
                'source' => $record->source->value,
                'status' => $record->status->value,
                'status_tone' => $record->status->tone(),
                // The one status everybody sees (D50).
                'stage' => $record->stage->value,
                'stage_tone' => $record->stage->tone(),
                'account' => $record->businessAccount->name,
                'website' => $record->website?->name,
                'storefront_reference' => $record->storefront_order_reference,
                'placed_at' => $record->placed_at->toIso8601String(),
                'hold_reason' => $record->hold_reason,
                'cancellation_reason' => $record->cancellation_reason,
                'customer_note' => $record->customer_note,
                'customer_details' => OrderCustomerDetails::of($record),
                'totals' => [
                    'subtotal' => $record->subtotal->jsonSerialize(),
                    'discount' => $record->discount->isPositive() ? $record->discount->jsonSerialize() : null,
                    'delivery' => $record->delivery->jsonSerialize(),
                    'delivery_area' => $record->delivery_area?->label(),
                    'tax' => $record->tax->isPositive() ? $record->tax->jsonSerialize() : null,
                    'cod_fee' => $record->cod_fee->isPositive() ? $record->cod_fee->jsonSerialize() : null,
                    'extra_charge' => $record->extra_charge?->isPositive() === true ? ['amount' => $record->extra_charge->jsonSerialize(), 'label' => $record->extra_charge_label] : null,
                    'total' => $record->total->jsonSerialize(),
                ],
                'lines' => $record->items->map(function (OrderItem $item) use ($mediaStore, $allocation): array {
                    $image = $item->product?->media->first();
                    $allocated = (int) $item->activeAllocations->sum('quantity');

                    return [
                        'id' => $item->public_id,
                        'name' => $item->product_name,
                        'sku' => $item->sku,
                        'variant' => $item->variant_label,
                        'quantity' => $item->quantity,
                        'unit_price' => $item->unit_price->jsonSerialize(),
                        'total' => $item->line_total->jsonSerialize(),
                        'image_url' => $image === null ? null : $mediaStore->url($image->path, $image->disk),
                        'allocations' => $item->activeAllocations->map(
                            fn (OrderItemAllocation $held) => $this->allocationSummary($held, $allocation['supplier_pricing'], $allocation['catalog_pricing'], $allocation['commitments']),
                        )->values()->all(),
                        'remaining_quantity' => max(0, $item->quantity - $allocated),
                        'can_allocate' => $allocation['can'],
                    ];
                })->values()->all(),
                'payment' => $payment === null ? null : [
                    'reference' => $payment->reference,
                    'status' => $this->shownPaymentStatus($record),
                    'method' => $this->paymentMethod($record),
                    'gateway' => $payment->gateway,
                    'completed_at' => $payment->completed_at?->toIso8601String(),
                ],
                'invoice' => $payment?->invoice === null ? null : ['number' => $payment->invoice->number],
                'shipments' => $canManageShipments
                    ? $record->shipments->map(fn (Shipment $shipment) => [
                        'id' => $shipment->public_id,
                        'reference' => $shipment->reference,
                        'provider' => $shipment->courierProvider->name,
                        'provider_logo' => $shipment->courierProvider->code->logoPath(),
                        'status' => $shipment->status->value,
                        'status_label' => $shipment->status->label(),
                        'status_tone' => $shipment->status->tone(),
                        'tracking_number' => $shipment->tracking_number,
                        'consignment_id' => $shipment->external_id,
                        'label' => app(ShipmentLabelPanel::class)->forStaff($shipment->setRelation('order', $record), $actor),
                    ])->values()->all()
                    : [],
                'history' => $record->statusHistory->map(fn (OrderStatusChange $change) => [
                    'previous_status' => $change->previous_status?->value,
                    'new_status' => $change->new_status->value,
                    'at' => $change->changed_at->toIso8601String(),
                    'source' => $change->source->value,
                    'actor' => $change->changedBy?->name,
                    'reason' => $change->reason,
                    'internal_note' => $change->internal_note,
                ])->values()->all(),
                'notes' => $record->notes->map(fn (OrderNote $note) => [
                    'id' => $note->public_id,
                    'body' => $note->body,
                    'author' => $note->author->name,
                    'at' => $note->created_at->toIso8601String(),
                ])->values()->all(),
            ],
            'can' => [
                'manage_shipments' => $canManageShipments,
                // Printing the parcel's label, beside its invoice.
                'print_labels' => Gate::forUser($actor)->allows('viewAny', Shipment::class),
                'add_note' => Gate::forUser($actor)->allows('transition', $record),
            ],
            // Hold, release, cancel and take a cancellation back, each back to the step it was at (D50).
            'order_actions' => $this->orderActions($record, $actor),
            'cancel_parcel' => app(ParcelBeforeCancelling::class)->for($record),
            'urls' => [
                'show' => route('admin.orders.show', $record->public_id),
                'notes' => route('admin.orders.notes.store', $record->public_id),
                // The fraud check (D47) answers for a customer's shop order only.
                'customer_history' => $record->source === OrderSource::Website
                    ? route('admin.orders.customer-history.show', $record->public_id)
                    : null,
            ],
            // The same step panel the order's own page shows (D34, D48).
            'store_order' => $record->source === OrderSource::Website ? $this->storeOrderSteps($record, $actor) : null,
            'order_steps' => $record->source === OrderSource::Website ? null : $this->orderSteps($record, $actor),
            // The same revision editor, so a correction goes through D38 here too.
            'revision' => $this->revisionPanel($record, $actor),
        ]);
    }

    /**
     * How an order is paid for: by its Partner's own gateway (D36), cash on
     * delivery, or online through Banij — null when it has no payment.
     */
    protected function paymentMethod(Order $order): ?string
    {
        return match (true) {
            $order->payment === null => null,
            $order->payment->isPartnerOwned() => 'partner_gateway',
            $order->isCashOnDelivery() => 'cod',
            default => 'online',
        };
    }

    public function show(Request $request, string $order): Response
    {
        $actor = $this->actor($request);

        Gate::forUser($actor)->authorize('viewAny', Order::class);

        $record = $this->order($order);
        $record->load([
            'businessAccount:id,name', 'placedBy:id,name', 'items.stockReservation',
            'items.activeAllocations.warehouse', 'items.activeAllocations.supplier', 'items.activeAllocations.offer',
            'items.activeAllocations.fulfilmentCommitment.statusHistory.changedBy:id,name',
            'items.activeAllocations.payable',
            'items.proceedsSettlement', 'items.product:id,public_id,deleted_at',
            'payment.invoice', 'statusHistory.changedBy:id,name', 'website:id,public_id,name,subdomain',
            'websiteCustomer:id,public_id,mobile,is_guest',
            'fulfillmentStatusHistory.changedBy:id,name',
            'deliveryStatusHistory.changedBy:id,name',
            'courierStatusHistory.changedBy:id,name',
            'shipments.courierProvider:id,code,name',
        ]);

        $payment = $record->payment;
        $canAllocate = $actor->can('transition', $record);
        $canViewSupplierPricing = $actor->can(PermissionCatalogue::name(PermissionModule::SupplierPricing, PermissionAction::View));
        $canViewCatalogPricing = $actor->can(PermissionCatalogue::name(PermissionModule::Catalog, PermissionAction::View));
        $canManageFulfilmentCommitment = Gate::forUser($actor)->allows('manageFulfilmentCommitment', $record);
        $canOverrideFulfilmentState = Gate::forUser($actor)->allows('overrideFulfilmentState', $record);
        $canManageShipments = Gate::forUser($actor)->allows('manageShipments', Shipment::class);
        $canRecordCodCollection = Gate::forUser($actor)->allows('recordCodCollection', $record);
        $canOpenProducts = CatalogPolicy::canViewAny($actor);
        $lineImages = app(StorefrontProductOptions::class)->lineImages($record->items);
        // What cancelling a paid wholesale order gives back; null when it is not that.
        $refundOnCancel = CancelPaidWholesaleOrder::cancellableByStaff($record)
            ? app(WholesaleOrderPayments::class)->money($record)->held()
            : null;

        return Inertia::render('admin/orders/show', [
            'order' => [
                'id' => $record->public_id,
                'reference' => $record->reference,
                'source' => $record->source->value,
                'status' => $record->status->value,
                'status_tone' => $record->status->tone(),
                // The one status everybody sees (D50).
                'stage' => $record->stage->value,
                'stage_tone' => $record->stage->tone(),
                'account_type' => $record->account_type->value,
                // The Partner's Storefront profit on this order, and whether
                // staff may confirm its cash on delivery (once, for the order).
                'storefront_profit' => $record->source === OrderSource::Website ? [
                    'summary' => app(StorefrontProfitSummary::class)->forOrder($record, forStaff: true),
                    'id' => PartnerStorefrontProfit::query()->where('order_id', $record->id)->value('public_id'),
                    // The cash collected on delivery: read-only, with an Edit that
                    // stays open until the profit is credited (D55).
                    'cod' => $record->isCashOnDelivery() ? $this->codCollection($record, $canRecordCodCollection) : null,
                    'total' => $record->total->jsonSerialize(),
                ] : null,
                'lifecycle' => [
                    'fulfillment' => $this->lifecycleSummary(
                        $record->fulfillment_status,
                        $record->fulfillmentStatusHistory,
                        $canAllocate,
                    ),
                    // Delivery and courier cannot start before the goods are
                    // packed: the moves that would are left off, and why said.
                    'delivery' => $this->lifecycleSummary(
                        $record->delivery_status,
                        $record->deliveryStatusHistory,
                        $canAllocate,
                        fn (OrderDeliveryStatus $to) => $this->dispatchGate->blocksDelivery($record, $to),
                        $this->dispatchGate->refusal($record),
                    ),
                    'courier' => $this->lifecycleSummary(
                        $record->courier_status,
                        $record->courierStatusHistory,
                        $canAllocate,
                        fn (OrderCourierStatus $to) => $this->dispatchGate->blocksCourier($record, $to),
                        $this->dispatchGate->refusal($record),
                    ),
                ],
                'account' => $record->businessAccount->name,
                'placed_by' => $record->placedBy?->name,
                /*
                 * The shop it came through, and the customer as that shop's
                 * own record knows them (§18.5). The snapshot below is what
                 * the order says; this is who to look up.
                 */
                'website' => $record->website === null ? null : [
                    'id' => $record->website->public_id,
                    'name' => $record->website->name,
                ],
                'storefront_reference' => $record->storefront_order_reference,
                'website_customer' => $record->websiteCustomer === null ? null : [
                    'id' => $record->websiteCustomer->public_id,
                    'mobile' => $record->websiteCustomer->mobile,
                    'is_guest' => $record->websiteCustomer->is_guest,
                ],
                'placed_at' => $record->placed_at->toIso8601String(),
                'paid_at' => $record->paid_at?->toIso8601String(),
                'cancelled_at' => $record->cancelled_at?->toIso8601String(),
                'cancellation_reason' => $record->cancellation_reason,
                'held_at' => $record->held_at?->toIso8601String(),
                'hold_reason' => $record->hold_reason,
                // Whether Banij's share of a Partner-gateway order has been collected (D36); null for every other order.
                'partner_collection' => $record->receivableCollection?->state()->toArray(),
                'customer' => $record->customer,
                // The customer and address in one reading, for the Customer card.
                'customer_details' => OrderCustomerDetails::of($record),
                'addresses' => [
                    'billing' => $record->billing_address,
                    'shipping' => $record->shipping_address,
                ],
                'customer_note' => $record->customer_note,
                'intended_resale_channel' => $record->intended_resale_channel?->value,
                'coupon_code' => $record->coupon_code,
                // The whole breakdown, so staff see what the total is made of.
                // Delivery is always sent, even at zero, so an order priced
                // with no delivery charge says so; the optional lines are null
                // when there is nothing on them.
                'totals' => [
                    'subtotal' => $record->subtotal->jsonSerialize(),
                    'discount' => $record->discount->isPositive() ? $record->discount->jsonSerialize() : null,
                    'delivery' => $record->delivery->jsonSerialize(),
                    'delivery_free' => $record->hasFreeDelivery(),
                    // The area the frozen charge was priced for (D37); null on
                    // a wholesale order or one placed before the snapshot.
                    'delivery_area' => $record->delivery_area?->label(),
                    'tax' => $record->tax->isPositive() ? $record->tax->jsonSerialize() : null,
                    'tax_included' => $record->tax_included->jsonSerialize(),
                    'cod_fee' => $record->cod_fee->isPositive() ? $record->cod_fee->jsonSerialize() : null,
                    'extra_charge' => $record->extra_charge?->isPositive() === true ? ['amount' => $record->extra_charge->jsonSerialize(), 'label' => $record->extra_charge_label] : null,
                    'total' => $record->total->jsonSerialize(),
                ],
                'lines' => $record->items->map(fn (OrderItem $item) => [
                    'id' => $item->public_id,
                    'name' => $item->product_name,
                    // The product's (or its variation's) photo; null without one.
                    'image' => $lineImages[(string) $item->public_id] ?? null,
                    // The catalogue product, for staff who may open it; null when
                    // they may not, or the product has since been deleted.
                    'product_url' => $canOpenProducts && $item->product !== null && ! $item->product->trashed()
                        ? route('admin.catalog.products.edit', $item->product->public_id)
                        : null,
                    'sku' => $item->sku,
                    'variant' => $item->variant_label,
                    // A website order's line: from the Partner's own stock or Banij's (2026-12-14).
                    // and on "Send my stock to me" (2026-12-15).
                    'stock_source' => $record->source === OrderSource::Website || $record->shipsPartnerStock() ? OrderLineReservation::source($item) : null,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price->jsonSerialize(),
                    'discount' => $item->discount->jsonSerialize(),
                    'tax' => $item->tax->jsonSerialize(),
                    'total' => $item->line_total->jsonSerialize(),
                    'resale_amount' => $item->resale_amount?->jsonSerialize(),
                    // Whether this line's product cost waits on its proceeds,
                    // whatever the account's type.
                    'defers_product_cost' => $item->defersProductCost(),
                    /*
                     * A Non-Conditional line's reseller-earning settlement
                     * (D-new) — two independent facts, `Delivered` and the
                     * COD cash actually collected, neither of which alone
                     * credits anything. Null until `Delivered` is reached
                     * once.
                     */
                    'proceeds' => $item->proceedsSettlement === null ? null : [
                        'resale_amount' => $item->proceedsSettlement->resale_amount->jsonSerialize(),
                        'recovered_amount' => $item->proceedsSettlement->recovered_amount->jsonSerialize(),
                        'delivered_at' => $item->proceedsSettlement->delivered_at?->toIso8601String(),
                        'cod_collected_at' => $item->proceedsSettlement->cod_collected_at?->toIso8601String(),
                        'cod_amount_collected' => $item->proceedsSettlement->cod_amount_collected?->jsonSerialize(),
                        'eligible_at' => $item->proceedsSettlement->eligible_at?->toIso8601String(),
                        'reseller_earning' => $item->proceedsSettlement->reseller_earning?->jsonSerialize(),
                        'flagged_for_review' => $item->proceedsSettlement->flagged_for_review,
                    ],
                    // Only cash on delivery has cash to confirm: an order paid
                    // online is collected by its verified payment.
                    // A line whose product cost waits on its proceeds, whatever
                    // the account's type (a Conditional account's central-stock
                    // line now defers it too).
                    'can_record_cod_collection' => $canRecordCodCollection
                        && ($record->isNonConditional() || $item->defersProductCost())
                        && ! $record->isCollectedByPayment()
                        && $item->proceedsSettlement?->cod_collected_at === null,
                    // The hold that stands for the line: in the warehouse staff picked, if they did.
                    'reservation' => ($hold = OrderLineReservation::current($item)) === null ? null : [
                        'reference' => $hold->reference,
                        'status' => $hold->status->value,
                        'expires_at' => $hold->expires_at->toIso8601String(),
                    ],
                    /*
                     * The staff-chosen sources currently holding this line
                     * (AllocateOrderLineSource) — one row, or several when
                     * the line is split across sources (Advanced Order
                     * Management batch, Commit 3) — never spliced into a
                     * Client, Partner or Storefront payload (D25), and
                     * redacted here too, field by field, for staff who lack
                     * the permission each figure answers to: a Supplier's
                     * identity and Rate need supplier_pricing.view, the
                     * platform's own cost and margin need catalog.view.
                     * `order.view` alone (this action's own gate) is never
                     * enough to see any of the four.
                     */
                    'allocations' => $item->activeAllocations->map(
                        fn (OrderItemAllocation $allocation) => $this->allocationSummary($allocation, $canViewSupplierPricing, $canViewCatalogPricing, $canManageFulfilmentCommitment),
                    )->all(),
                    'allocated_quantity' => (int) $item->activeAllocations->sum('quantity'),
                    'remaining_quantity' => max(0, $item->quantity - (int) $item->activeAllocations->sum('quantity')),
                    'can_allocate' => $canAllocate,
                    // A line checkout gave a vendor, followed as any vendor order is (D131).
                    'vendor_commitment' => $item->activeAllocations->isEmpty()
                        ? $this->checkoutCommitmentSummary($item, $canViewSupplierPricing, $canManageFulfilmentCommitment)
                        : null,
                ])->all(),
                'payment' => $payment === null ? null : [
                    'reference' => $payment->reference,
                    'status' => $this->shownPaymentStatus($record),
                    'method' => $record->isCashOnDelivery() ? 'cod' : 'online',
                    'gateway' => $payment->gateway,
                    'gateway_mode' => $payment->gateway_mode,
                    'expires_at' => $payment->expires_at?->toIso8601String(),
                    'completed_at' => $payment->completed_at?->toIso8601String(),
                    'reconciliation_reason' => $payment->reconciliation_reason,
                ],
                'invoice' => $payment?->invoice === null ? null : ['number' => $payment->invoice->number],
                /*
                 * A cash-on-delivery order's confirmation (§6.2, P6-10): where
                 * it stands, until when, whether a code is outstanding and how
                 * many wrong guesses have been used — which is what answers
                 * "the customer says their code does not work". The code
                 * itself is held hashed and is readable by nobody.
                 */
                'confirmation' => $this->confirmations->for($record, forStaff: true),
                'history' => $record->statusHistory->map(fn (OrderStatusChange $change) => [
                    'previous_status' => $change->previous_status?->value,
                    'new_status' => $change->new_status->value,
                    'at' => $change->changed_at->toIso8601String(),
                    'source' => $change->source->value,
                    'actor' => $change->changedBy?->name,
                    'reason' => $change->reason,
                    'internal_note' => $change->internal_note,
                ])->all(),
                /*
                 * Every shipment raised for this order (Advanced Order
                 * Management batch, Commit 5) -- only ever shown to staff who
                 * can manage them, since the figure is "what it costs to
                 * ship" rather than any sensitive Supplier or margin figure,
                 * but there is nothing to act on here without the ability
                 * anyway.
                 */
                'shipments' => $canManageShipments
                    ? $record->shipments->map(fn (Shipment $shipment) => [
                        'id' => $shipment->public_id,
                        'reference' => $shipment->reference,
                        'provider' => $shipment->courierProvider->name,
                        'provider_logo' => $shipment->courierProvider->code->logoPath(),
                        'status' => $shipment->status->value,
                        'status_label' => $shipment->status->label(),
                        'status_tone' => $shipment->status->tone(),
                        'tracking_number' => $shipment->tracking_number,
                        // The parcel's shipping label: state, printing, correction.
                        'label' => app(ShipmentLabelPanel::class)->forStaff($shipment->setRelation('order', $record), $actor),
                    ])->all()
                    : [],
                'courier_providers' => $canManageShipments ? $this->courier->catalogue() : [],
            ],
            'can' => [
                // Waiting for a payment, or for a cash-on-delivery customer to
                // confirm: nobody has paid for either (§18.4, P6-10). Or a paid
                // wholesale order Banij has not started processing: cancelled
                // with the money back in the business's wallet, as when the
                // business cancels it itself.
                // An order on hold is either of the two.
                'cancel' => $actor->can('transition', $record)
                    && ((in_array($record->status, [OrderStatus::PaymentPending, OrderStatus::CustomerVerificationPending, OrderStatus::OnHold], true)
                        && $payment !== null
                        && $payment->status !== PaymentStatus::Pending
                        && ! $payment->status->isSettled())
                        || CancelPaidWholesaleOrder::cancellableByStaff($record)),
                // Cancelling refunds: the dialog says how much goes back to the wallet.
                'cancel_refund' => $refundOnCancel?->isPositive() === true ? $refundOnCancel->jsonSerialize() : null,
                // Paid for, with nothing to give back: cancelling moves no money.
                'cancel_without_refund' => $refundOnCancel !== null && ! $refundOnCancel->isPositive(),
                // First the parcel, then the order: what the courier still has of it.
                'cancel_parcel' => app(ParcelBeforeCancelling::class)->for($record),
                // The courier cancelled the parcel and nobody has ended the order yet.
                'parcel_ended' => $this->onlyItsParcelEnded($record),
                'override_fulfilment_state' => $canOverrideFulfilmentState,
                'manage_shipments' => $canManageShipments,
                'record_cod_collection' => $canRecordCodCollection,
            ],
            // For an Exchange Order: the case that sent it and the Order it replaces goods of.
            'exchange_origin' => $this->caseLinks->exchangeOriginForStaff($actor, $record),
            // The returns and exchanges on this order, each opening on its case page (D35).
            'cases' => app(AdminOrderCases::class)->forOrder($record, $actor),
            // Staff open a return or an exchange on a delivered storefront order (D35, spec §6).
            'open_case_url' => $record->source === OrderSource::Website
                // Reached the customer; whether another case may still be asked for, the form says.
                && in_array($record->stage, [OrderStage::Delivered, OrderStage::PartiallyDelivered, OrderStage::ExchangeRequested, OrderStage::Exchanged, OrderStage::Returned], true)
                && ($actor->can(PermissionCatalogue::name(PermissionModule::ReturnCase, PermissionAction::Create))
                    || $actor->can(PermissionCatalogue::name(PermissionModule::Exchange, PermissionAction::Create)))
                ? route('admin.orders.cases.create', $record->public_id)
                : null,
            // A storefront order's steps (D34) on this same page: no second page to open.
            'store_order' => $record->source === OrderSource::Website ? $this->storeOrderSteps($record, $actor) : null,
            // Every other order goes the same way, one named step at a time (D48).
            'order_steps' => $record->source === OrderSource::Website ? null : $this->orderSteps($record, $actor),
            // Correcting the order through revisions, and every revision so far (D38).
            'revision' => $this->revisionPanel($record, $actor),
            // What the "Update delivery status" button at the top of the page opens
            // with, and an undelivered order's send-again or refund choices (D55,
            // D56), once the order has gone out.
            'waiting_refunds' => app(RefundBook::class)->waitingOn($record, $actor),
            'delivery_settlement' => $record->delivery_status === OrderDeliveryStatus::NotShipped
                ? null
                : app(OrderDeliveryPanel::class)->for($record, $actor),
        ]);
    }

    /**
     * What the Edit order dialog needs — the fields this order actually has,
     * whether this person may change them, why not when the order's state
     * forbids it — and the revision history, newest last (D38).
     *
     * @return array<string, mixed>
     */
    protected function revisionPanel(Order $record, User $actor): array
    {
        $blocker = $this->revisionEligibility->blocker($record);
        $editable = fn (?array $values, array $fields) => $values === null ? null : array_intersect_key(
            $values,
            array_flip(array_values(array_intersect($fields, array_keys($values)))),
        );

        $record->load(['revisions.appliedBy:id,name', 'revisions.lines', 'revisions.adjustments']);

        return [
            'number' => $record->revision_number,
            'blocker' => $blocker,
            'blocker_message' => $blocker === null ? null : __("orders.revision.blocked.{$blocker}"),
            'can' => [
                'edit_customer' => $actor->can('order.edit_customer'),
                'edit_address' => $actor->can('order.edit_address'),
                'revise_items' => $actor->can('order.revise_items'),
                'revise_financials' => $actor->can('order.revise_financials'),
            ],
            'amend' => $this->amendPanel($record),
            'form' => [
                'customer' => $editable($record->customer, ReviseOrderDetails::CUSTOMER_FIELDS),
                'shipping_address' => $editable($record->shipping_address, ReviseOrderDetails::ADDRESS_FIELDS),
                'billing_address' => $editable($record->billing_address, ReviseOrderDetails::ADDRESS_FIELDS),
                'customer_note' => $record->customer_note,
            ],
            // Where each address is, for the District → Area picker the shop's checkout uses.
            'places' => [
                'shipping_address' => $this->placeOf($record->shipping_address),
                'billing_address' => $this->placeOf($record->billing_address),
            ],
            // For the mobile number's country and calling code.
            'dialling_codes' => app(InternationalMobile::class)->options(),
            'history' => $record->revisions->map(fn (OrderRevision $revision) => [
                'id' => $revision->public_id,
                'number' => $revision->revision_number,
                'status_label' => $revision->status->label(),
                'applied_at' => $revision->applied_at?->toIso8601String(),
                'actor' => $revision->appliedBy?->name,
                'reason' => $revision->reason,
                'internal_note' => $revision->internal_note,
                'sections' => $revision->sections,
                'payment_consequence' => $revision->payment_consequence->label(),
                'courier_consequence' => $revision->courier_consequence->label(),
                'total_difference' => $revision->total_difference->jsonSerialize(),
                'changes' => $this->revisionChanges($revision, $record->currency_code),
                'is_current' => $revision->revision_number === $record->revision_number,
                // Who it was made by, each product it touched, and where its money went (D71).
                'made_by' => $revision->made_by,
                'lines' => WholesaleChangePanel::lines($revision),
                'money' => WholesaleChangePanel::money($revision),
            ])->all(),
        ];
    }

    /**
     * The district and area an address was saved with, as the District → Area
     * picker opens on them. An area of the older list opens on its district,
     * and on the area that stands for its upazila. Null without one.
     *
     * @param  array<string, mixed>|null  $address
     * @return array{district: array{id: int, source_id: string, name_en: string, name_bn: string}|null, upazila: array{id: int, source_id: string, name_en: string, name_bn: string}|null, area: array{id: string, name: array{en: string, bn: string}}|null}|null
     */
    protected function placeOf(?array $address): ?array
    {
        return app(OrderAddressPlace::class)->of($address);
    }

    /**
     * What the Order Details editor's Items, Pricing, Payment and Fulfilment
     * tabs start from (D38, amended 2026-11-26). Figures are the server's own;
     * the editor never computes a total.
     *
     * @return array<string, mixed>
     */
    protected function amendPanel(Order $record): array
    {
        $payment = $record->payment;
        $wholesale = $record->source === OrderSource::ErpWholesale;
        // A paid wholesale order's, until it is sent (D71); a storefront order's as before.
        $editableLines = $wholesale
            ? app(AmendWholesaleOrder::class)->moneyBlocker($record) === null
            : $record->source === OrderSource::Website && $record->website_id !== null;

        $items = $record->items()->get();
        $images = app(StorefrontProductOptions::class)->lineImages($items);

        return [
            'reference' => $record->reference,
            'lines_editable' => $editableLines && $payment?->isPartnerOwned() !== true,
            'lines' => $items->map(fn (OrderItem $item) => [
                'id' => $item->public_id,
                'sku' => $item->sku,
                'name' => $item->product_name,
                'variant' => $item->variant_label,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price->toDecimal(),
                'price' => $item->unit_price->jsonSerialize(),
                'line_total' => $item->line_total->jsonSerialize(),
                'image' => $images[(string) $item->public_id] ?? null,
            ])->values()->all(),
            'discount' => $record->discount->toDecimal(),
            'delivery' => $record->delivery->toDecimal(),
            // One additional charge, on a wholesale order only (D71).
            // A paid wholesale order's money moves the moment a change is saved (D71).
            'settles_at_once' => $wholesale,
            'extra_charge' => $wholesale ? ['amount' => $record->extra_charge?->toDecimal() ?? '0.00', 'label' => $record->extra_charge_label] : null,
            'totals' => [
                'subtotal' => $record->subtotal->jsonSerialize(),
                'discount' => $record->discount->jsonSerialize(),
                'delivery' => $record->delivery->jsonSerialize(),
                'tax' => $record->tax->jsonSerialize(),
                'total' => $record->total->jsonSerialize(),
            ],
            'payment' => $payment === null ? null : [
                'status' => __('orders.admin.payment_statuses.'.$this->shownPaymentStatus($record)),
                'method' => match (true) {
                    $payment->isPartnerOwned() => 'partner_gateway',
                    $record->isCashOnDelivery() => 'cod',
                    default => 'online',
                },
                'amount' => $payment->amount->jsonSerialize(),
            ],
            'fulfilment' => [
                'courier' => $record->courier_status->label(),
                'delivery' => $record->delivery_status->label(),
            ],
            // The picker searches the storefront's products as staff type.
            'products_url' => $editableLines ? route('admin.orders.amendment-products', $record->public_id) : null,
        ];
    }

    /**
     * Field by field, what a revision changed: the order's own columns and the
     * customer's note, each before and after. Staff-only, on the page that
     * already shows the customer.
     *
     * @return list<array{field: string, before: string|null, after: string|null}>
     */
    protected function revisionChanges(OrderRevision $revision, string $currency): array
    {
        $before = (array) ($revision->before_snapshot['order'] ?? []);
        $after = (array) ($revision->final_snapshot['order'] ?? []);
        $changes = [];

        foreach (RevisableOrderState::changedColumns($before, $after) as $column) {
            // Record keys only Banij reads; the area and the charge they set
            // are listed in words and money beside them.
            if (in_array($column, ['delivery_district_id', 'delivery_fee_rule_id'], true)) {
                continue;
            }

            $old = $before[$column] ?? null;
            $new = $after[$column] ?? null;

            if (is_array($old) || is_array($new)) {
                foreach (array_unique([...array_keys((array) $old), ...array_keys((array) $new)]) as $key) {
                    $was = ((array) $old)[$key] ?? null;
                    $now = ((array) $new)[$key] ?? null;

                    if ($was !== $now) {
                        $changes[] = ['field' => "{$column}.{$key}", 'before' => is_scalar($was) ? (string) $was : null, 'after' => is_scalar($now) ? (string) $now : null];
                    }
                }

                continue;
            }

            $changes[] = ['field' => $column, 'before' => $this->revisionValue($column, $old, $currency), 'after' => $this->revisionValue($column, $new, $currency)];
        }

        $noteBefore = $revision->before_snapshot['customer_note'] ?? null;
        $noteAfter = $revision->final_snapshot['customer_note'] ?? null;

        if ($noteBefore !== $noteAfter) {
            $changes[] = ['field' => 'customer_note', 'before' => $noteBefore, 'after' => $noteAfter];
        }

        return $changes;
    }

    /**
     * The "COD collected" box on a Storefront COD order: what was collected,
     * who confirmed it (or that delivery is taken as the full total), and
     * whether it may still be corrected, with the reason when not.
     *
     * @return array<string, mixed>
     */
    protected function codCollection(Order $record, bool $mayRecord): array
    {
        $profit = PartnerStorefrontProfit::query()->where('order_id', $record->id)->first();
        $outcome = OrderDeliveryOutcome::currentFor($record);
        $refusal = app(CorrectCodCollection::class)->refusal($record);
        // Partly delivered: nothing is known to be collected until what was kept is
        // recorded (D74), and then it is short only of what the kept units come to.
        $uncounted = OrderDeliveryOutcome::awaitsCount($record);
        $collected = $uncounted ? null : $profit?->collected_amount;
        $short = match (true) {
            $collected === null => null,
            // Nothing was sold: only the delivery was there to be paid for.
            $outcome?->nothingKept() === true => $outcome->original_delivery_charge->minus($collected),
            $outcome?->outcome === DeliveryOutcome::PartiallyDelivered => $outcome->cod_adjustment_amount,
            default => $record->total->minus($collected),
        };

        return [
            'collected' => $collected?->jsonSerialize(),
            'short_by' => $short?->isPositive() === true ? $short->jsonSerialize() : null,
            'confirmed_by' => $profit?->cod_confirmed_by !== null ? User::query()->whereKey($profit->cod_confirmed_by)->value('name') : null,
            'reason' => $outcome?->hasApprovedCodAdjustment() ? $outcome->adjustment_reason : null,
            'can_edit' => $mayRecord && $refusal === null,
            'locked_reason' => $collected !== null || $uncounted ? $refusal : null,
        ];
    }

    /**
     * One recorded value of a revision as a reader sees it: money in the
     * order's currency (৳720.00), the tax mode in words, the rest as stored.
     */
    protected function revisionValue(string $column, mixed $value, string $currency): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (in_array($column, ['subtotal', 'discount', 'delivery', 'delivery_tax', 'tax', 'tax_included', 'cod_fee', 'extra_charge', 'total'], true)) {
            return Money::fromDecimal((string) $value, Currency::from($currency))->format();
        }

        if ($column === 'delivery_tax_mode') {
            return TaxMode::tryFrom((string) $value)?->label() ?? (string) $value;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function orderSteps(Order $record, User $actor): array
    {
        $timeline = app(OrderSteps::class)->for($record);

        return [
            'timeline' => $timeline,
            // A wholesale parcel is booked on the way to Processing, like a storefront
            // order's; null for one kept at Banij Warehouse, or any other kind.
            'courier' => $this->storeCourier->forStaff($record, $actor),
            'urls' => [
                'advance' => route('admin.orders.steps.advance', [$record->public_id, '__action__']),
                'cancel' => '',
            ],
            'can' => [
                'advance' => Gate::forUser($actor)->allows('transition', $record) && $timeline['next_action'] !== null,
                'cancel' => false,
            ],
        ];
    }

    /** Take an order one named step on (D48). */
    public function advanceStep(Request $request, string $order, string $action, AdvanceOrderStep $advance): RedirectResponse
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        Gate::forUser($actor)->authorize('transition', $record);

        $named = OrderStepAction::tryFrom($action) ?? abort(404);
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        try {
            $advance->handle($record, $named, $actor, $validated['note'] ?? null);
        } catch (StoreOrderRefused $refused) {
            throw ValidationException::withMessages(['action' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $named->label()]);

        return back();
    }

    /**
     * A storefront order's step-by-step progress, its one next action, the
     * courier booking, and whether it may still be cancelled -- what the
     * separate Store Order page used to hold.
     *
     * @return array<string, mixed>
     */
    protected function storeOrderSteps(Order $record, User $actor): array
    {
        $timeline = $this->storeTimeline->for($record);
        $mayMove = Gate::forUser($actor)->allows('transition', $record);

        return [
            'timeline' => $timeline,
            'courier' => $this->storeCourier->forStaff($record, $actor),
            'urls' => [
                'advance' => route('admin.store-orders.advance', [$record->public_id, '__action__']),
                'cancel' => route('admin.store-orders.cancel', $record->public_id),
            ],
            'can' => [
                'advance' => $mayMove && $timeline['next_action'] !== null,
                'cancel' => $mayMove && ! $timeline['cancelled'] && StoreOrderController::cancellable($record),
            ],
        ];
    }

    /**
     * Staff confirm the cash actually collected for a Non-Conditional line's
     * COD delivery (D-new) — the authoritative event
     * {@see EvaluateOrderProceedsEligibility} waits on, alongside `Delivered`,
     * before a reseller's earning on that line becomes real.
     */
    public function recordCodCollection(Request $request, string $order, string $item, RecordCodCollection $record): RedirectResponse
    {
        $actor = $this->actor($request);
        $orderRecord = $this->order($order);

        Gate::forUser($actor)->authorize('recordCodCollection', $orderRecord);

        $line = $this->line($orderRecord, $item);

        $validated = $request->validate([
            'amount_collected' => ['required', new DecimalAmountRule],
        ]);

        try {
            $record->handle($actor, $line, DecimalAmount::parse($validated['amount_collected'], $line->unit_price->currency));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['amount_collected' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.admin.cod_collection_recorded')]);

        return back();
    }

    /**
     * What staff may do to the order from the sidebar right now, and where each
     * one goes. Each action still checks everything again on the server.
     *
     * @return array{hold: string|null, release: string|null, keep: string|null, cancel: string|null, reinstate: string|null}
     */
    protected function orderActions(Order $order, User $actor): array
    {
        if (! Gate::forUser($actor)->allows('transition', $order)) {
            return ['hold' => null, 'release' => null, 'keep' => null, 'cancel' => null, 'reinstate' => null];
        }

        $storefront = $order->source === OrderSource::Website;
        $beforeShipping = in_array($order->stage, [...HoldOrder::HOLDABLE, OrderStage::OnHold], true);
        $mayCancel = $storefront
            ? StoreOrderController::cancellable($order)
            : ($beforeShipping && $order->status !== OrderStatus::Cancelled) || CancelPaidWholesaleOrder::cancellableByStaff($order);

        return [
            'hold' => in_array($order->stage, HoldOrder::HOLDABLE, true) ? route('admin.orders.hold', $order->public_id) : null,
            'release' => $order->stage === OrderStage::OnHold ? route('admin.orders.hold.release', $order->public_id) : null,
            'keep' => app(KeepLegacyPurchaseStored::class)->may($order) ? route('admin.orders.keep-warehoused', $order->public_id) : null,
            'cancel' => $mayCancel
                ? ($storefront ? route('admin.store-orders.cancel', $order->public_id) : route('admin.orders.cancellation.store', $order->public_id))
                : null,
            'reinstate' => $storefront && $order->status === OrderStatus::Cancelled
                // Its parcel was cancelled with the courier: it could not go on.
                && $order->delivery_status !== OrderDeliveryStatus::Cancelled
                && in_array($order->payment?->status, [PaymentStatus::Cancelled, PaymentStatus::Pending], true)
                ? route('admin.orders.reinstate', $order->public_id)
                : null,
        ];
    }

    public function cancel(Request $request, string $order): RedirectResponse
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        Gate::forUser($actor)->authorize('transition', $record);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:'.CancelUnpaidOrderByStaff::MINIMUM_REASON, 'max:1000'],
            // "I cancelled the parcel with the courier", and "the courier still has the goods".
            'parcel_cancelled' => ['sometimes', 'boolean'],
            'goods_with_courier' => ['sometimes', 'boolean'],
        ]);

        try {
            $refunds = app(EndCourierBooking::class)->before($record, $actor, $validated['reason'], $request->boolean('parcel_cancelled'), function () use ($request, $record, $actor, $validated): ?Money {
                // Its parcel may have ended a moment ago.
                $record->refresh();

                // A paid wholesale order, on hold or not: cancelled and refunded to the
                // business's wallet at once, the same action the business cancels it with.
                if (CancelPaidWholesaleOrder::cancellableByStaff($record) && $record->payment !== null) {
                    $refunds = app(WholesaleOrderPayments::class)->money($record)->held();
                    app(CancelPaidWholesaleOrder::class)->handleByStaff($record, $actor, $validated['reason'], $request->boolean('goods_with_courier'));

                    return $refunds;
                }

                $this->cancel->handle($actor, $record, $validated['reason'], $request->boolean('goods_with_courier'));

                return null;
            });
        } catch (CourierHoldsParcel $held) {
            throw ValidationException::withMessages(['parcel_cancelled' => $held->getMessage()]);
        } catch (OrderRefused $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        } catch (LockTimeout) {
            throw ValidationException::withMessages(['reason' => __('orders.refused.busy')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $refunds?->isPositive() === true
            ? __('orders.admin.cancelled_refunded', ['reference' => $record->reference, 'amount' => $refunds->format()])
            : __('orders.admin.cancelled', ['reference' => $record->reference])]);

        return back();
    }

    /**
     * The courier cancelled its parcel, so the order reads Cancelled, yet nobody
     * ended the order itself: its money and its stock are still where they were.
     */
    protected function onlyItsParcelEnded(Order $order): bool
    {
        return $order->delivery_status === OrderDeliveryStatus::Cancelled
            && $order->cancelled_at === null
            && ! in_array($order->status, [OrderStatus::Cancelled, OrderStatus::RefundPending, OrderStatus::PartiallyRefunded, OrderStatus::Refunded], true);
    }

    /**
     * Every source that could fulfil one line — Central Warehouse and every
     * eligible Supplier offer for the exact variation — for the staff
     * allocation panel. The platform ranks nothing here; the panel sorts and
     * filters what this returns, never the query.
     */
    /**
     * A line whose Product was force deleted is history: nothing can be
     * sourced for it, and its own snapshot is all there is to show.
     */
    protected function assertLineProductExists(OrderItem $line): void
    {
        abort_if($line->product_id === null, 422, __('catalog.products.force_delete.line_product_deleted'));
    }

    public function allocationCandidates(Request $request, string $order, string $item): JsonResponse
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        Gate::forUser($actor)->authorize('viewAllocationSources', $record);

        $line = $this->line($record, $item);
        $this->assertLineProductExists($line);

        // When browsing candidates to replace one specific existing split
        // (Advanced Order Management batch, Commit 3), that allocation's own
        // quantity is left out of "already allocated" -- otherwise a
        // like-for-like swap on a fully-allocated line would show zero
        // units remaining and every candidate as unable to cover the line.
        $replacing = $request->string('replacing')->toString();
        $excluding = $replacing === '' ? null : OrderItemAllocation::query()
            ->where('order_item_id', $line->id)
            ->where('public_id', $replacing)
            ->first();

        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'source_type' => ['sometimes', 'nullable', Rule::enum(AllocationSourceType::class)],
            'availability' => ['sometimes', 'nullable', Rule::in(['available'])],
            'supplier' => ['sometimes', 'nullable', 'string', 'max:40'],
            'supply_mode' => ['sometimes', 'nullable', Rule::enum(SupplyMode::class)],
            'sort' => ['sometimes', 'nullable', Rule::in(self::CANDIDATE_SORTS)],
        ]);

        return response()->json([
            // The platform ranks nothing: these are the staff's own filters
            // and sort, applied to what the ordered Product and the Products
            // linked to it as the same Product offer.
            'candidates' => array_map(
                fn (AllocationCandidate $candidate) => $candidate->toArray(),
                $this->filterCandidates($this->candidates->forLine($line, $excluding), $filters),
            ),
            'already_allocated_quantity' => $line->quantity - $this->candidates->remainingQuantity($line, $excluding),
            'remaining_quantity' => $this->candidates->remainingQuantity($line, $excluding),
        ]);
    }

    /**
     * Staff's search, Supplier/Warehouse filter, supply-mode filter,
     * availability filter and sort (price, availability, Supplier name, lead
     * time), applied after the Product links have decided what may be offered
     * at all. Without a sort the platform imposes no ranking whatsoever.
     *
     * @param  list<AllocationCandidate>  $candidates
     * @param  array<string, mixed>  $filters
     * @return list<AllocationCandidate>
     */
    protected function filterCandidates(array $candidates, array $filters): array
    {
        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $type = filled($filters['source_type'] ?? null) ? AllocationSourceType::from($filters['source_type']) : null;

        $kept = array_values(array_filter($candidates, function (AllocationCandidate $candidate) use ($search, $type, $filters) {
            if ($type !== null && $candidate->sourceType !== $type) {
                return false;
            }

            if (($filters['availability'] ?? null) === 'available' && ! $candidate->isEligible) {
                return false;
            }

            if (filled($filters['supplier'] ?? null) && $candidate->supplierId !== $filters['supplier']) {
                return false;
            }

            if (filled($filters['supply_mode'] ?? null) && $candidate->supplyMode->value !== $filters['supply_mode']) {
                return false;
            }

            if ($search === '') {
                return true;
            }

            return str_contains(mb_strtolower(implode(' ', array_filter([
                $candidate->sourceLabel, $candidate->supplierName, $candidate->sourceProductName,
                $candidate->sourceProductSku, $candidate->sourceProductBpc,
            ]))), $search);
        }));

        $sort = $filters['sort'] ?? null;

        if ($sort !== null) {
            usort($kept, fn (AllocationCandidate $a, AllocationCandidate $b) => match ($sort) {
                'cost_asc' => $a->unitCost->toDecimal() <=> $b->unitCost->toDecimal(),
                'cost_desc' => $b->unitCost->toDecimal() <=> $a->unitCost->toDecimal(),
                'availability_desc' => $b->availableToPromise <=> $a->availableToPromise,
                // A source that declares no lead time sorts last.
                'lead_time_asc' => ($a->leadTimeDays ?? PHP_INT_MAX) <=> ($b->leadTimeDays ?? PHP_INT_MAX),
                'name_asc' => strcmp(mb_strtolower($a->sourceLabel), mb_strtolower($b->sourceLabel)),
                default => 0,
            });
        }

        return $kept;
    }

    /**
     * Commit the line to the source a member of staff explicitly chose.
     * Never a fallback, never the cheapest — {@see AllocateOrderLineSource}.
     */
    public function allocate(Request $request, string $order, string $item): RedirectResponse
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        Gate::forUser($actor)->authorize('transition', $record);

        $line = $this->line($record, $item);
        $this->assertLineProductExists($line);

        $validated = $request->validate([
            'source_type' => ['required', Rule::enum(AllocationSourceType::class)],
            'source_id' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'override' => ['sometimes', 'boolean'],
            // Split allocation (Advanced Order Management batch, Commit 3):
            // omitted, this allocates everything not yet covered by another
            // active allocation, exactly as before split allocation existed.
            'quantity' => ['sometimes', 'integer', 'min:1'],
            'replacing_allocation_id' => ['sometimes', 'nullable', 'string'],
        ]);

        $sourceType = AllocationSourceType::from($validated['source_type']);

        Gate::forUser($actor)->authorize('allocateSource', [$record, $sourceType]);

        $override = (bool) ($validated['override'] ?? false);

        if ($override) {
            Gate::forUser($actor)->authorize('overrideFulfilmentState', $record);
        }

        try {
            $this->allocate->handle(
                $line,
                $sourceType,
                $validated['source_id'],
                $actor,
                $validated['reason'],
                $override,
                isset($validated['quantity']) ? (int) $validated['quantity'] : null,
                $validated['replacing_allocation_id'] ?? null,
            );
        } catch (AllocationRefused $refused) {
            throw ValidationException::withMessages(['source_id' => $refused->getMessage()]);
        } catch (LockTimeout) {
            throw ValidationException::withMessages(['source_id' => __('orders.refused.busy')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.admin.allocated')]);

        return back();
    }

    /**
     * Advance, fail or cancel the Supplier fulfilment commitment behind an
     * on_demand/pre_order allocation (Supplier Bulk Product Listing batch,
     * correction 7/11) -- gated by the same boundary as {@see allocate()}
     * for a Supplier Offer, never `supplier_listing.approve`.
     */
    public function advanceFulfilmentCommitment(Request $request, string $order, string $item, string $commitment): RedirectResponse
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        Gate::forUser($actor)->authorize('manageFulfilmentCommitment', $record);

        $line = $this->line($record, $item);

        /** @var SupplierFulfilmentCommitment $commitmentModel */
        $commitmentModel = SupplierFulfilmentCommitment::query()
            ->where('order_item_id', $line->id)
            ->where('public_id', $commitment)
            ->firstOrFail();

        $validated = $request->validate([
            'action' => ['required', Rule::in(['confirm', 'start_preparing', 'mark_ready', 'collect', 'fail', 'cancel'])],
            'reason' => ['nullable', 'string', 'max:1000', 'required_if:action,fail,cancel'],
        ]);

        try {
            match ($validated['action']) {
                'confirm' => $this->advanceCommitment->confirm($commitmentModel, $actor),
                'start_preparing' => $this->advanceCommitment->startPreparing($commitmentModel, $actor),
                'mark_ready' => $this->advanceCommitment->markReady($commitmentModel, $actor),
                'collect' => $this->handover->collected($commitmentModel, $actor, $validated['reason'] ?? null),
                // Either way the vendor will not supply it: given back whole, for another source (D131).
                'fail' => $this->releaseCommitment->handle($commitmentModel, $validated['reason'], $actor, SupplierStatusChangeSource::Staff, failed: true),
                'cancel' => $this->releaseCommitment->handle($commitmentModel, $validated['reason'], $actor, SupplierStatusChangeSource::Staff),
                default => throw new InvalidArgumentException("Unknown fulfilment commitment action [{$validated['action']}]."),
            };
        } catch (InvalidArgumentException|IllegalStateTransition $exception) {
            throw ValidationException::withMessages(['action' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.admin.commitment_updated')]);

        return back();
    }

    /**
     * Banij checking goods it collected from a vendor (D131): received,
     * approved and their condition. Only collected goods can be checked.
     */
    public function checkVendorGoods(Request $request, string $order, string $item, string $commitment, RecordSupplierGoodsReceipt $record): RedirectResponse
    {
        $actor = $this->actor($request);
        $model = $this->staffCommitment($request, $order, $item, $commitment);

        $validated = $request->validate([
            'received' => ['required', 'integer', 'min:0'],
            'approved' => ['required', 'integer', 'min:0', 'lte:received'],
            'condition' => ['required', Rule::in(SupplierGoodsReceipt::CONDITIONS)],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $record->handle($model, $actor, (int) $validated['received'], (int) $validated['approved'], $validated['condition'], $validated['note'] ?? null);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['approved' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.admin.vendor_goods_checked')]);

        return back();
    }

    /**
     * What the vendor is told about the collection (D131), until it hands over.
     */
    public function setVendorPickup(Request $request, string $order, string $item, string $commitment): RedirectResponse
    {
        $model = $this->staffCommitment($request, $order, $item, $commitment);

        $validated = $request->validate(['pickup_instructions' => ['nullable', 'string', 'max:1000']]);

        if ($model->status->isHandedOver() || $model->status->isTerminal()) {
            throw ValidationException::withMessages(['pickup_instructions' => __('orders.admin.vendor_pickup_closed')]);
        }

        $text = trim((string) ($validated['pickup_instructions'] ?? ''));
        $model->forceFill(['pickup_instructions' => $text === '' ? null : $text])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.admin.vendor_pickup_saved')]);

        return back();
    }

    protected function staffCommitment(Request $request, string $order, string $item, string $commitment): SupplierFulfilmentCommitment
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        Gate::forUser($actor)->authorize('manageFulfilmentCommitment', $record);

        $line = $this->line($record, $item);

        /** @var SupplierFulfilmentCommitment $model */
        $model = SupplierFulfilmentCommitment::query()
            ->where('order_item_id', $line->id)
            ->where('public_id', $commitment)
            ->firstOrFail();

        return $model;
    }

    /**
     * Move an order's fulfilment status by hand (§18, §20).
     */
    public function advanceFulfilmentStatus(Request $request, string $order): RedirectResponse
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        Gate::forUser($actor)->authorize('transition', $record);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(OrderFulfillmentStatus::class)],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->advanceFulfilment->handle(
                $record,
                OrderFulfillmentStatus::from($validated['status']),
                $actor,
                $validated['reason'] ?? null,
            );
        } catch (InvalidArgumentException|IllegalStateTransition $exception) {
            throw ValidationException::withMessages(['status' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.admin.lifecycle_updated')]);

        return back();
    }

    /**
     * Move an order's delivery status by hand (§18, §21).
     */
    public function advanceDeliveryStatus(Request $request, string $order): RedirectResponse
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        Gate::forUser($actor)->authorize('transition', $record);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(OrderDeliveryStatus::class)],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->advanceDelivery->handle(
                $record,
                OrderDeliveryStatus::from($validated['status']),
                $actor,
                $validated['reason'] ?? null,
            );
        } catch (InvalidArgumentException|IllegalStateTransition $exception) {
            throw ValidationException::withMessages(['status' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.admin.lifecycle_updated')]);

        return back();
    }

    /**
     * Move an order's courier status by hand (§18, §21).
     */
    public function advanceCourierStatus(Request $request, string $order): RedirectResponse
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        Gate::forUser($actor)->authorize('transition', $record);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(OrderCourierStatus::class)],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->advanceCourier->handle(
                $record,
                OrderCourierStatus::from($validated['status']),
                $actor,
                $validated['reason'] ?? null,
            );
        } catch (InvalidArgumentException|IllegalStateTransition $exception) {
            throw ValidationException::withMessages(['status' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.admin.lifecycle_updated')]);

        return back();
    }

    /**
     * The same candidates as {@see allocationCandidates()}, narrowed by a
     * search term or source type: only sources for exactly this line's Product
     * and variation, never another Product or BPC.
     */
    public function searchAllocationSources(Request $request, string $order, string $item): JsonResponse
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        Gate::forUser($actor)->authorize('viewAllocationSources', $record);

        $line = $this->line($record, $item);
        $this->assertLineProductExists($line);

        $validated = $request->validate([
            'query' => ['sometimes', 'string', 'max:150'],
            'source_type' => ['sometimes', Rule::enum(AllocationSourceType::class)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $scoped = $this->filterCandidates($this->candidates->forLine($line), [
            'search' => $validated['query'] ?? '',
            'source_type' => $validated['source_type'] ?? null,
        ]);

        return response()->json([
            'candidates' => array_map(fn (AllocationCandidate $candidate) => $candidate->toArray(), $scoped),
            'page' => 1,
            'per_page' => count($scoped),
            'total' => count($scoped),
            'has_more' => false,
        ]);
    }

    /**
     * One active allocation holding part (or all) of a line, redacted field
     * by field for a viewer who lacks the permission each figure answers to.
     * A split line (Advanced Order Management batch, Commit 3) calls this
     * once per active allocation, not once per line.
     *
     * @return array<string, mixed>
     */
    protected function allocationSummary(
        OrderItemAllocation $allocation,
        bool $canViewSupplierPricing,
        bool $canViewCatalogPricing,
        bool $canManageFulfilmentCommitment,
    ): array {
        $isSupplierSourced = $allocation->source_type === AllocationSourceType::SupplierOffer;
        $canViewFinancials = $isSupplierSourced ? $canViewSupplierPricing : $canViewCatalogPricing;

        return [
            'id' => $allocation->public_id,
            'source_type' => $allocation->source_type->value,
            'source_type_label' => $allocation->source_type->label(),
            // A warehouse's name is not the sensitive part (only its cost
            // and margin are); a Supplier's identity is, so it is withheld
            // along with the rate rather than shown on its own.
            'source_label' => $isSupplierSourced
                ? ($canViewSupplierPricing ? $allocation->supplier?->business_name : null)
                : $allocation->warehouse?->name,
            'quantity' => $allocation->quantity,
            'unit_cost' => $canViewFinancials ? $allocation->unit_cost->jsonSerialize() : null,
            'expected_margin' => $canViewFinancials ? $allocation->expected_margin->jsonSerialize() : null,
            'allocated_at' => $allocation->allocated_at->toIso8601String(),
            // Only a Supplier Offer allocation can carry one (Supplier Bulk
            // Product Listing batch, correction 7) -- shown behind the same
            // supplier_pricing.view gate as the rest of this Supplier's
            // figures, since its presence alone says this line has no
            // physical stock behind it.
            'fulfilment_commitment' => $isSupplierSourced && $canViewSupplierPricing
                ? $this->fulfilmentCommitmentSummary($allocation, $canManageFulfilmentCommitment)
                : null,
            // Only a Supplier-sourced allocation ever owes anything (§8) --
            // behind the same supplier_pricing.view gate as its rate/margin,
            // since the payable amount is derived from that same rate.
            'payable' => $isSupplierSourced && $canViewSupplierPricing
                ? $this->payableSummary($allocation)
                : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function payableSummary(OrderItemAllocation $allocation): ?array
    {
        $payable = $allocation->payable;

        if ($payable === null) {
            return null;
        }

        return [
            'id' => $payable->public_id,
            'status' => $payable->status->value,
            'status_label' => $payable->status->label(),
            'status_tone' => $payable->status->tone(),
            'gross_amount' => $payable->gross_amount->jsonSerialize(),
            'reversed_amount' => $payable->reversedAmount()->jsonSerialize(),
            'net_amount' => $payable->netAmount()->jsonSerialize(),
            'delivered_at' => $payable->delivered_at?->toIso8601String(),
            'payment_settled_at' => $payable->payment_settled_at?->toIso8601String(),
            'eligible_at' => $payable->eligible_at?->toIso8601String(),
            'settled_at' => $payable->settled_at?->toIso8601String(),
            'cancelled_at' => $payable->cancelled_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function fulfilmentCommitmentSummary(OrderItemAllocation $allocation, bool $canManage): ?array
    {
        $commitment = $allocation->fulfilmentCommitment;
        $offer = $allocation->offer;

        if ($commitment === null || $offer === null) {
            return null;
        }

        return $this->commitmentSummary($commitment, $offer, $canManage);
    }

    /**
     * The commitment of a line checkout gave a vendor, with no staff
     * allocation behind it (D131): the vendor accepts it and hands it over
     * like any other, and staff collect and check it from here.
     *
     * @return array<string, mixed>|null
     */
    protected function checkoutCommitmentSummary(OrderItem $item, bool $canView, bool $canManage): ?array
    {
        if (! $canView || $item->supplier_offer_id === null) {
            return null;
        }

        /** @var SupplierFulfilmentCommitment|null $commitment */
        $commitment = SupplierFulfilmentCommitment::query()
            ->where('order_item_id', $item->id)
            ->whereNull('order_item_allocation_id')
            ->with(['offer.supplier', 'receipt', 'statusHistory.changedBy:id,name'])
            ->latest('id')
            ->first();

        if ($commitment === null) {
            return null;
        }

        return [
            ...$this->commitmentSummary($commitment, $commitment->offer, $canManage),
            'vendor' => $commitment->offer->supplier->business_name,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function commitmentSummary(SupplierFulfilmentCommitment $commitment, SupplierOffer $offer, bool $canManage): array
    {
        // Every transition this batch ships is staff-initiated -- see
        // AdvanceSupplierFulfilmentCommitment. A Supplier confirming their
        // own commitment is Advanced Order Management's own dependency, not
        // built here; the UI must say so rather than imply self-service
        // exists.
        $actionsByTransition = [
            FulfilmentCommitmentStatus::Confirmed->value => 'confirm',
            FulfilmentCommitmentStatus::Preparing->value => 'start_preparing',
            FulfilmentCommitmentStatus::Ready->value => 'mark_ready',
            // Banij's collection team has the goods; checking them is its own form (D131).
            FulfilmentCommitmentStatus::UnderVerification->value => 'collect',
            FulfilmentCommitmentStatus::Failed->value => 'fail',
            FulfilmentCommitmentStatus::Cancelled->value => 'cancel',
        ];

        return [
            'id' => $commitment->public_id,
            'status' => $commitment->status->value,
            'status_label' => $commitment->status->label(),
            'status_tone' => $commitment->status->tone(),
            'is_terminal' => $commitment->status->isTerminal(),
            'is_staff_managed' => true,
            'supply_mode' => $offer->supply_mode->value,
            'supply_mode_label' => $offer->supply_mode->label(),
            'lead_time_days' => $offer->lead_time_days,
            'fulfilment_capacity' => $offer->fulfilment_capacity,
            'quantity' => $commitment->quantity,
            'due_at' => $commitment->due_at?->toIso8601String(),
            'confirmed_at' => $commitment->confirmed_at?->toIso8601String(),
            'failed_reason' => $commitment->failed_reason,
            'failed_at' => $commitment->failed_at?->toIso8601String(),
            'cancelled_reason' => $commitment->cancelled_reason,
            'cancelled_at' => $commitment->cancelled_at?->toIso8601String(),
            'reference' => $commitment->reference,
            'pickup_instructions' => $commitment->pickup_instructions,
            'handed_over_at' => $commitment->handed_over_at?->toIso8601String(),
            'collected_at' => $commitment->collected_at?->toIso8601String(),
            'can_check' => $canManage && $commitment->status === FulfilmentCommitmentStatus::UnderVerification,
            'can_set_pickup' => $canManage && ! $commitment->status->isHandedOver() && ! $commitment->status->isTerminal(),
            'receipt' => $commitment->receipt === null ? null : [
                'received' => $commitment->receipt->received_quantity,
                'approved' => $commitment->receipt->approved_quantity,
                'rejected' => $commitment->receipt->rejected_quantity,
                'condition' => $commitment->receipt->condition,
                'note' => $commitment->receipt->note,
            ],
            'can_manage' => $canManage,
            'available_actions' => $canManage
                ? array_values(array_filter(
                    array_map(
                        fn (FulfilmentCommitmentStatus $to) => $actionsByTransition[$to->value] ?? null,
                        $commitment->status->transitionsTo(),
                    ),
                ))
                : [],
            'history' => $commitment->statusHistory->map(fn ($change) => [
                'previous_status' => $change->previous_status?->label(),
                'new_status' => $change->new_status->label(),
                // Null for a Supplier's own action -- there is no `users`
                // row to name (D25) -- so the source stands in: "Supplier"
                // reads better than a blank attribution.
                'changed_by' => $this->historyActorLabel($change->changedBy, $change->source),
                'changed_at' => $change->changed_at->toIso8601String(),
                'reason' => $change->reason,
            ])->all(),
        ];
    }

    /**
     * Who to show for a fulfilment-commitment history row — the staff
     * member's name when one acted, else the source itself ("Supplier",
     * "System"): a Supplier's own action has no `users` row to name at all
     * (D25), and a blank attribution reads worse than naming the source.
     */
    protected function historyActorLabel(?User $changedBy, SupplierStatusChangeSource $source): string
    {
        if ($changedBy === null) {
            return $source->label();
        }

        return $changedBy->name;
    }

    /**
     * One lifecycle axis (fulfilment, delivery or courier), with the actions
     * a manager may legally take from here derived straight from
     * {@see TransitionableState::transitionsTo()} —
     * never a hand-maintained list, so no transition route can exist that
     * this never offers a button for.
     *
     * @param  Collection<int, OrderFulfillmentStatusChange>|Collection<int, OrderDeliveryStatusChange>|Collection<int, OrderCourierStatusChange>  $history
     * @return array<string, mixed>
     */
    protected function lifecycleSummary(
        OrderFulfillmentStatus|OrderDeliveryStatus|OrderCourierStatus $status,
        Collection $history,
        bool $canManage,
        ?Closure $blocked = null,
        ?string $lockedReason = null,
    ): array {
        $moves = $canManage ? $status->transitionsTo() : [];
        $held = $blocked === null ? [] : array_filter($moves, $blocked);
        $offered = array_filter($moves, fn ($to) => ! in_array($to, $held, true));

        return [
            'status' => $status->value,
            'status_label' => $status->label(),
            'status_tone' => $status->tone(),
            'is_terminal' => $status->isTerminal(),
            'can_manage' => $canManage,
            'available_actions' => array_values(array_map(fn (OrderFulfillmentStatus|OrderDeliveryStatus|OrderCourierStatus $to) => $to->value, $offered)),
            // Set only when something that would be offered is being held back.
            'locked_reason' => $held === [] ? null : $lockedReason,
            'history' => $history->map(fn ($change) => [
                'previous_status' => $change->previous_status?->label(),
                'new_status' => $change->new_status->label(),
                'changed_by' => $change->changedBy?->name,
                'changed_at' => $change->changed_at->toIso8601String(),
                'reason' => $change->reason,
            ])->all(),
        ];
    }

    /**
     * The payment status on an order's details page.
     *
     * A cash-on-delivery order's payment record never leaves Draft: no gateway
     * ever settles it, the courier collects the cash. So it reads "Payment
     * pending (cash on delivery)" until the parcel is delivered, then "Paid",
     * never "Draft". A cash-on-delivery Storefront order reads "Awaiting
     * payment" until the Partner's profit on it is credited, 24 hours after
     * delivery; one paid online reads its verified payment.
     */
    protected function shownPaymentStatus(Order $order): ?string
    {
        if (OrderPaymentState::withProfit($order) !== OrderPaymentState::forOrder($order)) {
            return 'awaiting';
        }

        if (! $order->isCashOnDelivery()) {
            return $order->payment?->status->value;
        }

        return OrderPaymentState::forOrder($order) === OrderPaymentState::Paid
            ? PaymentStatus::Paid->value
            : 'cod_pending';
    }

    protected function order(string $publicId): Order
    {
        /** @var Order $order */
        $order = Order::query()->where('public_id', $publicId)->firstOrFail();

        return $order;
    }

    /**
     * A line, scoped to the order it must belong to — a mismatched pair in
     * the URL is a 404, never a chance to act on someone else's line (§31.3).
     */
    protected function line(Order $order, string $publicId): OrderItem
    {
        /** @var OrderItem $item */
        $item = OrderItem::query()
            ->where('order_id', $order->id)
            ->where('public_id', $publicId)
            ->firstOrFail();

        return $item;
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }
}
