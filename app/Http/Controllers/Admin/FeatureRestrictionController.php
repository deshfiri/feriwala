<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Restriction\Actions\ApplyFeatureRestrictions;
use App\Domain\Restriction\Actions\ChangeFeatureRestriction;
use App\Domain\Restriction\Actions\RemoveFeatureRestrictions;
use App\Domain\Restriction\Data\RestrictionRequest;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\Enums\RestrictionLength;
use App\Domain\Restriction\Exceptions\RestrictionRefused;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Security\ConfirmInPlace;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Staff restricting single features of a partner or a vendor, from the
 * Restrictions panel on its page (D137): several at once each for its own
 * length, a new end for one, or ending several. Every change needs a reason;
 * Wallet Withdrawal, Storefront Access and a vendor's withdrawals also need the
 * password confirmed.
 */
class FeatureRestrictionController extends Controller
{
    public function storeForPartner(Request $request, BusinessAccount $account, ApplyFeatureRestrictions $apply): RedirectResponse
    {
        Gate::authorize('restrictFeatures', $account);

        return $this->apply($request, $account, $apply);
    }

    public function updateForPartner(Request $request, BusinessAccount $account, FeatureRestriction $restriction, ChangeFeatureRestriction $change): RedirectResponse
    {
        Gate::authorize('restrictFeatures', $account);
        abort_unless($restriction->business_account_id === $account->id, 404);

        return $this->change($request, $restriction, $change);
    }

    public function removeForPartner(Request $request, BusinessAccount $account, RemoveFeatureRestrictions $remove): RedirectResponse
    {
        Gate::authorize('restrictFeatures', $account);

        return $this->remove($request, $account, $remove);
    }

    public function storeForVendor(Request $request, Supplier $supplier, ApplyFeatureRestrictions $apply): RedirectResponse
    {
        Gate::authorize('restrictFeatures', $supplier);

        return $this->apply($request, $supplier, $apply);
    }

    public function updateForVendor(Request $request, Supplier $supplier, FeatureRestriction $restriction, ChangeFeatureRestriction $change): RedirectResponse
    {
        Gate::authorize('restrictFeatures', $supplier);
        abort_unless($restriction->supplier_id === $supplier->id, 404);

        return $this->change($request, $restriction, $change);
    }

    public function removeForVendor(Request $request, Supplier $supplier, RemoveFeatureRestrictions $remove): RedirectResponse
    {
        Gate::authorize('restrictFeatures', $supplier);

        return $this->remove($request, $supplier, $remove);
    }

    protected function apply(Request $request, BusinessAccount|Supplier $subject, ApplyFeatureRestrictions $apply): RedirectResponse
    {
        $validated = $request->validate([
            'restrictions' => ['required', 'array', 'min:1', 'max:'.count(RestrictedFeature::cases())],
            'restrictions.*.feature' => ['required', 'distinct', Rule::enum(RestrictedFeature::class)],
            'restrictions.*.length' => ['required', Rule::enum(RestrictionLength::class)],
            'restrictions.*.ends_at' => ['nullable', 'required_if:restrictions.*.length,'.RestrictionLength::Custom->value, 'date'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $requests = array_map(fn (array $item) => new RestrictionRequest(
            RestrictedFeature::from($item['feature']),
            RestrictionLength::from($item['length']),
            $this->customEnd($item['ends_at'] ?? null),
        ), array_values($validated['restrictions']));

        $this->confirmWhenSensitive($request, array_map(fn (RestrictionRequest $item) => $item->feature, $requests));

        try {
            $rows = $apply->handle($this->staff($request), $subject, $requests, $validated['reason']);
        } catch (RestrictionRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', trans_choice('restriction.flash.applied', count($rows)));
    }

    protected function change(Request $request, FeatureRestriction $restriction, ChangeFeatureRestriction $change): RedirectResponse
    {
        $validated = $request->validate([
            'length' => ['required', Rule::enum(RestrictionLength::class)],
            'ends_at' => ['nullable', 'required_if:length,'.RestrictionLength::Custom->value, 'date'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $this->confirmWhenSensitive($request, [$restriction->feature]);

        try {
            $change->handle(
                $this->staff($request),
                $restriction,
                new RestrictionRequest(
                    $restriction->feature,
                    RestrictionLength::from($validated['length']),
                    $this->customEnd($validated['ends_at'] ?? null),
                ),
                $validated['reason'],
            );
        } catch (RestrictionRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', __('restriction.flash.changed'));
    }

    protected function remove(Request $request, BusinessAccount|Supplier $subject, RemoveFeatureRestrictions $remove): RedirectResponse
    {
        $validated = $request->validate([
            'restrictions' => ['required', 'array', 'min:1'],
            'restrictions.*' => ['required', 'string', 'distinct'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $features = FeatureRestriction::query()->of($subject)
            ->whereIn('public_id', $validated['restrictions'])
            ->pluck('feature')
            ->all();

        $this->confirmWhenSensitive($request, $features);

        try {
            $rows = $remove->handle($this->staff($request), $subject, array_values($validated['restrictions']), $validated['reason']);
        } catch (RestrictionRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return back()->with('success', trans_choice('restriction.flash.removed', count($rows)));
    }

    /**
     * @param  array<int, RestrictedFeature>  $features
     */
    protected function confirmWhenSensitive(Request $request, array $features): void
    {
        foreach ($features as $feature) {
            if ($feature->isSensitive()) {
                ConfirmInPlace::demand($request);

                return;
            }
        }
    }

    /** A custom end as staff picked it, in Banij's time zone. */
    protected function customEnd(?string $value): ?CarbonImmutable
    {
        return $value === null || $value === ''
            ? null
            : CarbonImmutable::parse($value, (string) config('app.timezone'));
    }

    protected function staff(Request $request): User
    {
        /** @var User $staff */
        $staff = $request->user();

        return $staff;
    }
}
