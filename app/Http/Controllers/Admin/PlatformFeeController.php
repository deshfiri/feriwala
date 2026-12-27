<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Policies\BillingSettingsPolicy;
use App\Domain\PlatformFee\Actions\ChangePlatformFeeRates;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Http\Controllers\Controller;
use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Admin → Settings → Payments: what the Platform fee is (D140). Behind the
 * permission that prices Banij's other fees, and a password, because it changes
 * what every order not yet paid earns.
 */
class PlatformFeeController extends Controller
{
    public function update(Request $request, ChangePlatformFeeRates $change): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && BillingSettingsPolicy::canManage($actor), 403);

        $isRate = function (string $attribute, mixed $value, Closure $fail): void {
            if (PlatformFeeRates::percent($value) === null) {
                $fail((string) __('platform_fee.settings.percent_invalid', ['max' => PlatformFeeRates::MAX_PERCENT]));
            }
        };

        $rules = [];

        foreach (PlatformFeeCategory::cases() as $category) {
            $rules["rates.{$category->value}.enabled"] = ['required', 'boolean'];
            $rules["rates.{$category->value}.percent"] = ['bail', 'required', $isRate];
        }

        /** @var array{rates: array<string, array{enabled: mixed, percent: string}>} $validated */
        $validated = $request->validate($rules);

        $change->handle($actor, array_map(fn (array $rate): array => [
            'enabled' => filter_var($rate['enabled'], FILTER_VALIDATE_BOOLEAN),
            'percent' => $rate['percent'],
        ], $validated['rates']));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('platform_fee.settings.saved')]);

        return back();
    }
}
