<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Cases\Queries\CaseEstimate;
use App\Domain\Cases\Queries\CaseRequestForm;
use App\Domain\Order\Actions\RequestOrderReturn;
use App\Domain\Order\Data\ReturnSubmission;
use App\Domain\Order\Enums\ExchangeDeliveryBearer;
use App\Domain\Order\Enums\ExchangePaymentMethod;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnCaseType;
use App\Domain\Order\Enums\ReturnParty;
use App\Domain\Order\Enums\ReturnReason;
use App\Domain\Order\Exceptions\ReturnRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\ReturnEligibility;
use App\Domain\Order\Queries\StorefrontProductOptions;
use App\Domain\Website\Models\Website;
use App\Http\Controllers\Concerns\RunsCaseActions;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Staff opening a return or an exchange on a Partner's order, after checking
 * (D35, spec §6) — the same form, estimate and rules a Partner's own request
 * goes through, plus the two things only staff may say: on whose behalf it is
 * opened, and who is responsible (Banij for its own packing or fulfilment
 * mistake). Opening needs `return.create`, or `exchange.create` for an exchange.
 */
class OrderCaseRequestController extends Controller
{
    use RunsCaseActions;

    public function __construct(
        protected ReturnEligibility $eligibility,
        protected CaseEstimate $estimates,
        protected RequestOrderReturn $requests,
        protected CaseRequestForm $form,
    ) {}

    /**
     * The storefront's own products, searched, for an exchange's "Replace with".
     */
    public function replacementProducts(Request $request, string $order, StorefrontProductOptions $options): JsonResponse
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        abort_unless($this->mayOpen($actor), 403);

        $website = Website::query()->withManualChannel()->find($record->website_id);

        return response()->json(['data' => $website === null ? [] : $options->forOrder($record, $website, (string) $request->query('search', ''))]);
    }

    public function create(Request $request, string $order): Response
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        abort_unless($this->mayOpen($actor), 403);

        $report = $this->eligibility->for($record);
        $website = Website::query()->withManualChannel()->find($record->website_id);

        return Inertia::render('cases/create', [
            'order' => [
                'id' => $record->public_id,
                'reference' => $record->reference,
                'url' => route('admin.orders.show', $record->public_id),
            ],
            'eligibility' => $report,
            'reasons' => array_map(fn (ReturnReason $reason) => ['value' => $reason->value, 'label' => $reason->label()], ReturnReason::cases()),
            'replacements' => $website === null ? [] : $this->form->replacementChoices($website, $record),
            'replacement_search' => route('admin.orders.cases.products', $record->public_id),
            // An exchange's choices: how the customer pays, and who pays the delivery.
            'exchange_payments' => array_map(fn (ExchangePaymentMethod $method) => ['value' => $method->value, 'label' => $method->label()], $this->form->paymentMethods($record)),
            'delivery_bearers' => array_map(fn (ExchangeDeliveryBearer $bearer) => ['value' => $bearer->value, 'label' => $bearer->label()], ExchangeDeliveryBearer::cases()),
            'estimate' => $this->estimates->for($record, ReturnCaseType::Return, []),
            'drafts' => [],
            'evidence_limits' => ['max_bytes' => 0, 'max_per_case' => 0, 'mime_types' => []],
            'can_request' => $report['eligible'] && $website !== null,
            'urls' => [
                'estimate' => route('admin.orders.cases.estimate', $record->public_id),
                'store' => route('admin.orders.cases.store', $record->public_id),
            ],
            'staff' => [
                'parties' => array_map(fn (ReturnParty $party) => ['value' => $party->value, 'label' => $party->label()], [ReturnParty::Partner, ReturnParty::Banij]),
            ],
        ]);
    }

    public function estimate(Request $request, string $order): JsonResponse
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        abort_unless($this->mayOpen($actor), 403);

        $validated = $request->validate([
            'type' => ['required', Rule::enum(ReturnCaseType::class)],
            'lines' => ['present', 'array'],
            'lines.*' => ['integer', 'min:0'],
            'replacements' => ['nullable', 'array'],
            'replacements.*' => ['nullable', 'string', 'max:64'],
            // An exchange: how the customer pays, and who pays the replacement's delivery.
            'exchange_payment' => ['nullable', Rule::in(ExchangePaymentMethod::values())],
            'delivery_bearer' => ['nullable', Rule::in(ExchangeDeliveryBearer::values())],
        ]);

        try {
            $estimate = $this->estimates->for(
                $record,
                ReturnCaseType::from($validated['type']),
                $this->form->quantities($validated['lines']),
                $this->form->replacements($validated['replacements'] ?? null),
                ExchangeDeliveryBearer::tryFrom((string) ($validated['delivery_bearer'] ?? '')),
                ExchangePaymentMethod::tryFrom((string) ($validated['exchange_payment'] ?? '')),
            );
        } catch (ReturnRefused $refused) {
            return response()->json(['message' => $this->refusal($refused), 'code' => $refused->errorCode], $refused->status);
        }

        return response()->json($estimate);
    }

    public function store(Request $request, string $order): RedirectResponse
    {
        $actor = $this->actor($request);
        $record = $this->order($order);

        $validated = $request->validate([
            'type' => ['required', Rule::enum(ReturnCaseType::class)],
            'reason' => ['required', Rule::enum(ReturnReason::class)],
            'description' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array'],
            'lines.*' => ['integer', 'min:0'],
            'replacements' => ['nullable', 'array'],
            'replacements.*' => ['nullable', 'string', 'max:64'],
            // An exchange: how the customer pays, and who pays the replacement's delivery.
            'exchange_payment' => ['nullable', Rule::in(array_map(fn (ExchangePaymentMethod $method) => $method->value, $this->form->paymentMethods($record)))],
            'delivery_bearer' => ['nullable', Rule::in(ExchangeDeliveryBearer::values())],
            'on_behalf_of' => ['required', Rule::enum(ReturnParty::class)],
            'responsible' => ['required', Rule::enum(ReturnParty::class)],
            'confirmed' => ['accepted'],
            // Stored behind a `staff:` prefix in a 64-character column.
            'idempotency_key' => ['required', 'string', 'max:56'],
        ]);

        $lines = [];

        foreach ($this->form->quantities($validated['lines']) as $sku => $quantity) {
            $lines[] = ['sku' => $sku, 'quantity' => $quantity];
        }

        try {
            [$case] = $this->requests->handle($record, new ReturnSubmission(
                reason: ReturnReason::from($validated['reason']),
                lines: $lines,
                customerNote: $validated['description'] ?? null,
                idempotencyKey: 'staff:'.$validated['idempotency_key'],
                caseType: ReturnCaseType::from($validated['type']),
                replacements: $this->form->replacements($validated['replacements'] ?? null),
                exchangePaymentMethod: ExchangePaymentMethod::tryFrom((string) ($validated['exchange_payment'] ?? '')),
                exchangeDeliveryBearer: ExchangeDeliveryBearer::tryFrom((string) ($validated['delivery_bearer'] ?? '')),
                onBehalfOf: ReturnParty::from($validated['on_behalf_of']),
                responsibleParty: ReturnParty::from($validated['responsible']),
            ), OrderStatusChangeSource::Staff, $actor);
        } catch (AuthorizationException) {
            abort(403);
        } catch (ReturnRefused $refused) {
            throw ValidationException::withMessages(['lines' => $this->refusal($refused)]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('cases.flash.opened_by_staff', ['reference' => $case->reference])]);

        return to_route('admin.cases.returns.show', $case->public_id);
    }

    /** A person who may open either kind of case: each kind checks its own right again when opened. */
    protected function mayOpen(User $actor): bool
    {
        return $actor->can(PermissionCatalogue::name(PermissionModule::ReturnCase, PermissionAction::Create))
            || $actor->can(PermissionCatalogue::name(PermissionModule::Exchange, PermissionAction::Create));
    }

    protected function order(string $publicId): Order
    {
        $order = Order::query()->where('public_id', $publicId)->firstOrFail();

        Gate::authorize('view', $order);

        return $order;
    }
}
