<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Location\Actions\ManageAddressAreas;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\AddressDistrict;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Location\Queries\AddressAreaAudit;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Search\Search;
use Illuminate\Contracts\Database\Query\Builder as AnyBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Admin → Delivery settings → Areas (D46): finding districts and areas, and
 * putting them in a delivery zone, one at a time or many at once.
 */
class DeliveryZoneController extends Controller
{
    public const PER_PAGE = 50;

    /** The most areas one bulk change may name one by one; more go by filter. */
    public const MAX_PICKED = 1000;

    public function __construct(
        protected ManageAddressAreas $manage,
        protected AddressAreaAudit $audit,
    ) {}

    /**
     * Areas matching a search, a page at a time.
     */
    public function areas(Request $request): JsonResponse
    {
        $this->allowed($request, PermissionAction::View);

        $filter = $request->validate($this->filterRules());
        $issues = $this->audit->issues();

        $page = $this->matching($filter, $issues)
            ->with(['addressDistrict', 'upazila'])
            ->orderBy('name_en')
            ->orderBy('id')
            ->paginate(self::PER_PAGE);

        $suggested = AddressDistrict::query()
            ->whereIn('district_id', $page->getCollection()->pluck('suggested_district_id')->filter()->unique())
            ->pluck('name_en', 'district_id');

        return new JsonResponse([
            'data' => $page->getCollection()->map(fn (AddressArea $area) => [
                'id' => $area->id,
                'key' => $area->area_key,
                'name' => $area->names(),
                'name_bn' => $area->name_bn,
                'district' => ['id' => $area->district_id, 'name' => $area->addressDistrict?->names() ?? ['en' => '', 'bn' => '']],
                'zone' => ($area->zone ?? $area->addressDistrict->zone ?? DeliveryArea::unclassified())->value,
                'own_zone' => $area->zone?->value,
                'is_active' => $area->is_active,
                'issues' => $issues[$area->id] ?? [],
                'similar_to' => $area->similar_to,
                'suggested_district' => $area->suggested_district_id === null ? null : [
                    'id' => $area->suggested_district_id,
                    'name' => $suggested[$area->suggested_district_id] ?? '',
                ],
            ])->values(),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
            'issue_counts' => AddressAreaAudit::counts($issues),
        ]);
    }

    /** Put one or more districts in a zone. */
    public function zoneDistricts(Request $request): RedirectResponse
    {
        $actor = $this->allowed($request, PermissionAction::Edit);

        $validated = $request->validate([
            'districts' => ['required', 'array', 'min:1', 'max:64'],
            'districts.*' => ['integer', 'distinct', Rule::exists('address_districts', 'district_id')],
            'zone' => ['required', Rule::enum(DeliveryArea::class)],
        ]);

        $moved = $this->manage->zoneDistricts($actor, array_values(array_map(intval(...), $validated['districts'])), DeliveryArea::from($validated['zone']));

        return $this->saved(__('delivery_zones.flash.districts_moved', ['count' => $moved]));
    }

    /** Put the picked areas, or every area a search found, in a zone. */
    public function zoneAreas(Request $request): RedirectResponse
    {
        $actor = $this->allowed($request, PermissionAction::Edit);

        $validated = $request->validate([
            // `district` gives them back to their district's zone.
            'zone' => ['required', Rule::in([...array_column(DeliveryArea::cases(), 'value'), 'district'])],
            'areas' => ['required_without:all', 'array', 'max:'.self::MAX_PICKED],
            'areas.*' => ['integer', 'distinct'],
            'all' => ['sometimes', 'boolean'],
            ...$this->filterRules('filter.'),
        ]);

        $zone = DeliveryArea::tryFrom($validated['zone']);
        $ids = ($validated['all'] ?? false)
            ? $this->matching($validated['filter'] ?? [], $this->audit->issues())->pluck('id')->all()
            : array_map(intval(...), $validated['areas'] ?? []);

        $moved = $this->manage->zoneAreas($actor, array_values($ids), $zone);

        return $this->saved(__('delivery_zones.flash.areas_moved', ['count' => $moved]));
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->allowed($request, PermissionAction::Edit);
        $validated = $request->validate([
            ...$this->areaRules(),
            'zone' => ['nullable', Rule::enum(DeliveryArea::class)],
        ]);

        /** @var BdLocation $district */
        $district = BdLocation::query()->findOrFail((int) $validated['district']);

        $this->manage->create($actor, $district, [
            'name_en' => $validated['name_en'],
            'name_bn' => $validated['name_bn'] ?? null,
            'zone' => DeliveryArea::tryFrom($validated['zone'] ?? ''),
        ]);

        return $this->saved(__('delivery_zones.flash.area_added'));
    }

    public function update(Request $request, AddressArea $area): RedirectResponse
    {
        $actor = $this->allowed($request, PermissionAction::Edit);
        $validated = $request->validate([...$this->areaRules(), 'is_active' => ['required', 'boolean']]);

        $this->manage->update($actor, $area, [
            'name_en' => $validated['name_en'],
            'name_bn' => $validated['name_bn'] ?? null,
            'district_id' => (int) $validated['district'],
            'is_active' => (bool) $validated['is_active'],
        ]);

        return $this->saved(__('delivery_zones.flash.area_saved'));
    }

    /** What the check asked about these areas was looked at; they stay as they are. */
    public function accept(Request $request): RedirectResponse
    {
        $actor = $this->allowed($request, PermissionAction::Edit);
        $validated = $request->validate([
            'areas' => ['required', 'array', 'min:1', 'max:'.self::MAX_PICKED],
            'areas.*' => ['integer', 'distinct'],
        ]);

        $this->manage->accept($actor, array_values(array_map(intval(...), $validated['areas'])));

        return $this->saved(__('delivery_zones.flash.accepted'));
    }

    /**
     * @param  array<string, mixed>  $filter
     * @param  array<int, list<string>>  $issues
     * @return Builder<AddressArea>
     */
    protected function matching(array $filter, array $issues): Builder
    {
        $search = trim((string) ($filter['search'] ?? ''));
        $issue = $filter['issue'] ?? null;
        $zone = $filter['zone'] ?? null;

        return AddressArea::query()
            ->when(isset($filter['district']), fn (Builder $query) => $query->where('address_areas.district_id', (int) $filter['district']))
            // Each word in the area's or its district's name, English or Bangla, or an old spelling of either.
            ->tap(fn (Builder $query) => Search::in($query, $search, [
                Search::text('address_areas.name_en'),
                Search::text('address_areas.name_bn'),
                Search::custom(word: fn (AnyBuilder $any, string $word) => $any
                    ->orWhereRaw('address_areas.aliases::text ilike ?', [Search::contains($word)])
                    ->orWhereIn('address_areas.district_id', AddressDistrict::query()
                        ->select('district_id')
                        ->where(fn (Builder $district) => $district
                            ->where('name_en', 'ilike', Search::contains($word))
                            ->orWhere('name_bn', 'ilike', Search::contains($word))
                            ->orWhereRaw('aliases::text ilike ?', [Search::contains($word)])))),
            ]))
            ->when(is_string($zone) && $zone !== '', fn (Builder $query) => $query->where(fn (Builder $any) => $any
                ->where('address_areas.zone', $zone)
                ->orWhere(fn (Builder $follows) => $follows
                    ->whereNull('address_areas.zone')
                    ->whereHas('addressDistrict', fn (Builder $district) => $district->where('zone', $zone)))))
            ->when(is_string($issue) && $issue !== '', fn (Builder $query) => $query->whereIn(
                'address_areas.id',
                array_keys(array_filter($issues, fn (array $found) => in_array($issue, $found, true))),
            ))
            ->when(($filter['status'] ?? null) === 'off', fn (Builder $query) => $query->where('address_areas.is_active', false))
            ->when(($filter['status'] ?? null) === 'on', fn (Builder $query) => $query->where('address_areas.is_active', true));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function filterRules(string $prefix = ''): array
    {
        return [
            $prefix.'search' => ['nullable', 'string', 'max:120'],
            $prefix.'district' => ['nullable', 'integer'],
            $prefix.'zone' => ['nullable', Rule::enum(DeliveryArea::class)],
            $prefix.'issue' => ['nullable', Rule::in(AddressAreaAudit::ISSUES)],
            $prefix.'status' => ['nullable', Rule::in(['on', 'off'])],
            ...($prefix === '' ? ['page' => ['nullable', 'integer', 'min:1']] : []),
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function areaRules(): array
    {
        return [
            'name_en' => ['required', 'string', 'max:120'],
            'name_bn' => ['nullable', 'string', 'max:120'],
            'district' => ['required', 'integer', Rule::exists('address_districts', 'district_id')],
        ];
    }

    protected function saved(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    protected function allowed(Request $request, PermissionAction $action): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);
        abort_unless($user->can(PermissionCatalogue::name(PermissionModule::DeliverySettings, $action)), 403);

        return $user;
    }
}
