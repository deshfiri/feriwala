<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Actions\ManageDeliveryCharges;
use App\Domain\Billing\Actions\SetDeliveryWeightSettings;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Billing\Policies\BillingSettingsPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Rules\DecimalAmountRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Saving delivery charges: the three zones' (D37, D46), on the existing fee
 * rules, and the extra charge per kilogram. Wholesale's own figures sit beside
 * the normal ones; one left empty is the same as the normal one (D166).
 *
 * They are shown on Admin → Delivery settings; the page they used to have of
 * their own sends people there. Prices stay under the billing permission, the
 * one Admin → Billing lists the same rules under.
 */
class DeliveryChargeController extends Controller
{
    public function __construct(
        protected ManageDeliveryCharges $manage,
        protected SetDeliveryWeightSettings $weights,
    ) {}

    /** The old address of this screen. */
    public function index(Request $request): RedirectResponse
    {
        abort_unless(BillingSettingsPolicy::canView($this->actor($request)), 403);

        return to_route('admin.delivery-settings.index');
    }

    /**
     * Set a rate from now.
     */
    public function store(Request $request): RedirectResponse
    {
        $actor = $this->manager($request);

        $validated = $request->validate([
            'rate' => ['required', Rule::in(array_keys(ManageDeliveryCharges::rates()))],
            // Flat Taka as typed (D26); zero is "Free delivery".
            'amount' => ['required', new DecimalAmountRule],
            'wholesale_amount' => ['nullable', new DecimalAmountRule],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->manage->setZone(
                $actor,
                DeliveryArea::from($validated['rate']),
                DecimalAmount::parse($validated['amount']),
                DecimalAmount::parseOrNull($validated['wholesale_amount'] ?? null),
                $validated['note'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['amount' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('delivery_charges.flash.saved')]);

        return back();
    }

    /**
     * Set the extra charge per kilogram.
     */
    public function weight(Request $request): RedirectResponse
    {
        $actor = $this->manager($request);

        // Kilograms as people say them; kept as whole grams.
        $kilograms = ['numeric', 'between:0,1000', 'regex:/^\d{1,4}(\.\d{1,3})?$/'];
        $rules = [
            'included_kg' => ['required', ...$kilograms],
            'default_item_kg' => ['required', ...$kilograms],
            'wholesale_included_kg' => ['nullable', ...$kilograms],
        ];

        foreach (DeliveryArea::cases() as $zone) {
            $rules['per_kg_'.$zone->value] = ['required', new DecimalAmountRule];
            $rules['wholesale_per_kg_'.$zone->value] = ['nullable', new DecimalAmountRule];
        }

        $validated = $request->validate($rules);
        $currency = Currency::base();
        $perKg = [];
        $wholesalePerKg = [];

        foreach (DeliveryArea::cases() as $zone) {
            $perKg[$zone->value] = DecimalAmount::parse((string) $validated['per_kg_'.$zone->value], $currency);
            $wholesalePerKg[$zone->value] = DecimalAmount::parseOrNull($validated['wholesale_per_kg_'.$zone->value] ?? null, $currency);
        }

        try {
            $this->weights->handle(
                $actor,
                includedGrams: $this->grams($validated['included_kg']),
                defaultItemGrams: $this->grams($validated['default_item_kg']),
                perKg: $perKg,
                wholesaleIncludedGrams: isset($validated['wholesale_included_kg']) ? $this->grams($validated['wholesale_included_kg']) : null,
                wholesalePerKg: $wholesalePerKg,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['included_kg' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('delivery_zones.flash.weight_saved')]);

        return back();
    }

    /** Kilograms with up to three decimals, as whole grams. */
    protected function grams(mixed $kilograms): int
    {
        [$whole, $part] = [...explode('.', (string) $kilograms, 2), ''];

        return ((int) $whole) * 1000 + (int) str_pad($part, 3, '0');
    }

    /**
     * Switch a rate off from now.
     */
    public function destroy(Request $request, string $rule): RedirectResponse
    {
        $actor = $this->manager($request);

        /** @var FeeRule $record */
        $record = FeeRule::query()
            ->where('public_id', $rule)
            ->whereNull('package_id')
            ->whereIn('fee_type', array_map(fn (FeeType $type) => $type->value, ManageDeliveryCharges::rates()))
            ->firstOrFail();

        $this->manage->deactivate($actor, $record);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('delivery_charges.flash.deactivated')]);

        return back();
    }

    protected function manager(Request $request): User
    {
        $actor = $this->actor($request);

        abort_unless(BillingSettingsPolicy::canManage($actor), 403);

        return $actor;
    }

    protected function actor(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
