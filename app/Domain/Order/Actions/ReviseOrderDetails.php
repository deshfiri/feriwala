<?php

namespace App\Domain\Order\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Location\Queries\AddressDirectory;
use App\Domain\Order\Data\OrderDetailsRevision;
use App\Domain\Order\Data\RecalculatedDelivery;
use App\Domain\Order\Data\RevisableOrderState;
use App\Domain\Order\Enums\OrderRevisionSection;
use App\Domain\Order\Enums\OrderRevisionStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\RevisionCourierConsequence;
use App\Domain\Order\Enums\RevisionPaymentConsequence;
use App\Domain\Order\Enums\StoreOrderStep;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Queries\DeliveryAfterChange;
use App\Domain\Order\Queries\OrderRevisionEligibility;
use App\Models\User;
use App\Support\Concurrency\DistributedLock;
use App\Support\Concurrency\Exceptions\LockTimeout;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;

/**
 * Correct who an order is for and where it goes — the customer's name, phone
 * and email, the delivery and billing addresses, the customer's note — through
 * one applied, append-only revision (D38).
 *
 * Nothing here changes what the order costs. An address that would change its
 * delivery charge (D161) is refused: Edit order ({@see AmendOrder},
 * {@see AmendWholesaleOrder}) shows the new total first. Only the fields an
 * order already has may be corrected; none is added, and no identity field
 * (customer id, guest flag, area id) is ever reachable.
 *
 * Under a lock on the order, in one transaction: the order is locked again,
 * held to the revision the staff saw (anything since is `revision_changed`),
 * checked against the state rules, the revision is written with the order
 * before and after, and the order is updated to exactly that — which the
 * database itself verifies. The same request twice applies once.
 */
class ReviseOrderDetails
{
    /** Customer fields a revision may correct, whichever shape the order keeps them in. */
    public const CUSTOMER_FIELDS = ['name', 'contact_name', 'mobile', 'phone', 'email', 'business_name'];

    /**
     * Address fields a revision may correct as text. The country is not among
     * them; the delivery area is chosen from the list ({@see self::AREA}).
     */
    public const ADDRESS_FIELDS = [
        'contact_name', 'contact_mobile', 'name', 'mobile', 'phone',
        'line1', 'line2', 'line_1', 'line_2', 'detailed_address', 'landmark',
        'area', 'union', 'upazila', 'city', 'district', 'division', 'postcode',
    ];

    /**
     * The delivery area, chosen District → Area as at the shop's checkout. It
     * also sets the address's district and area names (`district`, `city`),
     * the way the checkout does, and is what a courier booking reads.
     */
    public const AREA = 'area_id';

    /**
     * The shop's address format: fields an address may be given even when it
     * was saved without them, so every order can be edited the same way.
     */
    public const SHOP_ADDRESS_FIELDS = ['name', 'mobile', 'line1', 'city', 'district'];

    /** Customer fields that may be added when the order was saved without them. */
    public const SHOP_CUSTOMER_FIELDS = ['email'];

    public const MINIMUM_REASON = 10;

    /**
     * What an order must keep filled in, however it is edited: the customer's
     * name and mobile number, and where it goes. Each group is satisfied by any
     * one of its fields; a group the order never had is not asked for, so an
     * older order can still be corrected elsewhere. Keyed by the refusal.
     *
     * @var array<string, array<string, list<string>>>
     */
    public const REQUIRED = [
        'customer' => [
            'name_required' => ['name', 'contact_name', 'business_name'],
            'mobile_required' => ['mobile', 'phone'],
        ],
        'shipping_address' => [
            'address_required' => ['line1', 'line_1', 'detailed_address'],
            'name_required' => ['name', 'contact_name'],
            'mobile_required' => ['mobile', 'contact_mobile', 'phone'],
        ],
    ];

    public function __construct(
        protected DatabaseManager $database,
        protected DistributedLock $lock,
        protected OrderRevisionEligibility $eligibility,
        protected RecordAuditLog $audit,
        protected AddressDirectory $directory,
        protected DeliveryAfterChange $deliveryAfter,
    ) {}

    /**
     * @throws AuthorizationException when the actor may not change a part they changed
     * @throws OrderRevisionRefused
     */
    public function handle(User $actor, Order $order, OrderDetailsRevision $request): OrderRevision
    {
        return $this->run($actor, $order, $request, byAccount: false);
    }

    /**
     * The same correction made by the business that owns the order, from its
     * own panel: only before the order reaches processing, and only the
     * customer's details, the addresses and the note — never what it costs.
     *
     * The caller has already found the order through the actor's own account;
     * nothing here looks one up. Staff permissions are not consulted (a
     * business identity holds none); the window is the rule instead, checked
     * again under the lock so an order that moved on meanwhile is refused.
     *
     * @throws OrderRevisionRefused
     */
    public function handleForAccount(User $actor, Order $order, OrderDetailsRevision $request): OrderRevision
    {
        return $this->run($actor, $order, $request, byAccount: true);
    }

    /**
     * Whether the business that owns `$order` may still correct its details:
     * a Storefront order, or its own wholesale order (D68), that has not
     * reached processing.
     */
    public static function accountMayRevise(Order $order): bool
    {
        return in_array($order->source, [OrderSource::Website, OrderSource::Exchange, OrderSource::ErpWholesale], true)
            && in_array(StoreOrderStep::for($order->status), [StoreOrderStep::Pending, StoreOrderStep::Confirmed], true)
            && $order->status !== OrderStatus::Draft;
    }

    /**
     * @throws AuthorizationException
     * @throws OrderRevisionRefused
     */
    protected function run(User $actor, Order $order, OrderDetailsRevision $request, bool $byAccount): OrderRevision
    {
        if (mb_strlen(trim($request->reason)) < self::MINIMUM_REASON) {
            throw OrderRevisionRefused::because('reason_required', 'reason');
        }

        try {
            return $this->lock->run(
                key: 'order-revision:'.$order->id,
                callback: fn () => $this->apply($actor, $order, $request, $byAccount),
                ttlSeconds: 30,
                waitSeconds: 10,
            );
        } catch (LockTimeout) {
            throw OrderRevisionRefused::busy();
        } catch (UniqueConstraintViolationException) {
            // The same request, racing itself: the one that won is the answer.
            return OrderRevision::query()->where('idempotency_key', $this->key($order, $request))->firstOr(
                fn () => throw OrderRevisionRefused::changed(),
            );
        }
    }

    protected function apply(User $actor, Order $order, OrderDetailsRevision $request, bool $byAccount): OrderRevision
    {
        return $this->database->transaction(function () use ($actor, $order, $request, $byAccount): OrderRevision {
            /** @var Order $locked */
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            $existing = OrderRevision::query()->where('idempotency_key', $this->key($locked, $request))->first();

            if ($existing !== null) {
                return $existing;
            }

            if ($locked->revision_number !== $request->baseRevision) {
                throw OrderRevisionRefused::changed();
            }

            $blocker = $this->eligibility->blocker($locked);

            if ($blocker !== null) {
                throw OrderRevisionRefused::because($blocker);
            }

            if ($byAccount && ! self::accountMayRevise($locked)) {
                throw OrderRevisionRefused::because('account_window_closed');
            }

            $before = RevisableOrderState::current($locked);

            $changes = array_filter([
                'customer' => $this->corrected($before['customer'] ?? null, $request->customer, self::CUSTOMER_FIELDS),
                'shipping_address' => $this->corrected($before['shipping_address'] ?? null, $request->shippingAddress, self::ADDRESS_FIELDS),
                'billing_address' => $this->corrected($before['billing_address'] ?? null, $request->billingAddress, self::ADDRESS_FIELDS),
            ], fn (?array $value) => $value !== null);
            $delivery = $request->shippingAddress === [] || ! isset($changes['shipping_address'])
                ? null
                : $this->sameCharge($locked, $changes['shipping_address']);
            $after = RevisableOrderState::with($before, [...$changes, ...($delivery?->columns() ?? [])]);

            $changed = RevisableOrderState::changedColumns($before, $after);
            $this->assertRequiredKept($after, $changed);
            $noteBefore = $locked->customer_note;
            $noteAfter = $request->noteGiven ? $this->clean($request->customerNote) : $noteBefore;
            $noteChanged = $noteAfter !== $noteBefore;

            if ($changed === [] && ! $noteChanged) {
                throw OrderRevisionRefused::nothingChanged();
            }

            $sections = $this->sections($changed, $noteChanged);

            if (! $byAccount) {
                $this->authorize($actor, $sections);
            }

            $now = CarbonImmutable::now();
            $total = $locked->total;

            $revision = OrderRevision::create([
                'order_id' => $locked->id,
                'revision_number' => $locked->revision_number + 1,
                'status' => OrderRevisionStatus::Applied,
                'sections' => array_map(fn (OrderRevisionSection $section) => $section->value, $sections),
                'requested_by' => $actor->id,
                'applied_by' => $actor->id,
                'made_by' => $byAccount ? AmendWholesaleOrder::BY_PARTNER : AmendWholesaleOrder::BY_STAFF,
                'reason' => trim($request->reason),
                // A note for staff, written by staff: never by the business.
                'internal_note' => $byAccount ? null : $this->clean($request->internalNote),
                'before_snapshot' => ['order' => $before, 'customer_note' => $noteBefore, 'lines' => $this->lines($locked)],
                'requested_snapshot' => $request->toSnapshot(),
                'final_snapshot' => [
                    'order' => $after, 'customer_note' => $noteAfter, 'lines' => $this->lines($locked),
                    ...($delivery === null ? [] : ['delivery_charge' => $delivery->breakdown]),
                ],
                'currency_code' => $total->currency->value,
                'total_before' => $total,
                'total_after' => $total,
                'total_difference' => $total->minus($total),
                'stock_difference' => [],
                'payment_consequence' => RevisionPaymentConsequence::None,
                'courier_consequence' => RevisionCourierConsequence::NotBooked,
                'fingerprint' => hash('sha256', json_encode([$after, $noteAfter], JSON_THROW_ON_ERROR)),
                'idempotency_key' => $this->key($locked, $request),
                'requested_at' => $now,
                'applied_at' => $now,
            ]);

            $attributes = RevisableOrderState::attributes($after, $total->currency->value);

            $locked->forceFill([
                ...array_intersect_key($attributes, array_flip($changed)),
                'customer_note' => $noteAfter,
                'revision_number' => $revision->revision_number,
            ])->save();

            $this->audit->handle(new AuditEntry(
                action: 'order.revised',
                actorId: $actor->id,
                auditableType: Order::class,
                auditableId: $locked->id,
                // References and what changed — never the customer's name,
                // phone, email or address themselves.
                before: ['reference' => $locked->reference, 'revision_number' => $revision->revision_number - 1],
                after: [
                    'reference' => $locked->reference,
                    'revision' => $revision->public_id,
                    'revision_number' => $revision->revision_number,
                    'sections' => $revision->sections,
                    'fields' => [...$changed, ...($noteChanged ? ['customer_note'] : [])],
                    'total_difference' => '0.00',
                    'payment_consequence' => $revision->payment_consequence->value,
                    'courier_consequence' => $revision->courier_consequence->value,
                ],
                reason: $revision->reason,
                accountId: $locked->business_account_id,
                module: 'order',
                isSensitive: true,
            ));

            return $revision;
        });
    }

    /**
     * How the order's delivery is priced at the corrected address, where that
     * comes to the same; null where it is not priced by the address.
     *
     * @param  array<string, mixed>  $address
     *
     * @throws OrderRevisionRefused when it comes to something else
     */
    protected function sameCharge(Order $order, array $address): ?RecalculatedDelivery
    {
        $wholesale = $order->source === OrderSource::ErpWholesale;
        $again = $wholesale
            ? $this->deliveryAfter->for($order, $address)
            : $this->deliveryAfter->forStorefrontAddress($order, $address);

        if ($again === null || $again->amount->equals($order->delivery)) {
            return $again;
        }

        throw OrderRevisionRefused::because($wholesale && $order->status === OrderStatus::PaymentPending ? 'delivery_unpaid' : 'delivery_changes');
    }

    /**
     * Refuses an edit that leaves the customer's name or mobile number, or the
     * delivery address, empty. Only the parts being edited are checked.
     *
     * @param  array<string, mixed>  $after
     * @param  list<string>  $changed
     *
     * @throws OrderRevisionRefused
     */
    public function assertRequiredKept(array $after, array $changed): void
    {
        foreach (self::REQUIRED as $section => $groups) {
            $values = $after[$section] ?? null;

            if (! in_array($section, $changed, true) || ! is_array($values)) {
                continue;
            }

            foreach ($groups as $refusal => $fields) {
                $present = array_values(array_filter($fields, fn (string $field) => array_key_exists($field, $values)));

                if ($present === []) {
                    continue;
                }

                $filled = array_filter($present, fn (string $field) => is_scalar($values[$field]) && trim((string) $values[$field]) !== '');

                if ($filled === []) {
                    throw OrderRevisionRefused::because($refusal, "{$section}.{$present[0]}");
                }
            }
        }
    }

    /**
     * The snapshot with only the allowed fields it already has replaced.
     *
     * @param  array<string, mixed>|null  $current
     * @param  array<string, string|null>  $requested
     * @param  list<string>  $allowed
     * @return array<string, mixed>|null null when the order has no such snapshot
     */
    public function corrected(?array $current, array $requested, array $allowed): ?array
    {
        if ($current === null) {
            return null;
        }

        $isAddress = $allowed === self::ADDRESS_FIELDS;
        $addable = $isAddress ? self::SHOP_ADDRESS_FIELDS : ($allowed === self::CUSTOMER_FIELDS ? self::SHOP_CUSTOMER_FIELDS : []);

        foreach ($requested as $field => $value) {
            if (in_array($field, $allowed, true) && (array_key_exists($field, $current) || in_array($field, $addable, true))) {
                $current[$field] = $this->clean($value);
            }
        }

        // A chosen area wins over district and area names typed beside it.
        $areaKey = $isAddress ? ($requested[self::AREA] ?? null) : null;
        $area = is_string($areaKey) && $areaKey !== '' && $areaKey !== ($current[self::AREA] ?? null)
            ? $this->directory->find($areaKey)
            : null;

        if ($area !== null) {
            $current[self::AREA] = $area->area_key;
            $current['city'] = $area->name_en;
            $current['district'] = $area->district->name_en ?? ($current['district'] ?? null);

            // The words of the place it was at before go too: left beside the new
            // area, the order, its label and the courier would read two places.
            foreach (['area', 'union', 'upazila'] as $word) {
                if (array_key_exists($word, $current)) {
                    $current[$word] = null;
                }
            }

            if (array_key_exists('division', $current)) {
                $current['division'] = $area->addressDistrict->division_en ?? $current['division'];
            }
        }

        return $current;
    }

    /**
     * @param  list<string>  $changed
     * @return list<OrderRevisionSection>
     */
    protected function sections(array $changed, bool $noteChanged): array
    {
        $sections = [];

        if (in_array('customer', $changed, true)) {
            $sections[] = OrderRevisionSection::Customer;
        }

        if (array_intersect(['shipping_address', 'billing_address'], $changed) !== []) {
            $sections[] = OrderRevisionSection::Addresses;
        }

        if ($noteChanged) {
            $sections[] = OrderRevisionSection::Note;
        }

        return $sections;
    }

    /**
     * Each part changed needs its own permission; the customer's note belongs
     * with the customer's details.
     *
     * @param  list<OrderRevisionSection>  $sections
     *
     * @throws AuthorizationException
     */
    protected function authorize(User $actor, array $sections): void
    {
        foreach ($sections as $section) {
            $action = $section->permission() ?? PermissionAction::EditCustomer;

            Gate::forUser($actor)->authorize(PermissionCatalogue::name(PermissionModule::Order, $action));
        }
    }

    /**
     * The effective lines as they stand: a revision of the details leaves them
     * exactly so, before and after.
     *
     * @return list<array<string, mixed>>
     */
    protected function lines(Order $order): array
    {
        return array_values($order->items()->get()->map(fn (OrderItem $item) => [
            'id' => $item->public_id,
            'sku' => $item->sku,
            'quantity' => $item->quantity,
            'unit_price' => $item->unit_price->toDecimal(),
            'line_total' => $item->line_total->toDecimal(),
        ])->all());
    }

    protected function key(Order $order, OrderDetailsRevision $request): string
    {
        return 'order-revision:'.$order->public_id.':'.$request->idempotencyKey;
    }

    public function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
