<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Actions\ManageCoupons;
use App\Domain\Billing\Data\CouponDetails;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Exceptions\CouponRefused;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Enums\RedemptionStatus;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponRedemption;
use App\Domain\Package\Models\Package;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Money;
use App\Support\Money\Rules\DecimalAmountRule;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Banij's coupons for the package payment, issued from the admin panel
 * (Project Owner, 2026-12-23; D118). Laid out as a website's coupons are: a
 * list with a switch for each, and one form to make or change one.
 */
class PackageCouponController extends Controller
{
    /** The states a coupon is filtered by. */
    public const STATES = ['on', 'scheduled', 'expired', 'used_up', 'off'];

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Package::class);

        $search = trim($request->string('search')->toString());
        $state = in_array($request->query('state'), self::STATES, true) ? (string) $request->query('state') : null;

        $given = CouponRedemption::query()
            ->where('status', RedemptionStatus::Redeemed->value)
            ->selectRaw('coupon_id, sum(amount) as total')
            ->groupBy('coupon_id')
            ->pluck('total', 'coupon_id');

        $all = Coupon::query()
            ->whereIn('applies_to', array_map(fn (CouponScope $scope) => $scope->value, self::scopes()))
            ->with('package:id,slug,name')
            ->orderByDesc('id')
            ->get();

        $rows = $all->map(fn (Coupon $coupon) => $this->row($coupon, (string) ($given[$coupon->id] ?? '0')));

        $shown = $rows->filter(fn (array $row) => ($state === null || $row['state'] === $state)
            && ($search === '' || str_contains(mb_strtolower($row['code'].' '.$row['name']), mb_strtolower($search))));

        /** @var User $actor */
        $actor = $request->user();

        return Inertia::render('admin/package-coupons', [
            'coupons' => $shown->values()->all(),
            // Where things stand, in Banij's figure cards.
            'figures' => [
                'on' => $rows->where('state', 'on')->count(),
                'uses' => (int) $all->sum('redeemed_count'),
                'given' => Money::fromDecimal($this->sum($given->all()))->jsonSerialize(),
                'ended' => $rows->whereIn('state', ['expired', 'used_up', 'off'])->count(),
            ],
            'filters' => ['search' => $search === '' ? null : $search, 'state' => $state],
            'states' => array_map(fn (string $one) => ['value' => $one, 'label' => __('billing.package_coupons.state.'.$one)], self::STATES),
            'choices' => [
                'scopes' => array_map(fn (CouponScope $scope) => ['value' => $scope->value, 'label' => __('billing.package_coupons.scope.'.$scope->value)], self::scopes()),
                'packages' => Package::query()->orderBy('sort_order')->orderBy('id')->get(['id', 'slug', 'name'])
                    ->map(fn (Package $package) => ['value' => $package->slug, 'label' => $package->name])->all(),
            ],
            'can' => ['manage' => $actor->can('create', Package::class)],
        ]);
    }

    public function store(Request $request, ManageCoupons $manage): RedirectResponse
    {
        Gate::authorize('create', Package::class);

        $this->attempt(fn () => $manage->create($this->actor($request), $this->details($request)));

        return back()->with('success', __('billing.package_coupons.created'));
    }

    public function update(Request $request, Coupon $coupon, ManageCoupons $manage): RedirectResponse
    {
        Gate::authorize('create', Package::class);
        abort_unless(in_array($coupon->applies_to, self::scopes(), true), 404);

        $this->attempt(fn () => $manage->update($this->actor($request), $coupon, $this->details($request)));

        return back()->with('success', __('billing.package_coupons.saved'));
    }

    public function toggle(Request $request, Coupon $coupon, ManageCoupons $manage): RedirectResponse
    {
        Gate::authorize('create', Package::class);
        abort_unless(in_array($coupon->applies_to, self::scopes(), true), 404);

        $validated = $request->validate(['is_active' => ['required', 'boolean']]);

        $manage->setActive($this->actor($request), $coupon, (bool) $validated['is_active']);

        return back();
    }

    /**
     * What a package coupon may come off (D118): fees, never wholesale goods.
     *
     * @return list<CouponScope>
     */
    public static function scopes(): array
    {
        return [CouponScope::PackageFee, CouponScope::Fees, CouponScope::RegistrationFee];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Coupon $coupon, string $given): array
    {
        $now = CarbonImmutable::now();
        $percent = $coupon->discount_type === DiscountType::Percentage;

        $state = match (true) {
            ! $coupon->is_active => 'off',
            $coupon->effective_from->isAfter($now) => 'scheduled',
            $coupon->effective_until !== null && $coupon->effective_until->isBefore($now) => 'expired',
            $coupon->usage_limit !== null && $coupon->redeemed_count >= $coupon->usage_limit => 'used_up',
            default => 'on',
        };

        return [
            'id' => $coupon->public_id,
            'code' => $coupon->code,
            'name' => $coupon->name,
            'type' => $percent ? 'percent' : 'fixed',
            'percent_off' => $percent ? CouponDetails::percentFrom($coupon->value) : null,
            'amount_off' => $percent ? null : $coupon->amount?->jsonSerialize(),
            'applies_to' => $coupon->applies_to->value,
            'package' => $coupon->package === null ? null : ['value' => $coupon->package->slug, 'label' => $coupon->package->name],
            'min_spend' => $coupon->minimum_spend?->jsonSerialize(),
            'max_discount' => $coupon->maximum_discount?->jsonSerialize(),
            'usage_limit' => $coupon->usage_limit,
            'per_partner' => $coupon->per_account_limit,
            'uses' => $coupon->redeemed_count,
            'discount_given' => Money::fromDecimal($given, Currency::tryFrom($coupon->currency_code) ?? Currency::base())->jsonSerialize(),
            'starts_at' => $coupon->effective_from->toIso8601String(),
            'expires_at' => $coupon->effective_until?->toIso8601String(),
            'is_active' => $coupon->is_active,
            'state' => $state,
        ];
    }

    /**
     * @param  array<int|string, mixed>  $totals
     */
    private function sum(array $totals): string
    {
        $sum = Money::zero();

        foreach ($totals as $total) {
            $sum = $sum->plus(Money::fromDecimal((string) $total));
        }

        return $sum->amount;
    }

    private function details(Request $request): CouponDetails
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'name' => ['nullable', 'string', 'max:191'],
            'type' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => ['required', 'string', 'max:20'],
            'applies_to' => ['required', Rule::in(array_map(fn (CouponScope $scope) => $scope->value, self::scopes()))],
            'package' => ['nullable', 'string', Rule::exists(Package::class, 'slug')],
            'min_spend' => ['nullable', new DecimalAmountRule],
            'max_discount' => ['nullable', new DecimalAmountRule],
            'usage_limit' => ['nullable', 'integer', 'min:1'],
            'per_partner' => ['nullable', 'integer', 'min:1'],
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
            packageId: filled($validated['package'] ?? null) ? Package::query()->where('slug', $validated['package'])->value('id') : null,
            minimumSpend: DecimalAmount::parseOrNull($validated['min_spend'] ?? null),
            maximumDiscount: DecimalAmount::parseOrNull($validated['max_discount'] ?? null),
            usageLimit: isset($validated['usage_limit']) ? (int) $validated['usage_limit'] : null,
            perAccountLimit: isset($validated['per_partner']) ? (int) $validated['per_partner'] : null,
            effectiveFrom: filled($validated['starts_at'] ?? null) ? CarbonImmutable::parse($validated['starts_at']) : CarbonImmutable::now(),
            effectiveUntil: filled($validated['expires_at'] ?? null) ? CarbonImmutable::parse($validated['expires_at']) : null,
            isActive: (bool) ($validated['is_active'] ?? true),
        );
    }

    /**
     * @param  callable(): mixed  $action
     */
    private function attempt(callable $action): void
    {
        try {
            $action();
        } catch (CouponRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
