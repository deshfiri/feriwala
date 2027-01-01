<?php

namespace App\Domain\Order\Actions\Concerns;

use App\Domain\Access\Data\SensitiveActionRequest;
use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Exceptions\SensitiveActionRefused;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Access\SensitiveActionGuard;
use App\Domain\Order\Actions\AmendOrder;
use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Data\AmendedLine;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Enums\OrderRevisionSection;
use App\Domain\Order\Enums\RevisionAdjustmentKind;
use App\Domain\Order\Enums\RevisionLineChange;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Order\Models\OrderRevisionAdjustment;
use App\Domain\Order\Models\OrderRevisionLine;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

/**
 * How an amendment is written down, whichever kind of order it changes: which
 * parts it touched and the permission each needs, its lines before and after,
 * and every entry it caused. Shared by the storefront editor
 * ({@see AmendOrder}) and the wholesale one ({@see AmendWholesaleOrder}).
 *
 * @property-read SensitiveActionGuard $guard
 */
trait RecordsOrderAmendment
{
    /**
     * @param  array{item: OrderItem|null, line: AmendedLine|null, change: RevisionLineChange|null, sku: string}  $entry
     */
    protected function recordLine(OrderRevision $revision, array $entry, ?OrderItem $new): void
    {
        $previous = $entry['item'];
        $line = $entry['line'];

        OrderRevisionLine::create([
            'order_revision_id' => $revision->id,
            'change' => $entry['change'],
            'previous_order_item_id' => $previous?->id,
            'new_order_item_id' => $new?->id,
            'sku' => Str::limit($entry['sku'], 61),
            'product_name' => Str::limit($previous->product_name ?? $line?->product->name ?? $entry['sku'], 157),
            'variant_label' => $previous->variant_label ?? $new->variant_label ?? null,
            'quantity_before' => $previous?->quantity,
            'quantity_after' => $line?->quantity,
            'currency_code' => $revision->currency_code,
            'unit_price_before' => $previous?->unit_price,
            'unit_price_after' => $line?->unitPrice,
            'line_total_before' => $previous?->line_total,
            'line_total_after' => $line?->total(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $detail
     */
    protected function adjust(OrderRevision $revision, RevisionAdjustmentKind $kind, ?Money $amount, ?string $direction, ?Model $subject, array $detail): void
    {
        OrderRevisionAdjustment::create([
            'order_revision_id' => $revision->id,
            'kind' => $kind,
            'currency_code' => $amount?->currency->value,
            'amount' => $amount,
            'direction' => $direction,
            'subject_type' => $subject === null ? null : $subject::class,
            'subject_id' => $subject?->getKey(),
            'reference' => $subject?->getAttribute('public_id'),
            'detail' => $detail,
        ]);
    }

    /**
     * @param  list<string>  $changed
     * @param  list<array{item: OrderItem|null, line: AmendedLine|null, change: RevisionLineChange|null, sku: string}>  $lineChanges
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  list<array{id: string|null, sku: string|null, quantity: int, unit_price: string|null}>|null  $requested  the lines as they were sent
     * @return list<OrderRevisionSection>
     */
    protected function sections(array $changed, bool $noteChanged, array $lineChanges, array $before, array $after, ?array $requested): array
    {
        $sections = [];

        if (in_array('customer', $changed, true)) {
            $sections[] = OrderRevisionSection::Customer;
        }

        if (array_intersect(['shipping_address', 'billing_address'], $changed) !== []) {
            $sections[] = OrderRevisionSection::Addresses;
        }

        $kinds = array_map(fn (array $entry) => $entry['change'], $lineChanges);

        if (array_intersect(array_map(fn (?RevisionLineChange $change) => $change?->value, $kinds), ['added', 'removed', 'quantity_changed']) !== []) {
            $sections[] = OrderRevisionSection::Items;
        }

        $repriced = array_filter($lineChanges, fn (array $entry) => $entry['item'] !== null && $entry['line'] !== null && ! $entry['item']->unit_price->equals($entry['line']->unitPrice));

        // A price typed on a product being added is a price set by hand too.
        $typed = array_filter($requested ?? [], fn (array $line) => $line['id'] === null && $line['unit_price'] !== null);

        if ($repriced !== []
            || $typed !== []
            || ($before['discount'] ?? null) !== ($after['discount'] ?? null)
            || ($before['extra_charge'] ?? null) !== ($after['extra_charge'] ?? null)
            || ($before['extra_charge_label'] ?? null) !== ($after['extra_charge_label'] ?? null)) {
            $sections[] = OrderRevisionSection::Pricing;
        }

        if (($before['delivery'] ?? null) !== ($after['delivery'] ?? null)) {
            $sections[] = OrderRevisionSection::Delivery;
        }

        if ($noteChanged) {
            $sections[] = OrderRevisionSection::Note;
        }

        if ($sections === [] && $lineChanges !== []) {
            // Only a line's tax or discount share moved, from another change.
            $sections[] = OrderRevisionSection::Pricing;
        }

        return $sections;
    }

    /**
     * Each part changed needs its own permission. A change to what something
     * costs is a financial correction: a confirmed password and two-factor. A
     * delivery charge that only followed the quantity or the address (D161) is
     * the server's figure, not theirs, and asks for neither.
     *
     * @param  list<OrderRevisionSection>  $sections
     *
     * @throws AuthorizationException
     */
    protected function authorize(User $actor, array $sections, OrderAmendment $request, bool $preview): void
    {
        if ($request->delivery === null) {
            $sections = array_values(array_filter($sections, fn (OrderRevisionSection $section) => $section !== OrderRevisionSection::Delivery));
        }

        foreach ($sections as $section) {
            Gate::forUser($actor)->authorize(PermissionCatalogue::name(PermissionModule::Order, $section->permission() ?? PermissionAction::EditCustomer));
        }

        $financial = array_intersect(array_map(fn (OrderRevisionSection $section) => $section->value, $sections), ['pricing', 'delivery', 'payment_method']) !== [];

        if (! $financial || $preview) {
            return;
        }

        try {
            $this->guard->authorize($actor, new SensitiveActionRequest(
                module: PermissionModule::Order,
                action: PermissionAction::ReviseFinancials,
                reason: trim($request->details->reason),
                passwordConfirmed: $request->passwordConfirmed,
                twoFactorEnabled: $request->twoFactorEnabled,
            ));
        } catch (SensitiveActionRefused $refused) {
            throw new OrderRevisionRefused('confirmation_required', $refused->getMessage(), 'password');
        }
    }

    /**
     * @param  list<array{item: OrderItem|null, line: AmendedLine|null, change: RevisionLineChange|null, sku: string}>  $entries
     * @return list<array{sku: string, before: int, after: int}>
     */
    protected function stockDifference(array $entries): array
    {
        $difference = [];

        foreach ($entries as $entry) {
            if ($entry['change'] === null) {
                continue;
            }

            $before = $entry['item']->quantity ?? 0;
            $after = $entry['line']->quantity ?? 0;

            if ($before !== $after) {
                $difference[] = ['sku' => $entry['sku'], 'before' => $before, 'after' => $after];
            }
        }

        return $difference;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function lineSnapshot(Order $order): array
    {
        return array_values($order->items()->get()->map(fn (OrderItem $item) => [
            'id' => $item->public_id,
            'sku' => $item->sku,
            'quantity' => $item->quantity,
            'unit_price' => $item->unit_price->toDecimal(),
            'line_total' => $item->line_total->toDecimal(),
        ])->all());
    }

    /** The delivery charge the order had before the change. */
    protected function deliveryBefore(OrderRevision $revision): Money
    {
        return Money::fromDecimal((string) $revision->before_snapshot['order']['delivery'], Currency::from($revision->currency_code));
    }

    protected function amount(?string $value, Currency $currency, string $field): ?Money
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return DecimalAmount::parse($value, $currency);
        } catch (Throwable) {
            throw OrderRevisionRefused::because('amount_invalid', $field);
        }
    }

    protected function key(Order $order, OrderAmendment $request): string
    {
        return 'order-revision:'.$order->public_id.':'.$request->details->idempotencyKey;
    }
}
