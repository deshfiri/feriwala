<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Data\CouponDetails;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Wholesale\Actions\ManageWholesaleProfitRules;
use App\Domain\Wholesale\Models\WholesaleProfitRule;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Rules\DecimalAmountRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Wholesale profit protection, on the Wholesale coupons tab (D124): the
 * general rule, and a category's or a product's own. Whoever may change
 * coupons may change these.
 */
class WholesaleProfitRuleController extends Controller
{
    public function general(Request $request, ManageWholesaleProfitRules $rules): RedirectResponse
    {
        Gate::authorize('update', new Coupon);

        $validated = $request->validate([
            'minimum_profit' => ['nullable', new DecimalAmountRule],
            'minimum_profit_percent' => ['nullable', 'string', 'max:6'],
            'operational_cost' => ['required', new DecimalAmountRule],
        ]);

        $this->attempt(fn () => $rules->saveGeneral(
            $this->actor($request),
            DecimalAmount::parseOrNull($validated['minimum_profit'] ?? null),
            $this->basisPoints($validated['minimum_profit_percent'] ?? null),
            DecimalAmount::parse((string) $validated['operational_cost']),
        ));

        return back()->with('success', __('billing.profit_rules.saved'));
    }

    public function store(Request $request, ManageWholesaleProfitRules $rules): RedirectResponse
    {
        Gate::authorize('update', new Coupon);

        $validated = $request->validate([
            'target' => ['required', Rule::in([WholesaleProfitRule::CATEGORY, WholesaleProfitRule::PRODUCT])],
            'id' => ['required', 'string'],
            'minimum_profit' => ['nullable', new DecimalAmountRule],
            'minimum_profit_percent' => ['nullable', 'string', 'max:6'],
            'operational_cost' => ['nullable', new DecimalAmountRule],
            'coupons_allowed' => ['required', 'boolean'],
        ]);

        $target = $validated['target'] === WholesaleProfitRule::CATEGORY
            ? Category::query()->where('public_id', $validated['id'])->first()
            : Product::query()->where('public_id', $validated['id'])->first();

        if ($target === null) {
            throw ValidationException::withMessages(['id' => __('billing.profit_rules.refused.target')]);
        }

        $this->attempt(fn () => $rules->saveFor(
            $this->actor($request),
            $target,
            DecimalAmount::parseOrNull($validated['minimum_profit'] ?? null),
            $this->basisPoints($validated['minimum_profit_percent'] ?? null),
            DecimalAmount::parseOrNull($validated['operational_cost'] ?? null),
            (bool) $validated['coupons_allowed'],
        ));

        return back()->with('success', __('billing.profit_rules.saved'));
    }

    public function destroy(Request $request, WholesaleProfitRule $rule, ManageWholesaleProfitRules $rules): RedirectResponse
    {
        Gate::authorize('update', new Coupon);

        $this->attempt(fn () => $rules->remove($this->actor($request), $rule));

        return back()->with('success', __('billing.profit_rules.removed'));
    }

    protected function basisPoints(?string $percent): ?int
    {
        if ($percent === null || trim($percent) === '') {
            return null;
        }

        try {
            return CouponDetails::basisPointsFrom($percent);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['minimum_profit_percent' => __('billing.profit_rules.refused.percent')]);
        }
    }

    /**
     * @param  callable(): mixed  $action
     */
    protected function attempt(callable $action): void
    {
        try {
            $action();
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['minimum_profit' => $refused->getMessage()]);
        }
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
