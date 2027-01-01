<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Billing\Actions\ManageDeliveryChargeRules;
use App\Domain\Billing\Actions\SetDeliveryChargeSettings;
use App\Domain\Billing\DeliveryChargeSettings;
use App\Domain\Billing\DeliveryWeightSettings;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Models\DeliveryChargeRule;
use App\Domain\Billing\OrderDeliveryCharges;
use App\Domain\Billing\Policies\BillingSettingsPolicy;
use App\Domain\Billing\Queries\DeliveryRateCards;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\AddressDistrict;
use App\Domain\Location\Queries\AddressAreaAudit;
use App\Domain\Order\ReturnChargeRate;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Rules\DecimalAmountRule;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Admin → Delivery settings: the charge of each delivery zone, which
 * zone every district and area is in (D46), and the shipment-charge
 * configuration (beta-critical batch, Commit 2) -- the global knobs {@see
 * \App\Domain\Billing\CalculateDeliveryCharge} applies, and the dated
 * weight-tier rules it resolves against, each gated on its own
 * `delivery_settings.*` permission rather than any courier or order ability.
 */
class DeliverySettingsController extends Controller
{
    public function __construct(
        protected DeliveryChargeSettings $settings,
        protected SetDeliveryChargeSettings $setSettings,
        protected ManageDeliveryChargeRules $manageRules,
        protected DeliveryRateCards $rates,
        protected OrderDeliveryCharges $deliveryCharges,
        protected DeliveryWeightSettings $weights,
        protected AddressAreaAudit $audit,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);

        // Prices are the billing permission's, everything else delivery
        // settings'; either opens the page, and each sees its own part.
        $canView = $actor->can(PermissionCatalogue::name(PermissionModule::DeliverySettings, PermissionAction::View));
        $canViewCharges = BillingSettingsPolicy::canView($actor);

        abort_unless($canView || $canViewCharges, 403);

        $canEdit = $actor->can(PermissionCatalogue::name(PermissionModule::DeliverySettings, PermissionAction::Edit));
        $canManageSettings = $actor->can(PermissionCatalogue::name(PermissionModule::DeliverySettings, PermissionAction::ManageSettings));

        $currency = Currency::base();

        return Inertia::render('admin/delivery-settings/index', [
            'charges' => $canViewCharges ? $this->charges($currency) : null,
            // What a parcel coming back costs (D55): beside the delivery charges.
            'return_charge' => $canViewCharges ? app(ReturnChargeRate::class)->toArray($currency) : null,
            'zones' => $canView ? $this->zones() : null,
            'settings' => ! $canView ? null : [
                'volumetric_divisor' => $this->settings->volumetricDivisor(),
                'use_greater_of_actual_and_volumetric' => $this->settings->useGreaterOfActualAndVolumetric(),
                'additional_per_kg_charge' => $this->settings->additionalPerKgCharge($currency)->jsonSerialize(),
                'per_box_charge' => $this->settings->perBoxCharge($currency)->jsonSerialize(),
                'fragile_handling_charge' => $this->settings->fragileHandlingCharge($currency)->jsonSerialize(),
                'minimum_charge' => $this->settings->minimumCharge($currency)->jsonSerialize(),
                'maximum_charge' => $this->settings->maximumCharge($currency)?->jsonSerialize(),
                'free_delivery_threshold' => $this->settings->freeDeliveryThreshold($currency)?->jsonSerialize(),
            ],
            'rules' => ! $canView ? [] : DeliveryChargeRule::query()
                ->with('courierProvider:id,code,name')
                ->orderByDesc('is_active')
                ->orderByDesc('effective_from')
                ->get()
                ->map(fn (DeliveryChargeRule $rule) => [
                    'id' => $rule->public_id,
                    'weight_from_grams' => $rule->weight_from_grams,
                    'weight_to_grams' => $rule->weight_to_grams,
                    'base_charge' => $rule->base_charge->jsonSerialize(),
                    'per_kg_charge' => $rule->per_kg_charge?->jsonSerialize(),
                    'area' => $rule->area,
                    'courier_provider' => $rule->courierProvider?->name,
                    'priority' => $rule->priority,
                    'effective_from' => $rule->effective_from->toIso8601String(),
                    'effective_until' => $rule->effective_until?->toIso8601String(),
                    'is_active' => $rule->is_active,
                    'note' => $rule->note,
                ])
                ->all(),
            'courier_providers' => CourierProvider::query()
                ->orderBy('id')
                ->get()
                ->map(fn (CourierProvider $provider) => ['id' => $provider->id, 'label' => $provider->name])
                ->all(),
            'can' => [
                'edit' => $canEdit,
                'manage_settings' => $canManageSettings,
                'manage_charges' => BillingSettingsPolicy::canManage($actor),
            ],
        ]);
    }

    /**
     * The charge of each zone, and what a heavy order adds.
     *
     * @return array<string, mixed>
     */
    protected function charges(Currency $currency): array
    {
        $grams = fn (int $grams): string => rtrim(rtrim(bcdiv((string) $grams, '1000', 3), '0'), '.');
        $wholesaleGrams = $this->weights->wholesaleIncludedGrams();

        return [
            'rates' => $this->rates->all(),
            // Checkout, a customer's or wholesale, fails closed until every zone has a rate.
            'ready' => $this->deliveryCharges->missingRates() === [],
            'weight' => [
                'included_kg' => $grams($this->weights->includedGrams()),
                'default_item_kg' => $grams($this->weights->defaultItemGrams()),
                'per_kg' => array_map(fn (DeliveryArea $zone) => [
                    'zone' => $zone->value,
                    'amount' => $this->weights->perKg($zone, $currency)->jsonSerialize(),
                    'is_set' => $this->weights->perKg($zone, $currency)->isPositive(),
                ], DeliveryArea::cases()),
                // Wholesale's own figures (D166), each null while it is the normal one.
                'wholesale' => [
                    'included_kg' => $wholesaleGrams === null ? null : $grams($wholesaleGrams),
                    'per_kg' => array_map(fn (DeliveryArea $zone) => [
                        'zone' => $zone->value,
                        'amount' => $this->weights->wholesalePerKg($zone, $currency)?->jsonSerialize(),
                    ], DeliveryArea::cases()),
                ],
            ],
        ];
    }

    /**
     * The districts with their zone and how many areas each zone has.
     *
     * @return array<string, mixed>
     */
    protected function zones(): array
    {
        $counts = AddressArea::query()
            ->join('address_districts', 'address_districts.district_id', '=', 'address_areas.district_id')
            ->where('address_areas.is_active', true)
            ->selectRaw('address_areas.district_id, coalesce(address_areas.zone, address_districts.zone) as in_zone, count(*) as areas')
            ->groupBy('address_areas.district_id', 'in_zone')
            ->toBase()
            ->get();

        return [
            'codes' => array_column(DeliveryArea::cases(), 'value'),
            'areas' => collect(DeliveryArea::cases())->mapWithKeys(fn (DeliveryArea $zone) => [
                $zone->value => (int) $counts->where('in_zone', $zone->value)->sum('areas'),
            ])->all(),
            'districts' => AddressDistrict::query()->orderBy('name_en')->get()->map(fn (AddressDistrict $district) => [
                'id' => $district->district_id,
                'name' => $district->names(),
                'aliases' => $district->aliases,
                'zone' => $district->zone->value,
                'areas' => (int) $counts->where('district_id', $district->district_id)->sum('areas'),
                // Areas with a zone of their own, unlike the district's.
                'apart' => (int) $counts->where('district_id', $district->district_id)->where('in_zone', '!=', $district->zone->value)->sum('areas'),
            ])->all(),
            'issues' => AddressAreaAudit::counts($this->audit->issues()),
        ];
    }

    public function update(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless($actor->can(PermissionCatalogue::name(PermissionModule::DeliverySettings, PermissionAction::ManageSettings)), 403);

        $currency = Currency::base();

        $validated = $request->validate([
            'volumetric_divisor' => ['required', 'integer', 'min:1', 'max:100000'],
            'use_greater_of_actual_and_volumetric' => ['required', 'boolean'],
            'additional_per_kg_charge' => ['required', new DecimalAmountRule],
            'per_box_charge' => ['required', new DecimalAmountRule],
            'fragile_handling_charge' => ['required', new DecimalAmountRule],
            'minimum_charge' => ['required', new DecimalAmountRule],
            'maximum_charge' => ['nullable', new DecimalAmountRule],
            'free_delivery_threshold' => ['nullable', new DecimalAmountRule],
        ]);

        try {
            $this->setSettings->handle(
                $actor,
                volumetricDivisor: (int) $validated['volumetric_divisor'],
                useGreaterOfActualAndVolumetric: (bool) $validated['use_greater_of_actual_and_volumetric'],
                additionalPerKgCharge: DecimalAmount::parse($validated['additional_per_kg_charge'], $currency),
                perBoxCharge: DecimalAmount::parse($validated['per_box_charge'], $currency),
                fragileHandlingCharge: DecimalAmount::parse($validated['fragile_handling_charge'], $currency),
                minimumCharge: DecimalAmount::parse($validated['minimum_charge'], $currency),
                maximumCharge: DecimalAmount::parseOrNull($validated['maximum_charge'] ?? null, $currency),
                freeDeliveryThreshold: DecimalAmount::parseOrNull($validated['free_delivery_threshold'] ?? null, $currency),
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['minimum_charge' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('delivery_settings.admin.settings_saved')]);

        return back();
    }

    public function storeRule(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless($actor->can(PermissionCatalogue::name(PermissionModule::DeliverySettings, PermissionAction::Edit)), 403);

        $currency = Currency::base();

        $validated = $request->validate([
            'weight_from_grams' => ['required', 'integer', 'min:0'],
            'weight_to_grams' => ['nullable', 'integer', 'min:1'],
            'base_charge' => ['required', new DecimalAmountRule],
            'per_kg_charge' => ['nullable', new DecimalAmountRule],
            'area' => ['nullable', 'string', 'max:120'],
            'courier_provider_id' => ['nullable', 'integer', 'exists:courier_providers,id'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['nullable', 'date', 'after:effective_from'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->manageRules->create(
                $actor,
                weightFromGrams: (int) $validated['weight_from_grams'],
                weightToGrams: isset($validated['weight_to_grams']) ? (int) $validated['weight_to_grams'] : null,
                baseCharge: DecimalAmount::parse($validated['base_charge'], $currency),
                perKgCharge: DecimalAmount::parseOrNull($validated['per_kg_charge'] ?? null, $currency),
                effectiveFrom: CarbonImmutable::parse($validated['effective_from']),
                effectiveUntil: isset($validated['effective_until']) ? CarbonImmutable::parse($validated['effective_until']) : null,
                area: $validated['area'] ?? null,
                courierProviderId: $validated['courier_provider_id'] ?? null,
                priority: (int) ($validated['priority'] ?? 0),
                note: $validated['note'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['base_charge' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('delivery_settings.admin.rule_created')]);

        return back();
    }

    public function closeRule(Request $request, string $rule): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless($actor->can(PermissionCatalogue::name(PermissionModule::DeliverySettings, PermissionAction::Edit)), 403);

        /** @var DeliveryChargeRule $record */
        $record = DeliveryChargeRule::query()->where('public_id', $rule)->firstOrFail();

        $this->manageRules->close($actor, $record);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('delivery_settings.admin.rule_closed')]);

        return back();
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }
}
