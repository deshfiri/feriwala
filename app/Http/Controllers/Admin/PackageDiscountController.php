<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Package\Actions\ManagePackageOffer;
use App\Domain\Package\Exceptions\PackageOfferRefused;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Queries\PackageOfferPreview;
use App\Http\Controllers\Concerns\DescribesPackageOffers;
use App\Http\Controllers\Concerns\ListsCouponTabs;
use App\Http\Controllers\Controller;
use App\Http\Requests\Package\SavePackageOfferRequest;
use App\Models\User;
use App\Support\Money\Rules\DecimalAmountRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Discounts on packages, on a tab of the Coupons page (D156): the only place an
 * offer is set, changed or ended. A discount changes what a package sells for, so
 * it takes the permission to edit packages.
 */
class PackageDiscountController extends Controller
{
    use DescribesPackageOffers;
    use ListsCouponTabs;

    public const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Coupon::class);
        Gate::authorize('viewAny', Package::class);

        $actor = $this->actor($request);

        return Inertia::render('admin/coupons/discounts', [
            'tabs' => $this->couponTabs($actor),
            'discounts' => Package::query()
                ->where(fn (Builder $any) => $any
                    ->whereNotNull('offer_registration_percent')->orWhereNotNull('offer_registration_amount')
                    ->orWhereNotNull('offer_upgrade_percent')->orWhereNotNull('offer_upgrade_amount'))
                ->orderBy('sort_order')->orderBy('id')
                ->paginate(self::PER_PAGE)
                ->through(fn (Package $package) => [
                    'id' => $package->slug,
                    'name' => $package->name,
                    'fee' => $package->fee->jsonSerialize(),
                    ...($this->offerRow($package) ?? []),
                ]),
            // Every package one can be put on, and the discount it has now.
            'packages' => Package::query()->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (Package $package) => [
                    'value' => $package->slug,
                    'label' => $package->name,
                    'note' => $package->fee->format(),
                    'version' => ManagePackageOffer::version($package),
                    'discounted' => ($this->offerRow($package)['is_live'] ?? false) === true,
                ]),
            'can' => ['edit' => $actor->can('update', new Package)],
        ]);
    }

    public function store(SavePackageOfferRequest $request, ManagePackageOffer $offers): RedirectResponse
    {
        $packages = $request->packages();
        $packages->each(fn (Package $package) => Gate::authorize('update', $package));

        try {
            $offers->save($packages, $request->offer(), $this->actor($request), $request->versions());
        } catch (PackageOfferRefused $refused) {
            throw ValidationException::withMessages($refused->errors);
        }

        return back()->with('success', __('package.offer.saved'));
    }

    /** The regular price applies again from this moment. */
    public function end(Request $request, Package $package, ManagePackageOffer $offers): RedirectResponse
    {
        Gate::authorize('update', $package);

        $offers->end($package, $this->actor($request));

        return back()->with('success', __('package.offer.ended'));
    }

    /**
     * What partners would pay, while the discount is being typed. The browser
     * works nothing out (§36.1): it asks here and shows the answer.
     */
    public function preview(Request $request, PackageOfferPreview $preview): JsonResponse
    {
        Gate::authorize('update', new Package);

        $typed = $request->validate([
            'packages' => ['required', 'array', 'max:200'],
            'packages.*' => ['string', 'distinct'],
            ...collect(SavePackageOfferRequest::FOR)->flatMap(fn (string $for) => [
                $for => ['nullable', 'array'],
                "{$for}.type" => ["required_with:{$for}", Rule::enum(DiscountType::class)],
                "{$for}.value" => ["required_with:{$for}", new DecimalAmountRule],
            ])->all(),
        ]);

        $discount = fn (string $for) => SavePackageOfferRequest::read($typed[$for]['type'] ?? null, $typed[$for]['value'] ?? null);

        return response()->json($preview->handle(
            Package::query()->whereIn('slug', $typed['packages'])->orderBy('sort_order')->orderBy('id')->get(),
            $discount('registration'),
            $discount('upgrade'),
        ));
    }

    protected function actor(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
