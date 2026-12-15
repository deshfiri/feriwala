<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Courier\Actions\IssueShipmentLabel;
use App\Domain\Courier\Enums\ShipmentLabelSize;
use App\Domain\Courier\Exceptions\ShipmentLabelRefused;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Courier\Models\ShipmentLabel;
use App\Domain\Order\Actions\AdvanceOrdersInBulk;
use App\Domain\Order\Actions\RecordDeliveryOutcomesInBulk;
use App\Domain\Order\Actions\RecordOrderPrints;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderStepAction;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderPrint;
use App\Domain\Order\Queries\OrderInvoiceDocument;
use App\Http\Controllers\Concerns\RendersShipmentLabels;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Feedback\BulkActionToast;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * What the order list does to many selected orders at once (§18.4): take the
 * same named step, print their invoices, and print their shipping labels.
 *
 * Every order is still checked on its own — a step through its own workflow,
 * a label through its own snapshot — and each one refused says why.
 */
class OrderBulkController extends Controller
{
    use RendersShipmentLabels;

    /** US Letter is the size invoices print at; A4 for anyone on A4 paper. */
    public const INVOICE_SIZES = ['letter', 'a4'];

    /**
     * The same step for every selected order. Reading the list is enough to
     * ask; each order answers to `order.edit` on its own.
     */
    public function advance(Request $request, AdvanceOrdersInBulk $bulk): RedirectResponse
    {
        $actor = $this->actor($request);

        Gate::forUser($actor)->authorize('viewAny', Order::class);

        $validated = $request->validate([
            // Each order with the step the list showed as its next (`steps`), or,
            // as before, one step for all (`step`). Either way only a next step moves.
            'steps' => ['required_without:step', 'array', 'min:1', 'max:'.AdvanceOrdersInBulk::LIMIT],
            'steps.*' => [Rule::enum(OrderStepAction::class)],
            'orders' => ['required_without:steps', 'array', 'min:1', 'max:'.AdvanceOrdersInBulk::LIMIT],
            'orders.*' => ['required', 'string', 'size:26'],
            'step' => ['required_without:steps', Rule::enum(OrderStepAction::class)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        if (isset($validated['steps'])) {
            $steps = [];

            foreach ($validated['steps'] as $id => $value) {
                abort_unless(is_string($id) && strlen($id) === 26, 422);
                $steps[$id] = OrderStepAction::from((string) $value);
            }

            $result = $bulk->each($actor, $steps, $validated['note'] ?? null);
        } else {
            $step = OrderStepAction::from($validated['step']);
            $steps = [$step];
            $result = $bulk->handle($actor, array_values($validated['orders']), $step, $validated['note'] ?? null);
        }

        // Named by its stage, as the button was; mixed steps have no one name.
        $stages = array_values(array_unique(array_map(fn (OrderStepAction $step) => $step->stage()->label(), $steps)));

        return count($stages) === 1
            ? $this->told('orders.admin.bulk.moved', $result, ['step' => $stages[0]])
            : $this->told('orders.admin.bulk.moved_on', $result);
    }

    /**
     * The same delivery outcome for every selected order (D60). Each order is
     * recorded on its own and answers to `order.edit` on its own.
     */
    public function delivery(Request $request, RecordDeliveryOutcomesInBulk $bulk): RedirectResponse
    {
        $actor = $this->actor($request);

        Gate::forUser($actor)->authorize('viewAny', Order::class);

        $validated = $request->validate([
            'orders' => ['required', 'array', 'min:1', 'max:'.RecordDeliveryOutcomesInBulk::LIMIT],
            'orders.*' => ['required', 'string', 'size:26'],
            'outcome' => ['required', Rule::in(array_map(fn (DeliveryOutcome $outcome) => $outcome->value, RecordDeliveryOutcomesInBulk::OUTCOMES))],
            // A parcel coming back always carries the return charge: name who pays it.
            'responsibility' => [
                Rule::requiredIf($request->input('outcome') === DeliveryOutcome::FailedDelivery->value
                    || ($request->input('outcome') === DeliveryOutcome::PartiallyDelivered->value && $request->input('partial_kind') !== 'all')),
                'nullable',
                Rule::in(array_map(fn (ChargeResponsibility $party) => $party->value, self::bulkResponsibilities())),
            ],
            'return_status' => ['nullable', Rule::in([ReturnProgress::Pending->value, ReturnProgress::Confirmed->value])],
            'remarks' => ['nullable', 'string', 'max:2000'],
            // Partially delivered (D55, amended 2026-12-14): kept nothing, or kept it all and paid less.
            'partial_kind' => ['nullable', 'required_if:outcome,'.DeliveryOutcome::PartiallyDelivered->value, Rule::in(['paid_delivery', 'none', 'all'])],
            'amounts' => ['nullable', 'array', 'max:'.RecordDeliveryOutcomesInBulk::LIMIT],
            'amounts.*' => ['nullable', 'string', 'max:20', 'regex:/^\d+(\.\d{1,2})?$/'],
        ]);

        $outcome = DeliveryOutcome::from($validated['outcome']);

        $result = $bulk->handle(
            $actor,
            array_values($validated['orders']),
            $outcome,
            isset($validated['responsibility']) ? ChargeResponsibility::from($validated['responsibility']) : null,
            // A failed delivery always waits for the parcel to come back (D55, amended 2026-12-14).
            $outcome === DeliveryOutcome::FailedDelivery ? ReturnProgress::Pending : (isset($validated['return_status']) ? ReturnProgress::from($validated['return_status']) : null),
            $validated['remarks'] ?? null,
            $validated['partial_kind'] ?? null,
            array_filter((array) ($validated['amounts'] ?? []), fn ($amount) => is_string($amount) && $amount !== ''),
        );

        // Told as the status the orders got (D55): who kept nothing is a failed
        // delivery, and who kept everything but paid less a delivered one.
        $recorded = match (true) {
            $outcome !== DeliveryOutcome::PartiallyDelivered => $outcome,
            ($validated['partial_kind'] ?? null) === 'all' => DeliveryOutcome::Delivered,
            default => DeliveryOutcome::FailedDelivery,
        };

        return $this->told('delivery_outcome.bulk.recorded', $result, ['outcome' => $recorded->label()]);
    }

    /**
     * Who can bear the charges of a bulk outcome: one party for every order,
     * so never a shared split, which is worked out per order.
     *
     * @return list<ChargeResponsibility>
     */
    public static function bulkResponsibilities(): array
    {
        return ChargeResponsibility::CHOSEN;
    }

    /**
     * Books the selected orders that sit in Processing or Packed with no
     * parcel, each with the default courier; the labels come with it.
     */
    public function book(Request $request, AdvanceOrdersInBulk $bulk): RedirectResponse
    {
        $actor = $this->actor($request);

        Gate::forUser($actor)->authorize('viewAny', Order::class);
        Gate::forUser($actor)->authorize('manageShipments', Shipment::class);

        $validated = $request->validate([
            'orders' => ['required', 'array', 'min:1', 'max:'.AdvanceOrdersInBulk::LIMIT],
            'orders.*' => ['required', 'string', 'size:26'],
        ]);

        $result = $bulk->book($actor, array_values($validated['orders']));

        return $this->told('orders.admin.bulk.booked', $result);
    }

    /**
     * Back to the list, with one notification of what was done and, under it,
     * each order that was refused and why.
     *
     * @param  array{changed: int, unchanged: int, refused: list<array{id: string, reference: string, reason: string}>}  $result
     * @param  array<string, string>  $replace
     */
    protected function told(string $words, array $result, array $replace = []): RedirectResponse
    {
        Inertia::flash([
            'toast' => BulkActionToast::make(
                $words,
                $result['changed'],
                $result['unchanged'],
                array_map(fn (array $refusal) => ['name' => $refusal['reference'], 'reason' => $refusal['reason']], $result['refused']),
                $replace,
            ),
            'bulk_result' => $result,
        ]);

        return back();
    }

    /**
     * The selected orders' invoices, one page each, and the printing noted.
     */
    public function invoices(Request $request, OrderInvoiceDocument $document, RecordOrderPrints $prints): Response
    {
        $actor = $this->actor($request);

        Gate::forUser($actor)->authorize('viewAny', Order::class);

        $validated = $request->validate([
            'orders' => ['required', 'array', 'min:1', 'max:'.AdvanceOrdersInBulk::LIMIT],
            'orders.*' => ['required', 'string', 'size:26'],
            'size' => ['nullable', Rule::in(self::INVOICE_SIZES)],
        ]);

        $orders = $this->orders($validated['orders']);

        abort_if($orders->isEmpty(), 404);

        $prints->handle($orders, OrderPrint::INVOICE, $actor);

        return response()
            ->view('invoices.orders', [
                'size' => $validated['size'] ?? 'letter',
                'invoices' => $orders->map(fn (Order $order) => $document->for($order))->values()->all(),
                'missing' => $this->missing($validated['orders'], $orders),
                'title' => 'invoices-'.now()->format('Ymd-His'),
                'autoprint' => $request->boolean('autoprint'),
                // The same orders' labels, offered in the print panel when any is ready to print.
                'labelsUrl' => $this->labelsUrlFor($actor, $orders),
            ])
            // An invoice carries a customer's address and phone: never cached, never indexed.
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Content-Security-Policy', "default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src 'self'; script-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");
    }

    /**
     * Make sure each selected order's parcel has a label — issuing the ones
     * still missing from their frozen snapshot, which never calls the courier —
     * and say where to print them and which could not be.
     */
    public function prepareLabels(Request $request, IssueShipmentLabel $issue): JsonResponse
    {
        $actor = $this->actor($request);

        Gate::forUser($actor)->authorize('viewAny', Shipment::class);

        $validated = $request->validate([
            'orders' => ['required', 'array', 'min:1', 'max:'.AdvanceOrdersInBulk::LIMIT],
            'orders.*' => ['required', 'string', 'size:26'],
            'size' => ['nullable', Rule::enum(ShipmentLabelSize::class)],
        ]);

        $mayIssue = Gate::forUser($actor)->allows('manageShipments', Shipment::class);
        $ready = [];
        $refused = [];

        $orders = $this->orders($validated['orders']);

        foreach ($this->missing($validated['orders'], $orders) as $id) {
            $refused[] = ['id' => $id, 'reference' => $id, 'reason' => __('orders.admin.bulk.not_found')];
        }

        foreach ($orders as $order) {
            $shipment = $this->parcelOf($order);

            if ($shipment === null) {
                $refused[] = ['id' => $order->public_id, 'reference' => $order->reference, 'reason' => __('orders.admin.bulk.no_parcel')];

                continue;
            }

            // A label carries the courier's own code: none until the courier took the booking.
            if (! self::shipmentIsBooked($shipment)) {
                $refused[] = ['id' => $order->public_id, 'reference' => $order->reference, 'reason' => __('orders.admin.bulk.not_booked')];

                continue;
            }

            if ($shipment->currentLabel === null) {
                if (! $mayIssue) {
                    $refused[] = ['id' => $order->public_id, 'reference' => $order->reference, 'reason' => __('orders.admin.bulk.no_label')];

                    continue;
                }

                try {
                    $issue->handle($shipment, $actor);
                } catch (ShipmentLabelRefused $refusal) {
                    $refused[] = ['id' => $order->public_id, 'reference' => $order->reference, 'reason' => $refusal->getMessage()];

                    continue;
                }
            }

            $ready[] = $order->public_id;
        }

        return new JsonResponse([
            'ready' => count($ready),
            'refused' => $refused,
            'url' => $ready === [] ? null : route('admin.orders.labels.print', [
                'orders' => $ready,
                'size' => $validated['size'] ?? ShipmentLabelSize::ThreeByFour->value,
            ]),
        ]);
    }

    /**
     * The selected orders' current shipping labels, one page each, and the
     * printing noted.
     */
    public function labels(Request $request, RecordOrderPrints $prints): Response
    {
        $actor = $this->actor($request);

        Gate::forUser($actor)->authorize('viewAny', Shipment::class);

        $validated = $request->validate([
            'orders' => ['required', 'array', 'min:1', 'max:'.AdvanceOrdersInBulk::LIMIT],
            'orders.*' => ['required', 'string', 'size:26'],
        ]);

        $labels = [];
        $printed = [];
        $missing = [];

        foreach ($this->orders($validated['orders']) as $order) {
            $label = $this->parcelOf($order)?->currentLabel;

            if (! $label instanceof ShipmentLabel) {
                $missing[] = $order->reference;

                continue;
            }

            $labels[] = $label;
            $printed[] = $order;
        }

        abort_if($labels === [], 404);

        $prints->handle($printed, OrderPrint::LABEL, $actor);

        return $this->renderLabels(
            $request,
            $labels,
            'labels-'.now()->format('Ymd-His'),
            $missing,
            route('admin.orders.invoices.print', ['orders' => array_map(fn (Order $order) => $order->public_id, $printed)]),
        );
    }

    /**
     * Where the same orders' shipping labels print, when this person may print
     * labels and at least one of the orders has one ready.
     *
     * @param  Collection<int, Order>  $orders
     */
    protected function labelsUrlFor(User $actor, Collection $orders): ?string
    {
        if (! Gate::forUser($actor)->allows('viewAny', Shipment::class)) {
            return null;
        }

        $labelled = $orders
            ->filter(fn (Order $order) => $this->parcelOf($order)?->currentLabel instanceof ShipmentLabel)
            ->map(fn (Order $order) => $order->public_id)
            ->values()
            ->all();

        return $labelled === [] ? null : route('admin.orders.labels.print', ['orders' => $labelled]);
    }

    /**
     * The orders asked for, in the order they were asked for.
     *
     * @param  array<int, string>  $publicIds
     * @return Collection<int, Order>
     */
    protected function orders(array $publicIds): Collection
    {
        $publicIds = array_values(array_unique($publicIds));
        $orders = Order::query()
            ->whereIn('public_id', $publicIds)
            ->with(['shipments.currentLabel'])
            ->get()
            ->keyBy('public_id');

        return new Collection(array_values(array_filter(array_map(fn (string $id) => $orders->get($id), $publicIds))));
    }

    /**
     * The order's latest parcel that is still on its way to being sent.
     */
    protected function parcelOf(Order $order): ?Shipment
    {
        return $order->shipments
            ->reject(fn (Shipment $shipment) => $shipment->status === OrderCourierStatus::Cancelled)
            ->sortByDesc('id')
            ->first();
    }

    /**
     * Whether the order's parcel is booked with a courier — the courier gave
     * it a tracking code or consignment id — so a label can be printed.
     */
    public static function isBooked(Order $order): bool
    {
        $shipment = $order->shipments
            ->reject(fn (Shipment $shipment) => $shipment->status === OrderCourierStatus::Cancelled)
            ->sortByDesc('id')
            ->first();

        return $shipment !== null && self::shipmentIsBooked($shipment);
    }

    protected static function shipmentIsBooked(Shipment $shipment): bool
    {
        return trim((string) $shipment->tracking_number) !== '' || trim((string) $shipment->external_id) !== '';
    }

    /**
     * @param  array<int, string>  $asked
     * @param  Collection<int, Order>  $found
     * @return list<string>
     */
    protected function missing(array $asked, Collection $found): array
    {
        return array_values(array_diff(array_unique($asked), $found->pluck('public_id')->all()));
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
