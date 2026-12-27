<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Restriction\Actions\ApplyFeatureRestrictions;
use App\Domain\Restriction\Actions\ChangeFeatureRestriction;
use App\Domain\Restriction\Actions\RemoveFeatureRestrictions;
use App\Domain\Restriction\Data\RestrictionRequest;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\Enums\RestrictionLength;
use App\Domain\Restriction\Exceptions\RestrictionRefused;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Restriction\Models\RestrictedCustomer;
use App\Domain\Risk\Policies\FraudProtectionPolicy;
use App\Domain\Risk\Queries\CustomerHistory;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Security\ConfirmInPlace;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Staff restricting single features of a partner or a vendor, from the
 * Restrictions panel on its page, or of a customer's mobile number, from the
 * customer panel of one of their orders (D137): several at once each for its own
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

    /**
     * A customer is restricted Banij-wide by the number on this order. Their
     * row is made only once the request is sound.
     */
    public function storeForCustomer(Request $request, string $order, CustomerHistory $history, ApplyFeatureRestrictions $apply): RedirectResponse
    {
        $mobile = $this->customerMobile($request, $order, $history);

        return $this->apply($request, fn () => RestrictedCustomer::forMobile($mobile, $this->staff($request)), $apply);
    }

    public function updateForCustomer(Request $request, string $order, FeatureRestriction $restriction, CustomerHistory $history, ChangeFeatureRestriction $change): RedirectResponse
    {
        $customer = RestrictedCustomer::findByMobile($this->customerMobile($request, $order, $history));
        abort_unless($customer !== null && $restriction->restricted_customer_id === $customer->id, 404);

        return $this->change($request, $restriction, $change);
    }

    public function removeForCustomer(Request $request, string $order, CustomerHistory $history, RemoveFeatureRestrictions $remove): RedirectResponse
    {
        $customer = RestrictedCustomer::findByMobile($this->customerMobile($request, $order, $history));
        abort_if($customer === null, 404);

        return $this->remove($request, $customer, $remove);
    }

    /**
     * The normalised number on a website order, for staff who may restrict
     * customers. An order with no usable number has nobody to restrict.
     */
    protected function customerMobile(Request $request, string $publicId, CustomerHistory $history): string
    {
        abort_unless(FraudProtectionPolicy::canRestrictCustomers($this->staff($request)), 403);

        /** @var Order $order */
        $order = Order::query()
            ->where('public_id', $publicId)
            ->where('source', OrderSource::Website->value)
            ->firstOrFail();

        return $history->mobileOf($order) ?? throw ValidationException::withMessages([
            'restrictions' => __('fraud.lists.bad_mobile'),
        ]);
    }

    /**
     * @param  BusinessAccount|Supplier|Closure(): RestrictedCustomer  $subject
     */
    protected function apply(Request $request, BusinessAccount|Supplier|Closure $subject, ApplyFeatureRestrictions $apply): RedirectResponse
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

        if ($subject instanceof Closure) {
            $subject = $subject();
        }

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

    protected function remove(Request $request, BusinessAccount|Supplier|RestrictedCustomer $subject, RemoveFeatureRestrictions $remove): RedirectResponse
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
