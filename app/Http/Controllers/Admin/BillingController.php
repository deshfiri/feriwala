<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Actions\ManageFeeRules;
use App\Domain\Billing\Actions\SetPaymentDeadline;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Billing\PaymentDeadline;
use App\Domain\Billing\Policies\BillingSettingsPolicy;
use App\Domain\Package\Models\Package;
use App\Domain\Tax\Actions\ManageTaxRules;
use App\Domain\Tax\Enums\TaxMode;
use App\Domain\Tax\Enums\TaxScope;
use App\Domain\Tax\Models\TaxRate;
use App\Domain\Tax\Models\TaxRule;
use App\Domain\Tax\TaxRuleResolver;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Rules\DecimalAmountRule;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * What Banij charges (§9).
 *
 * Fee rules and tax rules on one screen: they are one decision with two
 * shapes, they both change the amount on somebody's invoice, and splitting them
 * across two destinations would mean two places to look before answering "why is this total what it is".
 *
 * Behind `payment.manage_settings` — the person who reconciles the money is the
 * person who should be able to price it, and deliberately not the person who
 * writes package copy.
 */
class BillingController extends Controller
{
    public function __construct(
        protected ManageFeeRules $feeRules,
        protected ManageTaxRules $taxRules,
        protected TaxRuleResolver $taxResolver,
        protected SetPaymentDeadline $paymentDeadline,
        protected PaymentDeadline $deadline,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);

        abort_unless(BillingSettingsPolicy::canView($actor), 403);

        return Inertia::render('admin/billing', [
            'fee_rules' => FeeRule::query()
                ->with('package:id,name')
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->get()
                ->map(fn (FeeRule $rule) => [
                    'id' => $rule->public_id,
                    'fee_type' => $rule->fee_type->value,
                    'fee_type_label' => $rule->fee_type->label(),
                    'package' => $rule->package?->name,
                    'amount' => $rule->amount->jsonSerialize(),
                    'effective_from' => $rule->effective_from->toIso8601String(),
                    'effective_until' => $rule->effective_until?->toIso8601String(),
                    'is_active' => $rule->is_active,
                    // The old flat wholesale delivery charge is not read any more (D160).
                    'in_force' => $rule->fee_type->isPriced() && $rule->isInForce(),
                    'note' => $rule->note,
                ])
                ->all(),

            // Only plans on sale can take a scoped rule: pricing a fee for an
            // archived package would configure something nobody can buy.
            'packages' => Package::query()
                ->available()
                ->orderBy('name')
                ->get(['slug', 'name', 'public_id'])
                ->map(fn (Package $package) => [
                    'id' => $package->public_id,
                    'name' => $package->name,
                ])
                ->all(),

            'fee_types' => array_map(fn (FeeType $type) => [
                'value' => $type->value,
                'label' => $type->label(),
            ], FeeType::priced()),

            'tax_rates' => TaxRate::query()
                ->orderBy('code')
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->get()
                ->map(fn (TaxRate $rate) => [
                    'id' => $rate->public_id,
                    'code' => $rate->code,
                    'name' => $rate->name,
                    'percent' => $rate->formattedPercent(),
                    'effective_from' => $rate->effective_from->toIso8601String(),
                    'effective_until' => $rate->effective_until?->toIso8601String(),
                    'is_active' => $rate->is_active,
                    'in_force' => $rate->appliesAt(CarbonImmutable::now()),
                ])
                ->all(),

            'tax_rules' => TaxRule::query()
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->get()
                ->map(fn (TaxRule $rule) => [
                    'id' => $rule->public_id,
                    'scope' => $rule->scope->value,
                    'scope_label' => $rule->scope->label(),
                    'scope_value' => $rule->scope_value,
                    'tax_code' => $rule->tax_code,
                    'mode' => $rule->mode->value,
                    'mode_label' => $rule->mode->label(),
                    'priority' => $rule->priority,

                    /*
                     * What this rule charges **today**, or null when its code
                     * has no rate in force. A rule taxing nothing because its
                     * rate was withdrawn looks identical to one that works
                     * unless the screen says so (D19).
                     */
                    'rate' => $this->taxResolver->rateFor($rule->tax_code)?->label(),

                    'effective_from' => $rule->effective_from->toIso8601String(),
                    'effective_until' => $rule->effective_until?->toIso8601String(),
                    'is_active' => $rule->is_active,
                    'in_force' => $rule->isInForce(),
                    'note' => $rule->note,
                ])
                ->all(),

            'tax_scopes' => array_map(fn (TaxScope $scope) => [
                'value' => $scope->value,
                'label' => $scope->label(),
                'requires_value' => $scope->requiresValue(),
            ], TaxScope::cases()),

            'tax_modes' => array_map(fn (TaxMode $mode) => [
                'value' => $mode->value,
                'label' => $mode->label(),
            ], TaxMode::cases()),

            // The charge components a fee-scoped rule may target. Offering the
            // untaxable ones would invite a rule that can never fire.
            'taxable_fees' => array_values(array_map(fn (AllocationType $type) => [
                'value' => $type->value,
                'label' => $type->label(),
            ], array_filter(
                AllocationType::cases(),
                fn (AllocationType $type) => $type->isTaxable(),
            ))),

            // §9's configurable payment deadline. Null means checkouts do not
            // expire, which is where a fresh installation starts.
            'payment_deadline' => ['hours' => $this->deadline->hours()],

            'can' => ['manage' => BillingSettingsPolicy::canManage($actor)],
        ]);
    }

    public function updateDeadline(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(BillingSettingsPolicy::canManage($actor), 403);

        $validated = $request->validate([
            'hours' => ['nullable', 'integer', 'min:0', 'max:'.PaymentDeadline::MAXIMUM_HOURS],
        ]);

        try {
            $this->paymentDeadline->handle($actor, isset($validated['hours'])
                ? (int) $validated['hours']
                : null);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['hours' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('billing.deadline.saved')]);

        return back();
    }

    public function storeTaxRate(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(BillingSettingsPolicy::canManage($actor), 403);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:191'],
            'rate_basis_points' => ['required', 'integer', 'min:0', 'max:10000'],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['nullable', 'date', 'after:effective_from'],
        ]);

        try {
            $this->taxRules->createRate(
                actor: $actor,
                code: $validated['code'],
                name: $validated['name'],
                basisPoints: (int) $validated['rate_basis_points'],
                effectiveFrom: CarbonImmutable::parse($validated['effective_from']),
                effectiveUntil: isset($validated['effective_until'])
                    ? CarbonImmutable::parse($validated['effective_until'])
                    : null,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['code' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('billing.tax.rate_created')]);

        return back();
    }

    public function closeTaxRate(Request $request, string $rate): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(BillingSettingsPolicy::canManage($actor), 403);

        $record = TaxRate::query()->where('public_id', $rate)->firstOrFail();

        $this->taxRules->closeRate($actor, $record);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('billing.tax.rate_closed')]);

        return back();
    }

    public function storeTaxRule(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(BillingSettingsPolicy::canManage($actor), 403);

        $validated = $request->validate([
            'scope' => ['required', Rule::enum(TaxScope::class)],
            'scope_value' => ['nullable', 'string', 'max:191'],
            'tax_code' => ['required', 'string', 'max:64'],
            'mode' => ['required', Rule::enum(TaxMode::class)],
            'priority' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['nullable', 'date', 'after:effective_from'],
            'note' => ['nullable', 'string', 'max:191'],
        ]);

        try {
            $this->taxRules->createRule(
                actor: $actor,
                scope: TaxScope::from($validated['scope']),
                scopeValue: $validated['scope_value'] ?? null,
                taxCode: $validated['tax_code'],
                mode: TaxMode::from($validated['mode']),
                effectiveFrom: CarbonImmutable::parse($validated['effective_from']),
                effectiveUntil: isset($validated['effective_until'])
                    ? CarbonImmutable::parse($validated['effective_until'])
                    : null,
                priority: (int) ($validated['priority'] ?? 0),
                note: $validated['note'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            // Naming a code that does not exist is a legitimate mistake to make
            // in a form, not an error page.
            throw ValidationException::withMessages(['tax_code' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('billing.tax.rule_created')]);

        return back();
    }

    public function closeTaxRule(Request $request, string $rule): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(BillingSettingsPolicy::canManage($actor), 403);

        $record = TaxRule::query()->where('public_id', $rule)->firstOrFail();

        $this->taxRules->closeRule($actor, $record);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('billing.tax.rule_closed')]);

        return back();
    }

    public function storeFeeRule(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(BillingSettingsPolicy::canManage($actor), 403);

        $validated = $request->validate([
            'fee_type' => ['required', Rule::enum(FeeType::class)->only(FeeType::priced())],
            'package' => ['nullable', 'string'],
            // Decimal Taka (§36.1), not minor units.
            'amount' => ['required', new DecimalAmountRule],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['nullable', 'date', 'after:effective_from'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $package = empty($validated['package'])
            ? null
            : Package::query()->where('public_id', $validated['package'])->firstOrFail();

        try {
            $this->feeRules->create(
                actor: $actor,
                type: FeeType::from($validated['fee_type']),
                amount: DecimalAmount::parse($validated['amount']),
                effectiveFrom: CarbonImmutable::parse($validated['effective_from']),
                effectiveUntil: isset($validated['effective_until'])
                    ? CarbonImmutable::parse($validated['effective_until'])
                    : null,
                packageId: $package?->id,
                note: $validated['note'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            // An overlapping window is a legitimate answer to a request, not an
            // error page: the administrator has to close the open rule first.
            throw ValidationException::withMessages([
                'effective_from' => $exception->getMessage(),
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('billing.fees.created')]);

        return back();
    }

    public function closeFeeRule(Request $request, string $rule): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(BillingSettingsPolicy::canManage($actor), 403);

        $record = FeeRule::query()->where('public_id', $rule)->firstOrFail();

        $this->feeRules->close($actor, $record);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('billing.fees.closed')]);

        return back();
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }
}
