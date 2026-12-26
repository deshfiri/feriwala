<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\AssignCoupon;
use App\Domain\Billing\Actions\ManageCoupons;
use App\Domain\Billing\CouponBudget;
use App\Domain\Billing\Data\CouponDetails;
use App\Domain\Billing\Enums\CouponAudience;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Enums\CouponOverLimit;
use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Enums\RedemptionStatus;
use App\Domain\Billing\Exceptions\CouponRefused;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponAssignment;
use App\Domain\Billing\Models\CouponCategory;
use App\Domain\Billing\Models\CouponEvent;
use App\Domain\Billing\Models\CouponPackage;
use App\Domain\Billing\Models\CouponPartner;
use App\Domain\Billing\Models\CouponProduct;
use App\Domain\Billing\Models\CouponRedemption;
use App\Domain\Billing\PackagePriceProtection;
use App\Domain\Billing\Queries\CouponProductChoices;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Package\Models\Package;
use App\Domain\Wholesale\Models\WholesaleProfitRule;
use App\Domain\Wholesale\WholesaleProfitProtection;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use App\Support\Money\Rules\DecimalAmountRule;
use App\Support\Search\Search;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Coupon Management (D124): Banij's package and wholesale coupons in one
 * place, each module on its own tab and never crossing. A list with figures,
 * filters and a switch for each; one form to make, change or copy one; and a
 * page per coupon with its uses, the partners it was given to and its history.
 */
class CouponController extends Controller
{
    /** The states a coupon is filtered by. */
    public const STATES = ['on', 'scheduled', 'expired', 'used_up', 'off', 'archived'];

    /** Columns the list may sort by; anything else is ignored. */
    public const SORTABLE = ['code', 'effective_from', 'effective_until', 'redeemed_count', 'created_at'];

    public const PER_PAGE = 25;

    public function __construct(protected CouponBudget $budgets) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Coupon::class);

        $module = $this->module($request);
        $search = trim($request->string('search')->toString());
        $state = in_array($request->query('state'), self::STATES, true) ? (string) $request->query('state') : null;
        $package = $request->string('package')->toString();
        $partner = $request->string('partner')->toString();
        $from = $this->day($request->string('from')->toString());
        $to = $this->day($request->string('to')->toString());
        $sort = $request->string('sort')->toString();
        $direction = $request->string('direction')->toString() === 'asc' ? 'asc' : 'desc';
        $now = CarbonImmutable::now();

        $partnerId = $partner === '' ? null : BusinessAccount::query()->where('public_id', $partner)->value('id');
        $packageId = $package === '' ? null : Package::query()->where('slug', $package)->value('id');

        $coupons = Coupon::query()
            ->inModule($module)
            ->with('packageRules.package:id,slug,name')
            ->tap(fn (Builder $query) => Search::in($query, $search, [Search::code('coupons.code'), Search::text('coupons.name')]))
            ->tap(fn (Builder $query) => $this->inState($query, $state, $now))
            ->when($package !== '', fn (Builder $query) => $query->whereHas('packageRules', fn (Builder $rule) => $rule->where('package_id', $packageId ?? 0)->where('rule', CouponPackage::INCLUDE)))
            ->when($partner !== '', fn (Builder $query) => $query->where(fn (Builder $any) => $any
                ->whereHas('partners', fn (Builder $rule) => $rule->where('business_account_id', $partnerId ?? 0)->where('rule', CouponPartner::INCLUDE))
                ->orWhereHas('assignments', fn (Builder $given) => $given->where('business_account_id', $partnerId ?? 0)->whereNull('revoked_at'))
                ->orWhereHas('redemptions', fn (Builder $used) => $used->where('business_account_id', $partnerId ?? 0))))
            // Open at some point between the two days.
            ->when($to !== null, fn (Builder $query) => $query->where('effective_from', '<=', $to?->endOfDay()))
            ->when($from !== null, fn (Builder $query) => $query->where(fn (Builder $open) => $open
                ->whereNull('effective_until')->orWhere('effective_until', '>=', $from?->startOfDay())))
            ->when(
                in_array($sort, self::SORTABLE, true),
                fn (Builder $query) => $query->orderBy($sort, $direction),
                fn (Builder $query) => $query->orderByDesc('id'),
            )
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $sums = $this->sums(array_values($coupons->getCollection()->map(fn (Coupon $coupon) => $coupon->id)->all()));

        /** @var User $actor */
        $actor = $request->user();

        return Inertia::render('admin/coupons/index', [
            'module' => $module->value,
            'modules' => $this->modules(),
            'coupons' => $coupons->through(fn (Coupon $coupon) => $this->row($coupon, $sums[$coupon->id] ?? [], $now)),
            'figures' => $this->figures($module, $now),
            'filters' => [
                'search' => $search === '' ? null : $search,
                'state' => $state,
                'package' => $package === '' ? null : $package,
                'partner' => $partner === '' ? null : $partner,
                'from' => $from?->toDateString(),
                'to' => $to?->toDateString(),
            ],
            'states' => array_map(fn (string $one) => ['value' => $one, 'label' => __('billing.package_coupons.state.'.$one)], self::STATES),
            'choices' => $this->choices($module),
            // Packages no coupon can come off yet, for staff to fix (D124).
            'pricing' => $module === CouponModule::Package ? $this->pricingProblems() : [],
            // What wholesale products must still earn after a coupon (D124).
            'protection' => $module === CouponModule::Wholesale ? $this->protection() : null,
            'can' => $this->abilities($actor),
        ]);
    }

    /**
     * The catalogue's products for a wholesale coupon's picker, a page at a
     * time: `{ data: [{ id, name, sku, image }], has_more }`.
     */
    public function products(Request $request, CouponProductChoices $choices): JsonResponse
    {
        Gate::authorize('viewAny', Coupon::class);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        return new JsonResponse($choices->page((string) ($validated['q'] ?? ''), (int) ($validated['page'] ?? 1)));
    }

    public function show(Request $request, Coupon $coupon): Response
    {
        Gate::authorize('view', $coupon);

        $coupon->load(['packageRules.package:id,slug,name', 'partners.businessAccount:id,public_id,name,partner_number']);
        $now = CarbonImmutable::now();
        $sums = $this->sums([$coupon->id]);
        $figures = $this->budgets->figures($coupon);

        $uses = CouponRedemption::query()
            ->where('coupon_id', $coupon->id)
            ->with(['businessAccount:id,public_id,name,partner_number', 'payment:id,public_id,reference,purpose'])
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (CouponRedemption $use) => [
                'id' => (string) $use->id,
                'partner' => $this->partnerOption($use->businessAccount),
                'payment' => $use->payment === null ? null : [
                    'reference' => $use->payment->reference,
                    'url' => route('admin.payments.show', $use->payment),
                ],
                'status' => $use->status->value,
                'method' => $use->method->value,
                'amount' => $use->amount->jsonSerialize(),
                'requested' => $use->requested_amount !== null && ! $use->requested_amount->equals($use->amount)
                    ? $use->requested_amount->jsonSerialize()
                    : null,
                'version' => $use->coupon_version,
                'at' => ($use->redeemed_at ?? $use->reserved_at ?? $use->created_at)?->toIso8601String(),
            ]);

        $assignments = CouponAssignment::query()
            ->where('coupon_id', $coupon->id)
            ->with(['businessAccount:id,public_id,name,partner_number', 'assigner:id,name'])
            ->withCount(['redemptions as uses' => fn (Builder $query) => $query->whereIn('status', array_map(fn (RedemptionStatus $status) => $status->value, RedemptionStatus::counting()))])
            ->orderByRaw('revoked_at IS NOT NULL')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn (CouponAssignment $given) => [
                'id' => $given->public_id,
                'partner' => $this->partnerOption($given->businessAccount),
                'uses' => (int) $given->getAttribute('uses'),
                'uses_allowed' => $given->uses_allowed,
                'expires_at' => $given->expires_at?->toIso8601String(),
                'note' => $given->note,
                'by' => $given->assigner?->name,
                'at' => $given->created_at?->toIso8601String(),
                'state' => $given->revoked_at !== null ? 'revoked' : ($given->isLive($now) ? 'live' : 'ended'),
            ])->all();

        $history = CouponEvent::query()
            ->where('coupon_id', $coupon->id)
            ->with(['actor:id,name', 'businessAccount:id,public_id,name,partner_number'])
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (CouponEvent $event) => [
                'id' => (string) $event->id,
                'event' => $event->event,
                'label' => __('billing.package_coupons.event.'.$event->event),
                'by' => $event->actor?->name,
                'partner' => $event->businessAccount === null ? null : $event->businessAccount->name,
                'amount' => $event->amount?->jsonSerialize(),
                'version' => $event->details['version'] ?? null,
                'at' => $event->created_at?->toIso8601String(),
            ])->all();

        /** @var User $actor */
        $actor = $request->user();

        return Inertia::render('admin/coupons/show', [
            'coupon' => $this->row($coupon, $sums[$coupon->id] ?? [], $now),
            'figures' => [
                'uses' => $coupon->redeemed_count,
                'given' => $figures['used']->jsonSerialize(),
                'held' => $figures['held']->jsonSerialize(),
                'left' => $figures['left']?->jsonSerialize(),
            ],
            'uses' => $uses,
            'assignments' => $assignments,
            'history' => $history,
            'choices' => $this->choices($coupon->module),
            'can' => $this->abilities($actor, $coupon),
        ]);
    }

    public function store(Request $request, ManageCoupons $manage): RedirectResponse
    {
        Gate::authorize('create', Coupon::class);

        $this->attempt(fn () => $manage->create($this->actor($request), $this->details($request, $this->moduleFrom($request))));

        // Back to the list it was made from, as it was left: the side panel
        // closes over it and its rows come back with the new one (owner, 2026-12-25).
        return back()->with('success', __('billing.package_coupons.created'));
    }

    public function update(Request $request, Coupon $coupon, ManageCoupons $manage): RedirectResponse
    {
        Gate::authorize('update', $coupon);

        $this->attempt(fn () => $manage->update($this->actor($request), $coupon, $this->details($request, $coupon->module)));

        return back()->with('success', __('billing.package_coupons.saved'));
    }

    public function toggle(Request $request, Coupon $coupon, ManageCoupons $manage): RedirectResponse
    {
        Gate::authorize('update', $coupon);

        $validated = $request->validate(['is_active' => ['required', 'boolean']]);

        $manage->setActive($this->actor($request), $coupon, (bool) $validated['is_active']);

        return back();
    }

    public function archive(Request $request, Coupon $coupon, ManageCoupons $manage): RedirectResponse
    {
        Gate::authorize('archive', $coupon);

        $manage->archive($this->actor($request), $coupon);

        return back()->with('success', __('billing.package_coupons.archived'));
    }

    public function restore(Request $request, Coupon $coupon, ManageCoupons $manage): RedirectResponse
    {
        Gate::authorize('archive', $coupon);

        $manage->restore($this->actor($request), $coupon);

        return back()->with('success', __('billing.package_coupons.restored'));
    }

    public function assign(Request $request, Coupon $coupon, AssignCoupon $assign): RedirectResponse
    {
        Gate::authorize('assign', $coupon);

        $validated = $request->validate([
            'partners' => ['required', 'array', 'min:1', 'max:500'],
            'partners.*' => ['string', 'distinct'],
            'uses_allowed' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'expires_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $ids = array_values(BusinessAccount::query()->whereIn('public_id', $validated['partners'])->pluck('id')->map(fn ($id) => (int) $id)->all());

        if (count($ids) !== count($validated['partners'])) {
            throw ValidationException::withMessages(['partners' => __('billing.package_coupons.refused.partners')]);
        }

        $this->attempt(fn () => $assign->handle(
            $this->actor($request),
            $coupon,
            $ids,
            isset($validated['uses_allowed']) ? (int) $validated['uses_allowed'] : null,
            filled($validated['expires_at'] ?? null) ? CarbonImmutable::parse($validated['expires_at']) : null,
            filled($validated['note'] ?? null) ? trim((string) $validated['note']) : null,
        ));

        return back()->with('success', trans_choice('billing.package_coupons.assigned', count($ids)));
    }

    public function revoke(Request $request, Coupon $coupon, CouponAssignment $assignment, AssignCoupon $assign): RedirectResponse
    {
        Gate::authorize('assign', $coupon);
        abort_unless($assignment->coupon_id === $coupon->id, 404);

        $assign->revoke($this->actor($request), $assignment);

        return back()->with('success', __('billing.package_coupons.unassigned'));
    }

    /** The old address of the package list (D118) now opens Coupon Management. */
    public function legacy(): RedirectResponse
    {
        return to_route('admin.coupons.index');
    }

    /**
     * @param  Builder<Coupon>  $query
     */
    protected function inState(Builder $query, ?string $state, CarbonImmutable $now): void
    {
        if ($state === 'archived') {
            $query->whereNotNull('archived_at');

            return;
        }

        $query->whereNull('archived_at');

        $open = fn (Builder $q) => $q->where('is_active', true)
            ->where('effective_from', '<=', $now)
            ->where(fn (Builder $end) => $end->whereNull('effective_until')->orWhere('effective_until', '>', $now));

        match ($state) {
            'off' => $query->where('is_active', false),
            'scheduled' => $query->where('is_active', true)->where('effective_from', '>', $now),
            'expired' => $query->where('is_active', true)->whereNotNull('effective_until')->where('effective_until', '<=', $now),
            'used_up' => $query->tap($open)->whereNotNull('usage_limit')->whereColumn('redeemed_count', '>=', 'usage_limit'),
            'on' => $query->tap($open)->where(fn (Builder $left) => $left->whereNull('usage_limit')->orWhereColumn('redeemed_count', '<', 'usage_limit')),
            default => null,
        };
    }

    /**
     * Given (used) and held amounts, per coupon.
     *
     * @param  list<int>  $ids
     * @return array<int, array{used?: string, held?: string}>
     */
    protected function sums(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $sums = [];

        DB::table('coupon_redemptions')
            ->whereIn('coupon_id', $ids)
            ->whereIn('status', [RedemptionStatus::Redeemed->value, RedemptionStatus::Reserved->value])
            ->groupBy('coupon_id', 'status')
            ->select('coupon_id', 'status', DB::raw('sum(amount) as total'))
            ->get()
            ->each(function ($row) use (&$sums) {
                $sums[(int) $row->coupon_id][$row->status === RedemptionStatus::Redeemed->value ? 'used' : 'held'] = (string) $row->total;
            });

        return $sums;
    }

    /**
     * The module's figure cards.
     *
     * @return array{on: int, uses: int, given: array<string, string>, ended: int}
     */
    protected function figures(CouponModule $module, CarbonImmutable $now): array
    {
        $count = fn (?string $state) => Coupon::query()->inModule($module)->tap(fn (Builder $query) => $this->inState($query, $state, $now))->count();

        $given = DB::table('coupon_redemptions')
            ->join('coupons', 'coupons.id', '=', 'coupon_redemptions.coupon_id')
            ->where('coupons.module', $module->value)
            ->where('coupon_redemptions.status', RedemptionStatus::Redeemed->value)
            ->sum('coupon_redemptions.amount');

        return [
            'on' => $count('on'),
            'uses' => (int) Coupon::query()->inModule($module)->sum('redeemed_count'),
            'given' => Money::fromDecimal((string) $given)->jsonSerialize(),
            'ended' => $count('expired') + $count('used_up') + $count('off'),
        ];
    }

    /**
     * @param  array{used?: string, held?: string}  $sums
     * @return array<string, mixed>
     */
    protected function row(Coupon $coupon, array $sums, CarbonImmutable $now): array
    {
        $percent = $coupon->discount_type === DiscountType::Percentage;
        $currency = Currency::tryFrom($coupon->currency_code) ?? Currency::base();
        $used = Money::fromDecimal($sums['used'] ?? '0', $currency);
        $held = Money::fromDecimal($sums['held'] ?? '0', $currency);
        $left = $coupon->budget_total?->minus($used)->minus($held);

        $state = match (true) {
            $coupon->isArchived() => 'archived',
            ! $coupon->is_active => 'off',
            $coupon->effective_from->isAfter($now) => 'scheduled',
            $coupon->effective_until !== null && ! $coupon->effective_until->isAfter($now) => 'expired',
            $coupon->usage_limit !== null && $coupon->redeemed_count >= $coupon->usage_limit => 'used_up',
            default => 'on',
        };

        $partners = $coupon->relationLoaded('partners') ? $coupon->partners : $coupon->partners()->with('businessAccount:id,public_id,name,partner_number')->get();

        return [
            'id' => $coupon->public_id,
            'module' => $coupon->module->value,
            'code' => $coupon->code,
            'name' => $coupon->name,
            'description' => $coupon->description,
            'type' => $percent ? 'percent' : 'fixed',
            'percent_off' => $percent ? CouponDetails::percentFrom($coupon->value) : null,
            'amount_off' => $percent ? null : $coupon->amount?->jsonSerialize(),
            'applies_to' => $coupon->applies_to->value,
            'included_packages' => $this->packageOptions($coupon, CouponPackage::INCLUDE),
            'excluded_packages' => $this->packageOptions($coupon, CouponPackage::EXCLUDE),
            'purchases' => $coupon->module === CouponModule::Package ? ($coupon->purchases ?? [CouponPurchase::Activation->value]) : [],
            'automatic' => $coupon->automatic,
            'priority' => $coupon->priority,
            'minimum_quantity' => $coupon->minimum_quantity,
            'included_products' => $this->catalogueOptions($coupon, 'productRules', 'product', CouponProduct::INCLUDE),
            'excluded_products' => $this->catalogueOptions($coupon, 'productRules', 'product', CouponProduct::EXCLUDE),
            'included_categories' => $this->catalogueOptions($coupon, 'categoryRules', 'category', CouponCategory::INCLUDE),
            'excluded_categories' => $this->catalogueOptions($coupon, 'categoryRules', 'category', CouponCategory::EXCLUDE),
            'min_spend' => $coupon->minimum_spend?->jsonSerialize(),
            'max_discount' => $coupon->maximum_discount?->jsonSerialize(),
            'usage_limit' => $coupon->usage_limit,
            'per_partner' => $coupon->per_account_limit,
            'audience' => $coupon->audience->value,
            'assigned_only' => $coupon->assigned_only,
            'included_partners' => $partners->where('rule', CouponPartner::INCLUDE)->map(fn (CouponPartner $one) => $this->partnerOption($one->businessAccount))->values()->all(),
            'excluded_partners' => $partners->where('rule', CouponPartner::EXCLUDE)->map(fn (CouponPartner $one) => $this->partnerOption($one->businessAccount))->values()->all(),
            'budget_total' => $coupon->budget_total?->jsonSerialize(),
            'budget_daily' => $coupon->budget_daily?->jsonSerialize(),
            'budget_per_partner' => $coupon->budget_per_partner?->jsonSerialize(),
            'budget_used' => $used->plus($held)->jsonSerialize(),
            'budget_left' => $left === null ? null : ($left->isNegative() ? Money::zero($currency) : $left)->jsonSerialize(),
            'over_limit' => $coupon->over_limit->value,
            'give_back_on_refund' => $coupon->give_back_on_refund,
            'uses' => $coupon->redeemed_count,
            'discount_given' => $used->jsonSerialize(),
            'version' => $coupon->version,
            'starts_at' => $coupon->effective_from->toIso8601String(),
            'expires_at' => $coupon->effective_until?->toIso8601String(),
            'is_active' => $coupon->is_active,
            'archived' => $coupon->isArchived(),
            'state' => $state,
            'url' => route('admin.coupons.show', $coupon),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    protected function packageOptions(Coupon $coupon, string $rule): array
    {
        $rules = $coupon->relationLoaded('packageRules') ? $coupon->packageRules : $coupon->packageRules()->with('package:id,slug,name')->get();

        return array_values($rules->where('rule', $rule)
            ->map(fn (CouponPackage $one) => ['value' => $one->package->slug, 'label' => $one->package->name])
            ->values()
            ->all());
    }

    /**
     * @return list<array{value: string, label: string, sku?: string|null, image?: string|null}>
     */
    protected function catalogueOptions(Coupon $coupon, string $relation, string $target, string $rule): array
    {
        if ($coupon->module !== CouponModule::Wholesale) {
            return [];
        }

        // A chosen product shows as the picker lists it: photo, name and BPC.
        if ($target === 'product') {
            $products = $coupon->productRules()->with('product:id,public_id,name,sku')->where('rule', $rule)->get()
                ->map(fn (CouponProduct $one) => $one->product)
                ->filter()
                ->values()
                ->all();

            return array_map(fn (array $one) => ['value' => $one['id'], 'label' => $one['name'], 'sku' => $one['sku'], 'image' => $one['image']], app(CouponProductChoices::class)->withPhotos($products));
        }

        return array_values($coupon->{$relation}()->with($target.':id,public_id,name')->where('rule', $rule)->get()
            ->map(fn ($one) => ['value' => (string) $one->{$target}?->public_id, 'label' => (string) $one->{$target}?->name])
            ->filter(fn (array $one) => $one['value'] !== '')
            ->values()
            ->all());
    }

    /**
     * The general profit rule and each category's and product's own (D124).
     *
     * @return array<string, mixed>
     */
    protected function protection(): array
    {
        $rules = WholesaleProfitRule::query()->with(['category:id,public_id,name', 'product:id,public_id,name,sku'])->orderBy('scope')->orderBy('id')->get();
        $general = $rules->firstWhere('scope', WholesaleProfitRule::GLOBAL);
        $figures = fn (WholesaleProfitRule $rule) => [
            'minimum_profit' => $rule->minimum_profit?->jsonSerialize(),
            'minimum_profit_percent' => $rule->minimum_profit_basis_points === null ? null : CouponDetails::percentFrom($rule->minimum_profit_basis_points),
            'operational_cost' => $rule->operational_cost?->jsonSerialize(),
            'coupons_allowed' => $rule->coupons_allowed,
        ];

        // A product's own rule shows the product as the picker lists it: photo and BPC.
        $photos = collect(app(CouponProductChoices::class)->withPhotos(
            $rules->map(fn (WholesaleProfitRule $rule) => $rule->product)->filter()->values()->all(),
        ))->keyBy('id');

        return [
            'configured' => app(WholesaleProfitProtection::class)->isConfigured(),
            'general' => $general === null ? null : $figures($general),
            'overrides' => array_values($rules->where('scope', '!=', WholesaleProfitRule::GLOBAL)->map(fn (WholesaleProfitRule $rule) => [
                'id' => $rule->public_id,
                'target' => $rule->scope,
                'target_id' => $rule->scope === WholesaleProfitRule::CATEGORY ? $rule->category?->public_id : $rule->product?->public_id,
                'label' => $rule->scope === WholesaleProfitRule::CATEGORY ? $rule->category?->name : $rule->product?->name,
                'sku' => $rule->scope === WholesaleProfitRule::PRODUCT ? $rule->product?->sku : null,
                'image' => $rule->scope === WholesaleProfitRule::PRODUCT ? ($photos->get((string) $rule->product?->public_id)['image'] ?? null) : null,
                ...$figures($rule),
            ])->values()->all()),
        ];
    }

    /**
     * Packages no coupon can come off until staff fix their price (D124):
     * no minimum selling price yet, or a fee already below it.
     *
     * @return list<array{value: string, label: string, problem: string}>
     */
    protected function pricingProblems(): array
    {
        $protection = app(PackagePriceProtection::class);

        return array_values(Package::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (Package $package) => ['value' => $package->slug, 'label' => $package->name, 'problem' => $protection->problem($package)])
            ->filter(fn (array $row) => $row['problem'] !== null)
            ->values()
            ->all());
    }

    /**
     * @return array{value: string, label: string, note: string|null}
     */
    protected function partnerOption(?BusinessAccount $account): array
    {
        return [
            'value' => (string) $account?->public_id,
            'label' => (string) ($account->name ?? __('billing.package_coupons.partner_gone')),
            'note' => $account?->partner_number,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function choices(CouponModule $module): array
    {
        return [
            'scopes' => array_map(fn (CouponScope $scope) => ['value' => $scope->value, 'label' => __('billing.package_coupons.scope.'.$scope->value)], $module->scopes()),
            'packages' => Package::query()->orderBy('sort_order')->orderBy('id')->get(['id', 'slug', 'name'])
                ->map(fn (Package $package) => ['value' => $package->slug, 'label' => $package->name])->all(),
            'partners' => BusinessAccount::query()->orderBy('name')->limit(5000)->get(['id', 'public_id', 'name', 'partner_number'])
                ->map(fn (BusinessAccount $account) => $this->partnerOption($account))->all(),
            'audiences' => array_map(fn (CouponAudience $one) => ['value' => $one->value, 'label' => __('billing.package_coupons.audience.'.$one->value)], CouponAudience::cases()),
            'over_limits' => array_map(fn (CouponOverLimit $one) => ['value' => $one->value, 'label' => __('billing.package_coupons.over_limit.'.$one->value)], CouponOverLimit::cases()),
            'products' => $module === CouponModule::Wholesale
                ? Product::query()->orderBy('name')->limit(5000)->get(['id', 'public_id', 'name', 'sku'])
                    ->map(fn (Product $product) => ['value' => $product->public_id, 'label' => $product->name, 'note' => $product->sku])->all()
                : [],
            'categories' => $module === CouponModule::Wholesale
                ? Category::query()->orderBy('name')->get(['id', 'public_id', 'name'])
                    ->map(fn (Category $category) => ['value' => $category->public_id, 'label' => $category->name, 'note' => null])->all()
                : [],
            'purchases' => $module === CouponModule::Package
                ? array_map(fn (CouponPurchase $one) => ['value' => $one->value, 'label' => __('billing.package_coupons.purchase.'.$one->value)], CouponPurchase::cases())
                : [],
        ];
    }

    /**
     * The module tabs. Wholesale coupons are listed once Banij offers them (D44, D124).
     *
     * @return list<array{value: string, label: string}>
     */
    protected function modules(): array
    {
        $modules = [CouponModule::Package];

        if (config('payment.platform_coupons')) {
            $modules[] = CouponModule::Wholesale;
        }

        return array_map(fn (CouponModule $one) => ['value' => $one->value, 'label' => __('billing.package_coupons.module.'.$one->value)], $modules);
    }

    protected function module(Request $request): CouponModule
    {
        $module = CouponModule::tryFrom($request->string('module')->toString()) ?? CouponModule::Package;

        return $module === CouponModule::Wholesale && ! config('payment.platform_coupons') ? CouponModule::Package : $module;
    }

    protected function moduleFrom(Request $request): CouponModule
    {
        $module = CouponModule::tryFrom($request->string('module')->toString()) ?? CouponModule::Package;

        if ($module === CouponModule::Wholesale && ! config('payment.platform_coupons')) {
            throw ValidationException::withMessages(['module' => __('billing.package_coupons.refused.wholesale_off')]);
        }

        return $module;
    }

    /**
     * @return array<string, bool>
     */
    protected function abilities(User $actor, ?Coupon $coupon = null): array
    {
        return [
            'create' => $actor->can('create', Coupon::class),
            'edit' => $coupon === null ? $actor->can('update', new Coupon) : $actor->can('update', $coupon),
            'archive' => $coupon === null ? $actor->can('archive', new Coupon) : $actor->can('archive', $coupon),
            'assign' => $coupon === null ? $actor->can('assign', new Coupon) : $actor->can('assign', $coupon),
        ];
    }

    protected function details(Request $request, CouponModule $module): CouponDetails
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['nullable', 'string', 'max:191'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => ['required', 'string', 'max:20'],
            'applies_to' => ['required', Rule::in(array_map(fn (CouponScope $scope) => $scope->value, $module->scopes()))],
            'package' => ['nullable', 'string', Rule::exists(Package::class, 'slug')],
            'included_packages' => ['nullable', 'array', 'max:200'],
            'included_packages.*' => ['string', 'distinct', Rule::exists(Package::class, 'slug')],
            'excluded_packages' => ['nullable', 'array', 'max:200'],
            'excluded_packages.*' => ['string', 'distinct', Rule::exists(Package::class, 'slug')],
            'purchases' => ['nullable', 'array'],
            'purchases.*' => ['string', 'distinct', Rule::enum(CouponPurchase::class)],
            'automatic' => ['sometimes', 'boolean'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'minimum_quantity' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'included_products' => ['nullable', 'array', 'max:5000'],
            'included_products.*' => ['string', 'distinct'],
            'excluded_products' => ['nullable', 'array', 'max:5000'],
            'excluded_products.*' => ['string', 'distinct'],
            'included_categories' => ['nullable', 'array', 'max:1000'],
            'included_categories.*' => ['string', 'distinct'],
            'excluded_categories' => ['nullable', 'array', 'max:1000'],
            'excluded_categories.*' => ['string', 'distinct'],
            'min_spend' => ['nullable', new DecimalAmountRule],
            'max_discount' => ['nullable', new DecimalAmountRule],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'per_partner' => ['nullable', 'integer', 'min:1'],
            'audience' => ['nullable', Rule::enum(CouponAudience::class)],
            'assigned_only' => ['sometimes', 'boolean'],
            'included_partners' => ['nullable', 'array', 'max:5000'],
            'included_partners.*' => ['string', 'distinct'],
            'excluded_partners' => ['nullable', 'array', 'max:5000'],
            'excluded_partners.*' => ['string', 'distinct'],
            'budget_total' => ['nullable', new DecimalAmountRule],
            'budget_daily' => ['nullable', new DecimalAmountRule],
            'budget_per_partner' => ['nullable', new DecimalAmountRule],
            'over_limit' => ['nullable', Rule::enum(CouponOverLimit::class)],
            'give_back_on_refund' => ['sometimes', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'code.regex' => __('billing.package_coupons.refused.code_letters'),
        ]);

        $percent = $validated['type'] === 'percent';

        try {
            $basisPoints = $percent ? CouponDetails::basisPointsFrom($validated['value']) : 0;
            $amount = $percent ? null : DecimalAmount::parse($validated['value']);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['value' => $refused->getMessage()]);
        }

        $code = mb_strtoupper(trim($validated['code']));

        return new CouponDetails(
            code: $code,
            name: trim((string) ($validated['name'] ?? '')) ?: $code,
            type: $percent ? DiscountType::Percentage : DiscountType::Fixed,
            basisPoints: $basisPoints,
            amount: $amount,
            appliesTo: CouponScope::from($validated['applies_to']),
            // Packages are chosen in the lists below (D124); the single package is gone.
            packageId: null,
            minimumSpend: DecimalAmount::parseOrNull($validated['min_spend'] ?? null),
            maximumDiscount: DecimalAmount::parseOrNull($validated['max_discount'] ?? null),
            usageLimit: isset($validated['usage_limit']) ? (int) $validated['usage_limit'] : null,
            perAccountLimit: isset($validated['per_partner']) ? (int) $validated['per_partner'] : null,
            effectiveFrom: filled($validated['starts_at'] ?? null) ? CarbonImmutable::parse($validated['starts_at']) : CarbonImmutable::now(),
            effectiveUntil: filled($validated['expires_at'] ?? null) ? CarbonImmutable::parse($validated['expires_at']) : null,
            isActive: (bool) ($validated['is_active'] ?? true),
            description: filled($validated['description'] ?? null) ? trim((string) $validated['description']) : null,
            audience: CouponAudience::tryFrom((string) ($validated['audience'] ?? '')) ?? CouponAudience::Anyone,
            assignedOnly: (bool) ($validated['assigned_only'] ?? false),
            budgetTotal: DecimalAmount::parseOrNull($validated['budget_total'] ?? null),
            budgetDaily: DecimalAmount::parseOrNull($validated['budget_daily'] ?? null),
            budgetPerPartner: DecimalAmount::parseOrNull($validated['budget_per_partner'] ?? null),
            overLimit: CouponOverLimit::tryFrom((string) ($validated['over_limit'] ?? '')) ?? CouponOverLimit::Reduce,
            giveBackOnRefund: (bool) ($validated['give_back_on_refund'] ?? true),
            includedPartnerIds: $this->partnerIds($validated['included_partners'] ?? [], 'included_partners'),
            excludedPartnerIds: $this->partnerIds($validated['excluded_partners'] ?? [], 'excluded_partners'),
            purchases: $module === CouponModule::Package
                ? array_values(array_key_exists('purchases', $validated) ? ($validated['purchases'] ?? []) : [CouponPurchase::Activation->value])
                : [],
            // A package coupon's packages; a wholesale coupon's partners' packages.
            includedPackageIds: $this->packageIds([...($validated['included_packages'] ?? []), ...(filled($validated['package'] ?? null) ? [$validated['package']] : [])]),
            excludedPackageIds: $this->packageIds($validated['excluded_packages'] ?? []),
            automatic: (bool) ($validated['automatic'] ?? false),
            priority: (int) ($validated['priority'] ?? 0),
            minimumQuantity: $module === CouponModule::Wholesale && isset($validated['minimum_quantity']) ? (int) $validated['minimum_quantity'] : null,
            includedProductIds: $module === CouponModule::Wholesale ? $this->catalogueIds(Product::class, $validated['included_products'] ?? [], 'included_products') : [],
            excludedProductIds: $module === CouponModule::Wholesale ? $this->catalogueIds(Product::class, $validated['excluded_products'] ?? [], 'excluded_products') : [],
            includedCategoryIds: $module === CouponModule::Wholesale ? $this->catalogueIds(Category::class, $validated['included_categories'] ?? [], 'included_categories') : [],
            excludedCategoryIds: $module === CouponModule::Wholesale ? $this->catalogueIds(Category::class, $validated['excluded_categories'] ?? [], 'excluded_categories') : [],
        );
    }

    /**
     * @param  array<int, string>  $publicIds
     * @return list<int>
     */
    protected function partnerIds(array $publicIds, string $field): array
    {
        if ($publicIds === []) {
            return [];
        }

        $ids = BusinessAccount::query()->whereIn('public_id', $publicIds)->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (count($ids) !== count($publicIds)) {
            throw ValidationException::withMessages([$field => __('billing.package_coupons.refused.partners')]);
        }

        sort($ids);

        return $ids;
    }

    /**
     * @param  class-string<Product|Category>  $model
     * @param  array<int, string>  $publicIds
     * @return list<int>
     */
    protected function catalogueIds(string $model, array $publicIds, string $field): array
    {
        if ($publicIds === []) {
            return [];
        }

        $ids = array_values($model::query()->whereIn('public_id', array_unique($publicIds))->pluck('id')->map(fn ($id) => (int) $id)->all());

        if (count($ids) !== count(array_unique($publicIds))) {
            throw ValidationException::withMessages([$field => __('billing.package_coupons.refused.catalogue')]);
        }

        sort($ids);

        return $ids;
    }

    /**
     * @param  array<int, string>  $slugs
     * @return list<int>
     */
    protected function packageIds(array $slugs): array
    {
        if ($slugs === []) {
            return [];
        }

        $ids = array_values(Package::query()->whereIn('slug', array_unique($slugs))->pluck('id')->map(fn ($id) => (int) $id)->all());
        sort($ids);

        return $ids;
    }

    protected function day(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        return CarbonImmutable::parse($value, (string) config('app.timezone'));
    }

    /**
     * @param  callable(): mixed  $action
     */
    protected function attempt(callable $action): mixed
    {
        try {
            return $action();
        } catch (CouponRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
