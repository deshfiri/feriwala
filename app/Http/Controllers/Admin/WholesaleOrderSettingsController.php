<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Wholesale\Data\WholesaleMinimumRules;
use App\Domain\Wholesale\WholesaleMinimums;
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
use Inertia\Response;

/**
 * Admin → Settings → Wholesale order settings (D116): the minimum order rules
 * every wholesale cart and new order is held to.
 *
 * Seen with `wholesale.view`, changed with `wholesale.edit`. A change applies
 * at once to every cart and new order; an order already placed keeps the
 * rules it was placed under.
 */
class WholesaleOrderSettingsController extends Controller
{
    public function __construct(
        protected WholesaleMinimums $minimums,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);

        abort_unless($actor->can(PermissionCatalogue::name(PermissionModule::Wholesale, PermissionAction::View)), 403);

        $settings = $this->minimums->settings();

        return Inertia::render('admin/wholesale-order-settings', [
            'settings' => [
                ...$settings,
                'order_amount' => DecimalAmount::parse($settings['order_amount'], Currency::BDT)->jsonSerialize(),
            ],
            'defaults' => [
                ...WholesaleMinimums::DEFAULTS,
                'order_amount' => DecimalAmount::parse(WholesaleMinimums::DEFAULTS['order_amount'], Currency::BDT)->jsonSerialize(),
            ],
            'can' => ['manage' => $this->canManage($actor)],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless($this->canManage($actor), 403);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'per_product_enabled' => ['required', 'boolean'],
            'per_product' => ['required', 'integer', 'min:1', 'max:'.WholesaleMinimums::MAXIMUM_QUANTITY],
            'order_amount_enabled' => ['required', 'boolean'],
            'order_amount' => ['required', 'string', new DecimalAmountRule(Currency::BDT)],
            'order_quantity_enabled' => ['required', 'boolean'],
            'order_quantity' => ['required', 'integer', 'min:1', 'max:'.WholesaleMinimums::MAXIMUM_QUANTITY],
            'logic' => ['required', Rule::in([WholesaleMinimumRules::LOGIC_OR, WholesaleMinimumRules::LOGIC_AND])],
        ]);

        // A minimum of nothing is no minimum: switch the rule off instead.
        if (! DecimalAmount::parse($validated['order_amount'], Currency::BDT)->isPositive()) {
            throw ValidationException::withMessages(['order_amount' => __('wholesale.settings.amount_positive')]);
        }

        $this->minimums->save([
            'enabled' => (bool) $validated['enabled'],
            'per_product_enabled' => (bool) $validated['per_product_enabled'],
            'per_product' => (int) $validated['per_product'],
            'order_amount_enabled' => (bool) $validated['order_amount_enabled'],
            'order_amount' => (string) $validated['order_amount'],
            'order_quantity_enabled' => (bool) $validated['order_quantity_enabled'],
            'order_quantity' => (int) $validated['order_quantity'],
            'logic' => (string) $validated['logic'],
        ], $actor);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('wholesale.settings.saved')]);

        return back();
    }

    public function reset(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless($this->canManage($actor), 403);

        $this->minimums->reset($actor);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('wholesale.settings.reset_done')]);

        return back();
    }

    protected function canManage(User $actor): bool
    {
        return $actor->can(PermissionCatalogue::name(PermissionModule::Wholesale, PermissionAction::Edit));
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }
}
