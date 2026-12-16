<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Order\Actions\RecordDeliveryOutcome;
use App\Domain\Order\Data\DeliveryOutcomeSubmission;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\ProductAcceptance;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Queries\DeliveryOutcomeSettlement;
use App\Domain\Storage\Actions\StoreManagedFile;
use App\Domain\Storage\Enums\StorageVisibility;
use App\Domain\Storage\Exceptions\UnacceptableFile;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use App\Support\Money\Rules\DecimalAmountRule;
use App\Support\StateMachine\Exceptions\IllegalStateTransition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Admin → Order → Update delivery status (D55).
 *
 * `preview` works out the whole settlement for what staff have entered so far
 * and writes nothing; the modal shows it before anything is confirmed. `store`
 * records it through {@see RecordDeliveryOutcome}, which works every figure out
 * again under the order's lock. The browser never computes money.
 */
class OrderDeliveryOutcomeController extends Controller
{
    protected const EVIDENCE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    public function __construct(
        protected StoreManagedFile $storeFile,
    ) {}

    public function preview(Request $request, string $order, DeliveryOutcomeSettlement $settlement): JsonResponse
    {
        [$record, $submission] = $this->submission($request, $order);

        try {
            $plan = $settlement->plan($record, $submission);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['valid' => false, 'message' => $exception->getMessage()]);
        }

        return response()->json([
            'valid' => true,
            'message' => null,
            'payment_method' => $plan['payment_method'],
            'cod_adjustment' => $plan['cod_adjustment']->jsonSerialize(),
            'delivery_shortfall' => $plan['delivery_shortfall']->jsonSerialize(),
            'return_status' => $plan['return_status']->value,
            'return_percent' => $plan['return_percent'],
            'return_charge' => $plan['return_charge']->jsonSerialize(),
            'return_charge_payable' => $plan['return_charge_payable'],
            'charges' => array_map(fn (array $charge) => [
                'kind' => $charge['kind']->value,
                'kind_label' => $charge['kind']->label(),
                'party' => $charge['party']->value,
                'party_label' => $charge['party']->label(),
                'amount' => $charge['amount']->jsonSerialize(),
            ], $plan['charges']),
            'preview' => array_map(fn (Money|string|null $value) => $value instanceof Money ? $value->jsonSerialize() : $value, $plan['preview']),
        ]);
    }

    public function store(Request $request, string $order, RecordDeliveryOutcome $record): RedirectResponse
    {
        [$model, $submission, $actor] = $this->submission($request, $order, storing: true);

        try {
            $record->handle($actor, $model, $submission, updating: true);
        } catch (InvalidArgumentException|IllegalStateTransition $exception) {
            throw ValidationException::withMessages(['outcome' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('delivery_outcome.saved')]);

        return back();
    }

    /**
     * The order, checked for permission, and what staff entered, parsed exactly.
     *
     * @return array{0: Order, 1: DeliveryOutcomeSubmission, 2: User}
     */
    protected function submission(Request $request, string $order, bool $storing = false): array
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        /** @var Order $record */
        $record = Order::query()->where('public_id', $order)->firstOrFail();
        Gate::forUser($actor)->authorize('transition', $record);

        // Updated only while shipped (2026-12-14): once delivered there is nothing to update,
        // but for what the customer kept of a partial delivery nobody has counted (D74).
        if (($refusal = DeliveryOutcomeSettlement::refusal($record)) !== null) {
            throw ValidationException::withMessages(['outcome' => $refusal]);
        }

        $counting = OrderDeliveryOutcome::awaitsCount($record);
        $money = ['nullable', new DecimalAmountRule];
        $validated = $request->validate([
            // Only what staff choose from now (D55, amended 2026-12-14).
            'outcome' => ['required', Rule::enum(DeliveryOutcome::class)->only(DeliveryOutcome::OFFERED)],
            'collected_cod' => $money,
            'adjustment_reason' => ['nullable', 'string', 'max:1000'],
            'delivery_charge_collected' => $money,
            'product_acceptance' => ['nullable', Rule::enum(ProductAcceptance::class)],
            'return_status' => ['nullable', Rule::enum(ReturnProgress::class)],
            // Partner or Banij (D55, amended 2026-12-14).
            // A parcel coming back always carries the return charge, so staff name who
            // pays it even when the customer paid the whole delivery charge (2026-12-14).
            // Required on saving only: the preview answers a missing choice in words.
            'responsibility' => [
                Rule::requiredIf($storing
                    && in_array($request->input('outcome'), [DeliveryOutcome::FailedDelivery->value, DeliveryOutcome::PartiallyDelivered->value], true)
                    && ! ($counting && $this->everythingKept($request, $record))),
                'nullable',
                Rule::enum(ChargeResponsibility::class)->only(ChargeResponsibility::CHOSEN),
            ],
            'split' => ['nullable', 'array'],
            'split.*' => $money,
            'courier_reference' => ['nullable', 'string', 'max:120'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            // A partial delivery (D65): units kept, by order line public id.
            'kept' => ['nullable', 'array', 'max:200'],
            'kept.*' => ['integer', 'min:0', 'max:100000'],
            'evidence' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
        ]);

        if ($counting && $validated['outcome'] !== DeliveryOutcome::PartiallyDelivered->value) {
            throw ValidationException::withMessages(['outcome' => __('delivery_outcome.refused.count_only')]);
        }

        // A partial delivery is never saved without saying what was kept (D74).
        if ($storing && $validated['outcome'] === DeliveryOutcome::PartiallyDelivered->value && ($validated['kept'] ?? []) === []) {
            throw ValidationException::withMessages(['kept' => __('delivery_outcome.refused.partial_kept_required')]);
        }

        $currency = Currency::from($record->currency_code);
        $amount = fn (mixed $value): ?Money => $value === null || $value === '' ? null : DecimalAmount::parse((string) $value, $currency);

        $split = [];

        foreach ((array) ($validated['split'] ?? []) as $party => $value) {
            if (ChargeParty::tryFrom((string) $party) !== null && ($parsed = $amount($value)) !== null) {
                $split[(string) $party] = $parsed;
            }
        }

        $file = $storing ? $request->file('evidence') : null;

        // Through the shared store like every other upload, so it lands in R2
        // and is tracked with its own disk (D66) rather than on this server.
        try {
            $evidence = $file instanceof UploadedFile
                ? $this->storeFile->handle(
                    $file,
                    'delivery-evidence/'.$record->public_id,
                    StorageVisibility::Private,
                    self::EVIDENCE_TYPES,
                    5 * 1024 * 1024,
                    createdBy: $actor->id,
                )->path
                : null;
        } catch (UnacceptableFile $refused) {
            throw ValidationException::withMessages(['evidence' => $refused->getMessage()]);
        }

        return [$record, new DeliveryOutcomeSubmission(
            outcome: DeliveryOutcome::from($validated['outcome']),
            collectedCod: $amount($validated['collected_cod'] ?? null),
            adjustmentReason: $validated['adjustment_reason'] ?? null,
            deliveryChargeCollected: $amount($validated['delivery_charge_collected'] ?? null),
            productAcceptance: isset($validated['product_acceptance']) ? ProductAcceptance::from($validated['product_acceptance']) : null,
            // A failed delivery always waits for the parcel to come back; Receive return
            // then records its condition (D55, amended 2026-12-14).
            returnStatus: $validated['outcome'] === DeliveryOutcome::FailedDelivery->value
                ? ReturnProgress::Pending
                : (isset($validated['return_status']) ? ReturnProgress::from($validated['return_status']) : null),
            responsibility: isset($validated['responsibility']) ? ChargeResponsibility::from($validated['responsibility']) : null,
            split: $split,
            courierReference: $validated['courier_reference'] ?? null,
            remarks: $validated['remarks'] ?? null,
            keptQuantities: array_map('intval', (array) ($validated['kept'] ?? [])),
            evidencePath: $evidence,
        ), $actor];
    }

    /** Whether the count says the customer kept every unit: nothing comes back, so nobody pays for a return. */
    protected function everythingKept(Request $request, Order $order): bool
    {
        $kept = (array) $request->input('kept', []);

        return $order->items->every(fn (OrderItem $item) => (int) ($kept[$item->public_id] ?? 0) >= $item->quantity);
    }
}
