<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Concerns\ScopesWebsiteRoutes;
use App\Domain\Website\Actions\ManageWebsiteCoupons;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCoupon;
use App\Domain\Website\Queries\WebsiteCouponList;
use App\Domain\Website\Queries\WebsiteOverview;
use App\Http\Controllers\Controller;
use App\Http\Requests\Website\SaveWebsiteCouponRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The coupons a partner makes for their own website (D44). Self-scoped like
 * every other website route; another partner's website or coupon is a 404.
 */
class WebsiteCouponController extends Controller
{
    use ResolvesBusinessAccount, ScopesWebsiteRoutes;

    public function __construct(
        protected WebsiteOverview $overview,
        protected WebsiteCouponList $coupons,
        protected ManageWebsiteCoupons $manage,
    ) {}

    public function index(Request $request, string $website): Response
    {
        $record = $this->websiteFor($request, $website);
        $search = trim($request->string('search')->toString());
        $state = $request->string('state')->toString();
        $filters = [
            'search' => $search === '' ? null : mb_substr($search, 0, 120),
            'state' => in_array($state, WebsiteCouponList::STATES, true) ? $state : null,
        ];

        return Inertia::render('websites/coupons', [
            'scope' => $this->scope(),
            // The account's other websites, to switch between on this page (D68).
            'website_switcher' => WebsiteShortcutController::switcherFor((int) $record->business_account_id),
            'website' => $this->overview->frame($record),
            // Narrowed by the list's own search and state filter; the toolbar
            // stays on screen when nothing matches.
            'coupons' => $this->coupons->filtered($record, $filters['search'], $filters['state']),
            'filters' => $filters,
            'states' => array_map(fn (string $state) => ['value' => $state, 'label' => __('website.coupons.state.'.$state)], WebsiteCouponList::STATES),
            'total' => $record->coupons()->count(),
            'choices' => $this->coupons->choices($record),
        ]);
    }

    /** Products to limit a coupon to, as the partner types. */
    public function products(Request $request, string $website): JsonResponse
    {
        $record = $this->websiteFor($request, $website);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        return new JsonResponse($this->coupons->searchProducts($record, (string) ($validated['q'] ?? ''), (int) ($validated['page'] ?? 1)));
    }

    public function store(SaveWebsiteCouponRequest $request, string $website): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        $this->attempt(fn () => $this->manage->create($record, $this->person($request), $request->details($record, $this->coupons)));

        return $this->done('created');
    }

    public function update(SaveWebsiteCouponRequest $request, string $website, string $coupon): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);
        $chosen = $this->couponFor($record, $coupon);

        $this->attempt(fn () => $this->manage->update($chosen, $this->person($request), $request->details($record, $this->coupons)));

        return $this->done('saved');
    }

    /** Switch a coupon on or off. */
    public function toggle(Request $request, string $website, string $coupon): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);
        $chosen = $this->couponFor($record, $coupon);

        $validated = $request->validate(['is_active' => ['required', 'boolean']]);
        $active = (bool) $validated['is_active'];

        $this->attempt(fn () => $this->manage->setActive($chosen, $this->person($request), $active));

        return $this->done($active ? 'switched_on' : 'switched_off');
    }

    public function destroy(Request $request, string $website, string $coupon): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);
        $chosen = $this->couponFor($record, $coupon);

        $this->attempt(fn () => $this->manage->remove($chosen, $this->person($request)));

        return $this->done('removed');
    }

    protected function done(string $what): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __("website.coupons.flash.{$what}")]);

        return back();
    }

    protected function attempt(callable $step): void
    {
        try {
            $step();
        } catch (WebsiteRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }
    }

    protected function couponFor(Website $website, string $coupon): WebsiteCoupon
    {
        /** @var WebsiteCoupon|null $record */
        $record = $website->coupons()->where('public_id', $coupon)->first();

        abort_if($record === null, 404);

        return $record;
    }

    protected function websiteFor(Request $request, string $website): Website
    {
        $record = $this->overview->findForAccount($this->businessAccountFor($request), $website);

        abort_if($record === null, 404);

        Gate::authorize('manage', $record);

        return $record;
    }

    protected function person(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
