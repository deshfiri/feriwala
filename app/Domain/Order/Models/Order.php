<?php

namespace App\Domain\Order\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Concerns\HasReference;
use App\Concerns\HasStateMachine;
use App\Concerns\RecordsStatusHistory;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Models\Payment;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Notification\Actions\AnnounceCaseEvent;
use App\Domain\Order\Actions\AnnounceWebsiteOrderStatus;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\DispatchGate;
use App\Domain\Order\Enums\ExchangePaymentMethod;
use App\Domain\Order\Enums\IntendedResaleChannel;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderNotificationStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnStatus;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Enums\WholesalePaymentModel;
use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Domain\PlatformFee\PlatformFeeTerms;
use App\Domain\Risk\Models\OrderRiskAssessment;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Domain\Wholesale\Models\Cart;
use App\Models\User;
use App\Support\Money\Money;
use App\Support\References\ReferencePrefix;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * One order, from whichever source it came (§18, P6-1).
 *
 * A record of a sale: what was bought and for how much are snapshots taken when
 * it was placed, and an order is never deleted. The one way those snapshots
 * change is an applied {@see OrderRevision} (D38): the database refuses any
 * other change, and refuses that one unless it matches the revision exactly.
 * Its identity — reference, source, account, storefront, payment, placement —
 * never changes at all. Its status moves only through `transitionTo()` along
 * {@see OrderStatus}, and the database holds it to the same map.
 *
 * Whether it has been paid is the payment's answer, read through its payment
 * relation; an order does not keep a second one.
 *
 * @property int $id
 * @property string $public_id
 * @property string $reference
 * @property OrderSource $source
 * @property OrderStatus $status
 * @property int $revision_number how many revisions have been applied; 0 is the order as placed (D38)
 * @property int $business_account_id
 * @property AccountType $account_type the placing account's type, snapshotted at placement (D-new)
 * @property int|null $placed_by
 * @property int|null $website_id
 * @property int|null $website_customer_id
 * @property string|null $storefront_order_reference
 * @property string|null $storefront_return_url
 * @property int|null $cart_id
 * @property int|null $payment_id
 * @property string|null $idempotency_key
 * @property string|null $checkout_fingerprint
 * @property array<string, string|null> $customer
 * @property array<string, string|null>|null $billing_address
 * @property array<string, string|null>|null $shipping_address
 * @property string $currency_code
 * @property Money $subtotal
 * @property Money $discount
 * @property Money $delivery what the partner pays for delivery, after any delivery coupon
 * @property array<string, mixed>|null $delivery_breakdown how its delivery was priced when it was placed (D46)
 * @property Money|null $delivery_discount what a delivery coupon took off it (D124)
 * @property DeliveryArea|null $delivery_area the delivery zone (D37); null on an order placed before it was kept, on a wholesale one before D160, and where nothing is delivered
 * @property int|null $delivery_district_id the canonical district the area was resolved from
 * @property int|null $delivery_fee_rule_id the fee rule (pricing version) that priced the delivery charge
 * @property Money|null $delivery_tax
 * @property string|null $delivery_tax_mode
 * @property Money $tax
 * @property Money $tax_included
 * @property Money $cod_fee
 * @property Money $payment_fee the payment gateway fee the customer paid on top (D54); zero unless they covered it
 * @property Money|null $extra_charge a charge staff put on a wholesale order beside its goods and delivery (D71)
 * @property string|null $extra_charge_label what that charge is for
 * @property Money $platform_fee the Platform fee on a wholesale order's products, part of its total (D140); zero on every other
 * @property string|null $payment_fee_percent the gateway fee rate frozen at placement; null on COD and before D54
 * @property string|null $payment_fee_payer `partner` or `customer`, frozen at placement; null on COD and before D54
 * @property Money $total
 * @property string|null $coupon_code
 * @property OrderFulfillmentStatus $fulfillment_status
 * @property OrderCourierStatus $courier_status
 * @property OrderStage $stage the one status everybody sees, worked out from the tracks above (D50)
 * @property CarbonImmutable|null $stage_changed_at when the stage last changed (D58)
 * @property OrderDeliveryStatus $delivery_status
 * @property string|null $customer_note
 * @property IntendedResaleChannel|null $intended_resale_channel
 * @property int|null $original_order_id the order an exchange order replaces goods of (D35)
 * @property int|null $exchange_return_id the case that asked for this exchange order (D35)
 * @property WholesalePaymentModel|null $wholesale_payment_model null on an order placed under the earlier delivery-only rule
 * @property WholesaleDestination|null $wholesale_destination null on an order placed before Store or Deliver was asked (2026-12-14)
 * @property array<string, mixed>|null $wholesale_minimums the wholesale minimum order rules it was placed under (D116); null before them
 * @property bool $placed_manually taken by the Partner for their customer, from the whole catalogue (D144)
 * @property bool $ships_partner_stock a "Send my stock to me" order: the Partner's own units, delivery charge only (2026-12-15)
 * @property CarbonImmutable $placed_at
 * @property CarbonImmutable|null $paid_at
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancellation_reason
 * @property CarbonImmutable|null $held_at
 * @property string|null $hold_reason
 * @property array{track: string, value: string}|null $hold_resume where a manual hold stopped the order (D50)
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read BusinessAccount $businessAccount
 * @property-read User|null $placedBy
 * @property-read Website|null $website
 * @property-read OrderRiskAssessment|null $riskAssessment
 * @property-read WebsiteCustomer|null $websiteCustomer
 * @property-read Cart|null $cart
 * @property-read Payment|null $payment
 * @property-read PlatformFee|null $platformFee
 * @property-read Collection<int, OrderItem> $items
 * @property-read Collection<int, OrderItem> $allItems
 * @property-read Collection<int, OrderRevision> $revisions
 * @property-read Collection<int, OrderStatusChange> $statusHistory
 * @property-read Collection<int, OrderFulfillmentStatusChange> $fulfillmentStatusHistory
 * @property-read Collection<int, OrderDeliveryStatusChange> $deliveryStatusHistory
 * @property-read Collection<int, OrderCourierStatusChange> $courierStatusHistory
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, HasPublicId, HasReference, HasStateMachine, RecordsStatusHistory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => OrderSource::class,
            'status' => OrderStatus::class,
            'account_type' => AccountType::class,
            'wholesale_payment_model' => WholesalePaymentModel::class,
            'wholesale_destination' => WholesaleDestination::class,
            'wholesale_minimums' => 'array',
            'ships_partner_stock' => 'boolean',
            'placed_manually' => 'boolean',
            'fulfillment_status' => OrderFulfillmentStatus::class,
            'courier_status' => OrderCourierStatus::class,
            'stage' => OrderStage::class,
            'delivery_status' => OrderDeliveryStatus::class,
            'intended_resale_channel' => IntendedResaleChannel::class,
            'customer' => 'array',
            'billing_address' => 'array',
            'shipping_address' => 'array',
            'subtotal' => MoneyCast::class,
            'discount' => MoneyCast::class,
            'delivery' => MoneyCast::class,
            'delivery_discount' => MoneyCast::class,
            'delivery_tax' => MoneyCast::class,
            'delivery_area' => DeliveryArea::class,
            'delivery_breakdown' => 'array',
            'tax' => MoneyCast::class,
            'tax_included' => MoneyCast::class,
            'cod_fee' => MoneyCast::class,
            'payment_fee' => MoneyCast::class,
            'extra_charge' => MoneyCast::class,
            'platform_fee' => MoneyCast::class,
            'total' => MoneyCast::class,
            'placed_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'held_at' => 'immutable_datetime',
            'stage_changed_at' => 'immutable_datetime',
            // Where a manual hold stopped the order, so releasing it goes back there (D50).
            'hold_resume' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * Domain models live deeper than the factory naming convention expects, so
     * the binding is stated rather than guessed.
     */
    protected static function newFactory(): OrderFactory
    {
        return OrderFactory::new();
    }

    /** The tracks the stage is worked out from (D50). */
    public const STAGE_TRACKS = ['status', 'fulfillment_status', 'delivery_status', 'courier_status'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('An order is a record of a sale and is never deleted.'));

        // Whichever track moves, the stage moves with it, in the same write.
        static::saving(function (Order $order): void {
            if (! $order->exists || $order->isDirty(self::STAGE_TRACKS)) {
                $order->stage = $order->workOutStage();
            }

            // How long it has stood where it is, for stuck-order alerts (D58).
            if (! $order->exists || $order->isDirty('stage')) {
                $order->stage_changed_at = CarbonImmutable::now();
            }
        });

        static::saved(function (Order $order): void {
            if ($order->wasChanged('stage')) {
                $order->refreshReplacedOrder();
            }
        });
    }

    /** A replacement reaching the customer completes the exchange on the order it replaces. */
    protected function refreshReplacedOrder(): void
    {
        if ($this->source !== OrderSource::Exchange) {
            return;
        }

        $case = OrderReturn::query()->where('exchange_order_id', $this->id)->first(['id', 'order_id']);

        if ($case !== null) {
            static::query()->find($case->order_id)?->refreshStage();
        }
    }

    /**
     * What this order's tracks and its return or exchange case add up to (D50).
     */
    public function workOutStage(): OrderStage
    {
        $case = $this->exists ? $this->standingCase() : null;

        // An exchange is complete only once its replacement has reached the customer.
        $replacementDelivered = $case?->exchange_order_id !== null
            && static::query()->toBase()->where('id', $case->exchange_order_id)->value('stage') === OrderStage::Delivered->value;

        $stage = OrderStage::of($this, $case?->case_type, $case?->status, $replacementDelivered);

        return $stage === OrderStage::DeliveryFailed && $this->isBackForGood() ? OrderStage::Returned : $stage;
    }

    /**
     * A failed delivery with nothing left to do about it (D158): its parcel was received
     * since it was last sent, and Banij holds no money of the customer's for it. While it
     * does, staff still have to send it again or give the money back (D56), and the refund
     * is what ends it.
     */
    protected function isBackForGood(): bool
    {
        if (! $this->exists || ! DispatchGate::parcelBackSinceLastSent($this)) {
            return false;
        }

        // Partly delivered with nothing kept (D74): its refund opened by itself, so nobody has to choose.
        if ($this->delivery_status === OrderDeliveryStatus::PartiallyDelivered) {
            return true;
        }

        $payment = $this->payment()->first();

        // The money that can be given back here, as RequestUndeliveredRefund reads it.
        return $payment === null
            || $payment->gateway === null
            || $payment->isPartnerOwned()
            || ! $payment->status->isSettled();
    }

    /**
     * Returned without ever having reached the customer: its delivery failed and the
     * courier brought it back (D158). Its steps stop at Shipped.
     */
    public function cameBackUndelivered(): bool
    {
        return $this->stage === OrderStage::Returned && $this->shownDeliveryStatus() === OrderDeliveryStatus::FailedDelivery;
    }

    /**
     * Write the stage again from the order's tracks and cases: called when a
     * return or exchange case moves, or a parcel is received back from the
     * courier, which the order's own save does not see.
     * Touches nothing but the stage.
     */
    public function refreshStage(): OrderStage
    {
        $stage = $this->workOutStage();

        if ($this->getRawOriginal('stage') !== $stage->value) {
            $now = CarbonImmutable::now();
            static::query()->whereKey($this->id)->update(['stage' => $stage->value, 'stage_changed_at' => $now]);
            $this->stage = $stage;
            $this->stage_changed_at = $now;
            $this->syncOriginalAttributes(['stage', 'stage_changed_at']);
            $this->refreshReplacedOrder();
        }

        return $stage;
    }

    /**
     * The delivery status as screens name it: a partial delivery of which the customer
     * kept nothing is a failed delivery, and one they kept whole is delivered (D74). The
     * order's own status stays, so what may be done next does not change.
     */
    public function shownDeliveryStatus(): OrderDeliveryStatus
    {
        $count = OrderDeliveryOutcome::countFor($this);

        return $count === null ? $this->delivery_status : $count->shownAs($this->loadMissing('items'))->deliveryStatus();
    }

    /**
     * The case that speaks for the order: one still open, else the latest
     * that went through — never one refused or withdrawn.
     */
    protected function standingCase(): ?OrderReturn
    {
        $cases = OrderReturn::query()
            ->where('order_id', $this->id)
            ->orderByDesc('id')
            ->get(['id', 'case_type', 'status', 'exchange_order_id']);

        return $cases->first(fn (OrderReturn $case) => ! $case->status->isTerminal())
            ?? $cases->first(fn (OrderReturn $case) => in_array($case->status, [ReturnStatus::Completed, ReturnStatus::Refunded], true));
    }

    public function referencePrefix(): ReferencePrefix
    {
        return ReferencePrefix::Order;
    }

    /**
     * What fraud protection worked out about it (D47), once it has looked.
     *
     * @return HasOne<OrderRiskAssessment, $this>
     */
    public function riskAssessment(): HasOne
    {
        return $this->hasOne(OrderRiskAssessment::class);
    }

    /**
     * @return BelongsTo<BusinessAccount, $this>
     */
    public function businessAccount(): BelongsTo
    {
        return $this->belongsTo(BusinessAccount::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function placedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'placed_by');
    }

    /**
     * The partner website a website order was placed on (§17).
     *
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class)->withoutGlobalScope(Website::WITHOUT_MANUAL_CHANNEL);
    }

    /**
     * The website's customer who placed it. What the order says about them is
     * its own snapshot; this is the live record, for the shop's customer list.
     *
     * @return BelongsTo<WebsiteCustomer, $this>
     */
    public function websiteCustomer(): BelongsTo
    {
        return $this->belongsTo(WebsiteCustomer::class);
    }

    /**
     * @return BelongsTo<Cart, $this>
     */
    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /**
     * The Platform fee it was paid under (D140), kept once it is paid. While it awaits
     * payment, and on one paid before there was a fee, there is none: ask
     * {@see PlatformFeeTerms} what the order is under. Never on an exchange or a
     * delivery of the Partner's own stock.
     *
     * @return HasOne<PlatformFee, $this>
     */
    public function platformFee(): HasOne
    {
        return $this->hasOne(PlatformFee::class);
    }

    /**
     * The Platform fee as every page lists it among a wholesale order's charges, with the
     * rate it was worked out at (D140); null when there is none, which is not listed.
     *
     * @return array{percent: string, amount: array{amount: string, currency: string, formatted: string}}|null
     */
    public function platformFeeLine(): ?array
    {
        return $this->platform_fee->isPositive() && $this->platformFee !== null
            ? ['percent' => PlatformFeeRates::shown($this->platformFee->percent), 'amount' => $this->platform_fee->jsonSerialize()]
            : null;
    }

    /**
     * The Partner's profit on this Storefront order, once it has one.
     *
     * @return HasOne<PartnerStorefrontProfit, $this>
     */
    public function storefrontProfit(): HasOne
    {
        return $this->hasOne(PartnerStorefrontProfit::class);
    }

    /**
     * Whether Banij's share of this order has been collected from the Partner's
     * Wallet — only a Store Order paid to the Partner's own gateway has one (D36).
     *
     * @return HasOne<OrderReceivableCollection, $this>
     */
    public function receivableCollection(): HasOne
    {
        return $this->hasOne(OrderReceivableCollection::class);
    }

    /**
     * The order's effective lines: every line no applied revision has
     * superseded (D38). For an order never revised, every line it has.
     *
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->whereNull('superseded_by_revision_id')->orderBy('line_number');
    }

    /**
     * Every line the order has ever had, superseded ones included, oldest
     * first — the history a revision never erases (D38).
     *
     * @return HasMany<OrderItem, $this>
     */
    public function allItems(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('line_number');
    }

    /**
     * Every applied revision, oldest first (D38). The last one is the order as
     * it now stands; with none, the order is as it was placed.
     *
     * @return HasMany<OrderRevision, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany(OrderRevision::class)->orderBy('revision_number');
    }

    /**
     * Every shipment raised for this order, oldest first (Advanced Order
     * Management batch, Commit 5) -- more than one when a failed delivery is
     * retried through a fresh shipment rather than the same one.
     *
     * @return HasMany<Shipment, $this>
     */
    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class)->orderBy('id');
    }

    /**
     * Every printing of this order's invoice and shipping label, newest first.
     *
     * @return HasMany<OrderPrint, $this>
     */
    public function prints(): HasMany
    {
        return $this->hasMany(OrderPrint::class)->orderByDesc('printed_at')->orderByDesc('id');
    }

    /**
     * Staff notes on this order, newest first (P6-7). Never shown outside the
     * platform's own staff.
     *
     * @return HasMany<OrderNote, $this>
     */
    public function notes(): HasMany
    {
        return $this->hasMany(OrderNote::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * Every recorded status change, oldest first (§18.3).
     *
     * @return HasMany<OrderStatusChange, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusChange::class)->orderBy('id');
    }

    /**
     * Every recorded fulfilment-status change, oldest first.
     *
     * @return HasMany<OrderFulfillmentStatusChange, $this>
     */
    public function fulfillmentStatusHistory(): HasMany
    {
        return $this->hasMany(OrderFulfillmentStatusChange::class)->orderBy('id');
    }

    /**
     * Every recorded delivery-status change, oldest first.
     *
     * @return HasMany<OrderDeliveryStatusChange, $this>
     */
    public function deliveryStatusHistory(): HasMany
    {
        return $this->hasMany(OrderDeliveryStatusChange::class)->orderBy('id');
    }

    /**
     * Every recorded courier-status change, oldest first.
     *
     * @return HasMany<OrderCourierStatusChange, $this>
     */
    public function courierStatusHistory(): HasMany
    {
        return $this->hasMany(OrderCourierStatusChange::class)->orderBy('id');
    }

    /**
     * Whether the area's rate set this order's delivery to zero on purpose
     * ("Free delivery"), as against an order with no delivery snapshot at all.
     */
    public function hasFreeDelivery(): bool
    {
        return $this->delivery_area !== null && $this->delivery->isZero();
    }

    /**
     * The payment a gateway takes for this order: its own, or, for an exchange's
     * replacement, the newest payment for what its customer owes on the
     * exchange (D35, amended 2027-01-16). A replacement's own payment column
     * is never written, so the exchange's payment is found through its case.
     */
    public function gatewayPayment(): ?Payment
    {
        if ($this->payment_id !== null) {
            return Payment::query()->find($this->payment_id);
        }

        if ($this->source !== OrderSource::Exchange || $this->exchange_return_id === null) {
            return null;
        }

        return Payment::query()
            ->where('purpose', PaymentPurpose::ExchangeDifference->value)
            ->where('payable_type', (new OrderReturn)->getMorphClass())
            ->where('payable_id', $this->exchange_return_id)
            ->latest('id')
            ->first();
    }

    /**
     * The order a gateway payment is for: the one that names it, or, for what a
     * customer pays on an exchange, its replacement (D35, amended 2027-01-16),
     * whose own payment column is never written.
     */
    public static function forGatewayPayment(Payment $payment): ?self
    {
        $order = self::query()->where('payment_id', $payment->id)->first();

        if ($order !== null || $payment->purpose !== PaymentPurpose::ExchangeDifference
            || $payment->payable_type !== (new OrderReturn)->getMorphClass()) {
            return $order;
        }

        return self::query()
            ->where('source', OrderSource::Exchange)
            ->where('exchange_return_id', $payment->payable_id)
            ->first();
    }

    /**
     * Whether the shop's customer pays this order's gateway payment themselves:
     * a storefront order, or an exchange's replacement (D12; D35, amended
     * 2027-01-16). The gateway is told who they are, never who runs the shop.
     */
    public function isPaidByItsCustomer(): bool
    {
        return $this->source === OrderSource::Website || $this->source === OrderSource::Exchange;
    }

    /**
     * Whether the order is waiting for a payment through a gateway: waiting for
     * its own payment, or, for an exchange's replacement, for what its customer
     * pays online for an exchange that is still going ahead (D35, amended
     * 2027-01-16).
     */
    public function awaitsPayment(): bool
    {
        if ($this->status === OrderStatus::PaymentPending) {
            return true;
        }

        return $this->source === OrderSource::Exchange
            && $this->exchange_return_id !== null
            && $this->status !== OrderStatus::Cancelled
            && OrderReturn::query()
                ->whereKey($this->exchange_return_id)
                ->where('exchange_payment_method', ExchangePaymentMethod::Online->value)
                ->where('exchange_difference_state', 'collection_pending')
                ->whereNotIn('status', OrderReturn::CALLED_OFF)
                ->exists();
    }

    /**
     * Whether staff have it on hold, with what it set aside kept for it
     * ({@see HoldOrder}). The time its customer has to pay for or confirm it stands
     * still until staff let it go on (2026-12-27).
     */
    public function isOnHold(): bool
    {
        return $this->stage === OrderStage::OnHold && $this->held_at !== null;
    }

    /**
     * Whether its money arrived after it was cancelled, and so bought nothing (D146). Not
     * one held once it was paid and cancelled later: that one had been paid in time.
     */
    public function paidTooLate(): bool
    {
        return $this->cancelled_at !== null
            && $this->payment?->completed_at?->greaterThanOrEqualTo($this->cancelled_at) === true;
    }

    /**
     * The step it is at, or was at when a hold stopped it: Confirmed for one held
     * without its step, by fraud protection or before steps were remembered (D50).
     */
    public function stepBeforeHold(): OrderStatus
    {
        // Only a storefront order is held on its own status; any other keeps it.
        if ($this->status !== OrderStatus::OnHold) {
            return $this->status;
        }

        return OrderStatus::tryFrom((string) ($this->hold_resume['value'] ?? '')) ?? OrderStatus::Confirmed;
    }

    /**
     * Whether this order is paid on delivery rather than through a gateway.
     *
     * A cash-on-delivery order records its payment with no gateway named: the
     * money is collected by whoever hands the parcel over (§28).
     */
    public function isCashOnDelivery(): bool
    {
        return $this->source === OrderSource::Website
            && $this->payment_id !== null
            && ($this->payment?->gateway === null);
    }

    /**
     * Whether a verified online payment, not cash at the door, collects this
     * order: it was placed to be paid through a gateway whose owner was frozen
     * on the payment (D36). Such an order has no cash on delivery to confirm;
     * its payment is the collection. A legacy online payment with no frozen
     * owner is not counted, so its collection is still confirmed as before.
     */
    public function isCollectedByPayment(): bool
    {
        return $this->payment?->gateway !== null && $this->payment->gateway_ownership !== null;
    }

    /**
     * Whether this is the replacement order an exchange sends (D35): not a sale,
     * so no profit, payable or commission follows from it.
     */
    public function isExchange(): bool
    {
        return $this->source === OrderSource::Exchange;
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function originalOrder(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_order_id');
    }

    /**
     * @return BelongsTo<OrderReturn, $this>
     */
    public function exchangeCase(): BelongsTo
    {
        return $this->belongsTo(OrderReturn::class, 'exchange_return_id');
    }

    /**
     * Whether the placing account was Non-Conditional when the order was placed.
     *
     * Says nothing about how the order was charged: an order placed after D34 is
     * paid in full whatever the account's type, so ask
     * {@see usesFullPaymentModel()} before treating the product cost as deferred.
     */
    public function isNonConditional(): bool
    {
        return $this->account_type === AccountType::NonConditional;
    }

    /**
     * Whether this wholesale order was charged the whole total when it was
     * placed (D34). False for an order from before that, which is handled by
     * what it stored and never inferred from the account's current type.
     */
    /**
     * "Send my stock to me": this order ships units of the Partner's own stock
     * to them, and is paid for its delivery charge only (2026-12-15).
     */
    public function shipsPartnerStock(): bool
    {
        return $this->ships_partner_stock === true;
    }

    public function usesFullPaymentModel(): bool
    {
        return $this->wholesale_payment_model === WholesalePaymentModel::Full;
    }

    /**
     * Whether a Non-Conditional wholesale order was paid for in full when it was
     * placed — the wallet charged the whole total, not only the delivery charge.
     *
     * Such an order has nothing left to recover from its COD amount: the
     * reseller bought the goods, so the whole amount collected is theirs.
     */
    public function productCostWasPaid(): bool
    {
        $paid = $this->paidWithOrder();

        return $this->source === OrderSource::ErpWholesale
            && $this->isNonConditional()
            && $paid !== null
            && $paid->currency === $this->total->currency
            && ! $paid->lessThan($this->total);
    }

    /**
     * What the payment the order was placed with comes to: the online payment,
     * with its part paid from the wallet when it has one (D138). Null without a
     * payment.
     */
    public function paidWithOrder(): ?Money
    {
        $payment = $this->payment;

        if ($payment === null) {
            return null;
        }

        $part = $payment->walletPart;

        return $part !== null && $part->status->isSettled() && $part->amount->currency === $payment->amount->currency
            ? $payment->amount->plus($part->amount)
            : $payment->amount;
    }

    /**
     * Move the order along the transition map and record why, in one transaction.
     *
     * The caller has already decided the move is allowed for this order and
     * locked it; this refuses a move the map does not have and writes the move
     * and its history together.
     *
     * A website order's storefront is told in the same transaction (contract
     * §7.1): the delivery is written beside the move and sent once it commits,
     * so no move goes unannounced and none is announced that did not happen.
     */
    public function moveTo(
        OrderStatus $to,
        StatusChange $change,
        OrderStatusChangeSource $source,
        OrderNotificationStatus $notification = OrderNotificationStatus::NotRequired,
    ): OrderStatusChange {
        /** @var OrderStatusChange $entry */
        $entry = $this->transitionWithHistory($to, $change, [
            'source' => $source,
            'notification_status' => $notification,
        ]);

        if ($this->source === OrderSource::Website) {
            app(AnnounceWebsiteOrderStatus::class)->handle($this, $entry);
        }

        // The replacement of an exchange has been sent: the Partner whose case it is is told (D35).
        if ($this->source === OrderSource::Exchange && $to === OrderStatus::Shipped) {
            $sentBy = OrderReturn::query()->where('exchange_order_id', $this->id)->first();

            if ($sentBy !== null) {
                app(AnnounceCaseEvent::class)->exchangeOrder($sentBy, 'exchange_dispatched');
            }
        }

        return $entry;
    }

    /**
     * Move the order's fulfilment status and record why, in one transaction.
     *
     * A separate axis from {@see moveTo()} — see {@see OrderFulfillmentStatus}
     * for why it exists apart from the order's own status.
     */
    public function moveFulfilmentTo(
        OrderFulfillmentStatus $to,
        StatusChange $change,
        OrderStatusChangeSource $source,
    ): OrderFulfillmentStatusChange {
        /** @var OrderFulfillmentStatusChange $entry */
        $entry = $this->transitionWithHistory(
            $to,
            $change,
            ['source' => $source],
            attribute: 'fulfillment_status',
            historyRelation: 'fulfillmentStatusHistory',
        );

        return $entry;
    }

    /**
     * Move the order's delivery status and record why, in one transaction.
     */
    public function moveDeliveryTo(
        OrderDeliveryStatus $to,
        StatusChange $change,
        OrderStatusChangeSource $source,
    ): OrderDeliveryStatusChange {
        /** @var OrderDeliveryStatusChange $entry */
        $entry = $this->transitionWithHistory(
            $to,
            $change,
            ['source' => $source],
            attribute: 'delivery_status',
            historyRelation: 'deliveryStatusHistory',
        );

        return $entry;
    }

    /**
     * Move the order's courier status and record why, in one transaction.
     */
    public function moveCourierTo(
        OrderCourierStatus $to,
        StatusChange $change,
        OrderStatusChangeSource $source,
    ): OrderCourierStatusChange {
        /** @var OrderCourierStatusChange $entry */
        $entry = $this->transitionWithHistory(
            $to,
            $change,
            ['source' => $source],
            attribute: 'courier_status',
            historyRelation: 'courierStatusHistory',
        );

        return $entry;
    }

    /**
     * Record the status an order was created in.
     */
    public function recordPlacement(
        StatusChange $change,
        OrderStatusChangeSource $source,
        OrderNotificationStatus $notification = OrderNotificationStatus::NotRequired,
    ): OrderStatusChange {
        /** @var OrderStatusChange $entry */
        $entry = $this->recordStatusChange(null, $this->status, $change, [
            'source' => $source,
            'notification_status' => $notification,
        ]);

        return $entry;
    }
}
