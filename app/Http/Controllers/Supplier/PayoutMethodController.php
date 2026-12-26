<?php

namespace App\Http\Controllers\Supplier;

use App\Domain\Bank\Models\BdBank;
use App\Domain\Bank\Models\BdBankBranch;
use App\Domain\Payout\Actions\ArchivePayoutMethod;
use App\Domain\Payout\Actions\SavePayoutMethod;
use App\Domain\Payout\Actions\SetDefaultPayoutMethod;
use App\Domain\Payout\Enums\PayoutMethodStatus;
use App\Domain\Payout\Enums\PayoutMethodType;
use App\Domain\Payout\Enums\PayoutOwnerType;
use App\Domain\Payout\Exceptions\PayoutMethodRefused;
use App\Domain\Payout\Models\PayoutMethod;
use App\Domain\Payout\Queries\PayoutMethodsForOwner;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A Supplier's own payout methods (D25, P13-24; generalized in the Shared
 * Payout Methods batch onto {@see PayoutMethod}, the same table
 * {@see \App\Http\Controllers\Erp\PayoutMethodController} uses for
 * Client/Partner accounts).
 *
 * Never returns an unmasked account number: {@see PayoutMethod} hides
 * `details` unconditionally, and every response here is built from
 * {@see PayoutMethod::maskedNumber()}. Creating, updating or archiving a
 * method is sensitive — the supplier guard has no Fortify confirm-password
 * flow, so this asks for the current password inline, the same
 * `current_password:supplier` rule {@see AccountController::updatePassword()}
 * already uses.
 */
class PayoutMethodController extends Controller
{
    public function __construct(
        protected PayoutMethodsForOwner $methods,
        protected SavePayoutMethod $save,
        protected SetDefaultPayoutMethod $setDefault,
        protected ArchivePayoutMethod $archive,
    ) {}

    public function index(Request $request): Response
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        return Inertia::render('supplier/payout-methods/index', $this->panelFor($supplier));
    }

    /**
     * The payout methods panel, as the payout methods page and the
     * Withdrawals page both show it (the Partner panel's arrangement).
     *
     * @return array{methods: mixed, types: array<int, array<string, mixed>>}
     */
    public function panelFor(Supplier $supplier): array
    {
        return [
            'methods' => $this->methods->forOwner(PayoutOwnerType::Supplier, $supplier->id)
                ->map(fn (PayoutMethod $method) => $this->row($method))
                ->values(),
            'types' => $this->typeOptions(),
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $validated = $this->validated($request);

        try {
            $this->save->handle(
                ownerType: PayoutOwnerType::Supplier,
                ownerId: $supplier->id,
                type: $validated['type'],
                label: $validated['label'],
                details: $validated['details'],
                bdBankId: $validated['bd_bank_id'],
                bdBankBranchId: $validated['bd_bank_branch_id'],
                makeDefault: $validated['is_default'],
            );
        } catch (PayoutMethodRefused $refused) {
            throw ValidationException::withMessages(['details' => $refused->getMessage()]);
        }

        return back()->with('success', __('supplier.payout_methods.created'));
    }

    public function update(Request $request, string $method): RedirectResponse
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $existing = $this->methodFor($supplier->id, $method);

        $validated = $this->validated($request);

        try {
            $this->save->handle(
                ownerType: PayoutOwnerType::Supplier,
                ownerId: $supplier->id,
                type: $validated['type'],
                label: $validated['label'],
                details: $validated['details'],
                bdBankId: $validated['bd_bank_id'],
                bdBankBranchId: $validated['bd_bank_branch_id'],
                makeDefault: $validated['is_default'],
                existing: $existing,
            );
        } catch (PayoutMethodRefused $refused) {
            throw ValidationException::withMessages(['details' => $refused->getMessage()]);
        }

        return back()->with('success', __('supplier.payout_methods.updated'));
    }

    public function setDefault(Request $request, string $method): RedirectResponse
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $existing = $this->methodFor($supplier->id, $method);

        $this->setDefault->handle($existing);

        return back()->with('success', __('supplier.payout_methods.default_set'));
    }

    public function archive(Request $request, string $method): RedirectResponse
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $request->validate(['current_password' => ['required', 'string', 'current_password:supplier']]);

        $existing = $this->methodFor($supplier->id, $method);

        $this->archive->handle($existing);

        return back()->with('success', __('supplier.payout_methods.archived'));
    }

    protected function methodFor(int $supplierId, string $publicId): PayoutMethod
    {
        $method = $this->methods->findForOwner(PayoutOwnerType::Supplier, $supplierId, $publicId);

        abort_if($method === null, 404);

        return $method;
    }

    /**
     * @return array{type: PayoutMethodType, label: string, details: array<string, mixed>, bd_bank_id: int|null, bd_bank_branch_id: int|null, is_default: bool}
     */
    protected function validated(Request $request): array
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'current_password:supplier'],
            'type' => ['required', Rule::enum(PayoutMethodType::class)],
            'label' => ['required', 'string', 'max:80'],
            'details' => ['required', 'array'],
            'details.*' => ['required', 'string', 'max:120'],
            'bank_code' => ['required_if:type,bank_account', 'nullable', 'string'],
            'routing_number' => ['required_if:type,bank_account', 'nullable', 'string'],
            'is_default' => ['sometimes', 'boolean'],
        ]);

        $type = PayoutMethodType::from($validated['type']);
        $rawDetails = $validated['details'];

        if (isset($rawDetails['account_number'], $rawDetails['confirm_account_number'])
            && $rawDetails['account_number'] !== $rawDetails['confirm_account_number']) {
            throw ValidationException::withMessages([
                'details' => __('supplier.payout_methods.account_number_mismatch'),
            ]);
        }

        $allowed = $type->detailFields();
        $details = array_intersect_key($rawDetails, array_flip($allowed));

        $missing = array_filter($allowed, fn (string $field) => trim((string) ($details[$field] ?? '')) === '');

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'details' => __('supplier.payout_methods.missing_fields', ['fields' => implode(', ', $missing)]),
            ]);
        }

        [$bdBankId, $bdBankBranchId] = $type->requiresBankBranch()
            ? $this->resolveBankAndBranch($validated['bank_code'], $validated['routing_number'])
            : [null, null];

        return [
            'type' => $type,
            'label' => $validated['label'],
            'details' => $details,
            'bd_bank_id' => $bdBankId,
            'bd_bank_branch_id' => $bdBankBranchId,
            'is_default' => (bool) ($validated['is_default'] ?? false),
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    protected function resolveBankAndBranch(string $bankCode, string $routingNumber): array
    {
        $bank = BdBank::query()->where('bank_code', $bankCode)->where('is_active', true)->first();
        $branch = BdBankBranch::query()->where('routing_number', $routingNumber)->where('is_active', true)->first();

        if ($bank === null || $branch === null || $branch->bank_id !== $bank->id) {
            throw ValidationException::withMessages([
                'bank_code' => __('supplier.payout_methods.invalid_bank_branch'),
            ]);
        }

        return [$bank->id, $branch->id];
    }

    /**
     * @return list<array{value: string, label: string, fields: array<int, string>}>
     */
    protected function typeOptions(): array
    {
        return array_map(
            fn (PayoutMethodType $case) => ['value' => $case->value, 'label' => $case->label(), 'fields' => $case->detailFields()],
            PayoutMethodType::cases(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(PayoutMethod $method): array
    {
        return [
            'id' => $method->public_id,
            'type' => $method->type->value,
            'type_label' => $method->type->label(),
            'label' => $method->label,
            'masked_number' => $method->maskedNumber(),
            'bank_name' => $method->bank?->name,
            'branch_name' => $method->branch?->name,
            'is_default' => $method->is_default,
            'is_active' => $method->status === PayoutMethodStatus::Active,
            'status_label' => $method->status->label(),
            'verified_at' => $method->verified_at?->toIso8601String(),
            'created_at' => $method->created_at->toIso8601String(),
        ];
    }
}
