<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Concerns\ScopesWebsiteRoutes;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\StoreUpdate\Queries\StoreUpdateView;
use App\Domain\Wallet\DepositGuard;
use App\Domain\Website\Actions\AllocatePackageWebsite;
use App\Domain\Website\Actions\MoveWebsiteStatus;
use App\Domain\Website\Actions\RequestWebsite;
use App\Domain\Website\Actions\SettleWebsiteCharge;
use App\Domain\Website\Enums\WebsiteConnectionHealth;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Enums\WebsiteStatusChangeSource;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\LocalAddress;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCharge;
use App\Domain\Website\Queries\WebsiteOverview;
use App\Domain\Website\RequestedAddress;
use App\Domain\Website\WebsiteSections;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * An account's own dedicated websites (§16, P5-8–P5-11, P5-15).
 *
 * **Self-scoped through the signed-in person's own account** (§31.3). No
 * account appears in any URL, and a website is found among this account's or
 * not at all — so another partner's identifier is a 404 rather than a refusal
 * that confirms their shop exists.
 *
 * Nothing here decides what anything costs. Charges were priced when the
 * website was asked for and are paid out of the wallet; the browser sends which
 * charge, never how much.
 */
class WebsiteController extends Controller
{
    use ResolvesBusinessAccount, ScopesWebsiteRoutes;

    public function __construct(
        protected WebsiteOverview $overview,
        protected DepositGuard $guard,
    ) {}

    public function index(Request $request, AllocatePackageWebsite $allocator, RequestWebsite $requestWebsite): Response
    {
        $account = $this->businessAccountFor($request);

        // An account whose package became active before allocations existed
        // is recognised here. Idempotent: an allocation already written is
        // returned, not written again.
        $allocator->forAccount($account);

        return Inertia::render('websites/index', [
            'allocations' => $this->overview->allocationsForAccount($account),
            'websites' => $this->overview->forAccount($account),
            'entitlement' => $requestWebsite->allowance($account),
            'can' => [
                'create' => $request->user()?->can('create', Website::class) ?? false,
            ],
        ]);
    }

    public function create(Request $request, RequestWebsite $quote): Response
    {
        $account = $this->businessAccountFor($request);

        Gate::authorize('create', Website::class);

        return Inertia::render('websites/create', [
            'entitlement' => $quote->allowance($account),
            'storefront_domain' => config('website.storefront_domain'),
            'wallet' => $this->walletFigures($account),

            // Priced by the same call that will raise the charges, so the
            // figure on this screen is the figure that gets charged (§9).
            'charges' => array_map(
                fn (Money $amount) => $amount->jsonSerialize(),
                $quote->quote($account),
            ),
        ]);
    }

    public function store(Request $request, RequestWebsite $request_website): RedirectResponse
    {
        $account = $this->businessAccountFor($request);

        Gate::authorize('create', Website::class);

        // On a developer's machine the address may be a URL such as
        // http://127.0.0.1:8001, taken as it is (config website.allow_local_addresses).
        $local = LocalAddress::parse((string) $request->input('subdomain'));

        if ($local !== null) {
            $request->validate(['name' => ['required', 'string', 'min:2', 'max:120']]);

            if (Website::query()->where('domain', $local['stored'])->exists()) {
                throw ValidationException::withMessages(['subdomain' => WebsiteRefused::subdomainTaken()->getMessage()]);
            }

            $validated = [
                'name' => (string) $request->input('name'),
                'subdomain' => LocalAddress::label($local['host']),
            ];
        } else {
            $request->validate([
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'subdomain' => ['required', 'string', 'max:253'],
            ]);

            $address = RequestedAddress::normalize((string) $request->input('subdomain'));

            if ($address === '') {
                // Something typed but malformed (a bad port, no host) is not the same as nothing typed.
                throw ValidationException::withMessages(['subdomain' => trim((string) $request->input('subdomain')) === ''
                    ? __('validation.required', ['attribute' => 'address'])
                    : WebsiteRefused::addressInvalid()->getMessage()]);
            }

            if (RequestedAddress::isPlainLabel($address)) {
                // A plain label is the one Banij hosts: it must be free.
                $validated = validator(
                    ['name' => $request->input('name'), 'subdomain' => $address],
                    [
                        'name' => ['required', 'string', 'min:2', 'max:120'],
                        'subdomain' => [
                            Rule::notIn((array) config('website.reserved_subdomains', [])),
                            Rule::unique('websites', 'subdomain'),
                        ],
                    ],
                )->validate();
            } else {
                // Anything else — their own domain, a URL — is kept as asked
                // for staff to arrange; it holds nothing until they do.
                $requestedAddress = $address;
                $validated = [
                    'name' => (string) $request->input('name'),
                    'subdomain' => RequestedAddress::label($address),
                ];
            }
        }

        try {
            $website = $request_website->handle(
                $account,
                $this->person($request),
                $validated['name'],
                $validated['subdomain'],
            );
        } catch (WebsiteRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        if ($local !== null) {
            $website->forceFill(['domain' => $local['stored']])->save();
        } elseif (isset($requestedAddress)) {
            $website->forceFill(['requested_address' => $requestedAddress])->save();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website.flash.requested')]);

        return to_route('websites.show', $website->public_id);
    }

    public function show(Request $request, string $website): Response|RedirectResponse
    {
        // The older `?section=` address moves to the part's own.
        if ($request->route('section') === null && is_string($old = $request->query('section'))) {
            $slug = WebsiteSections::overviewSlug($old);

            return $slug === null
                ? to_route('websites.show', $website, 301)
                : to_route('websites.section', ['website' => $website, 'section' => $slug], 301);
        }

        $record = $this->websiteFor($request, $website);
        $person = $this->person($request);

        // No overview or plan any more (owner, 2026-12-19): Manage website
        // opens on the first of the website's own pages, Logo and Colours, or
        // for somebody who may only look, on its status. Products, coupons and
        // messages have their own menu items, so Manage website never lands there.
        if ($request->route('section') === null) {
            return $person->can('manage', $record)
                ? to_route('websites.settings.section', ['website' => $website, 'section' => 'design'])
                : to_route('websites.section', ['website' => $website, 'section' => 'storefront-update']);
        }

        if ($request->route('section') === 'domain-and-hosting') {
            return to_route('websites.section', ['website' => $website, 'section' => 'storefront-update']);
        }

        return Inertia::render('websites/show', [
            'website' => $this->overview->detail($record),
            // A partner sees whether the store is linked and live, and its
            // storefront version; keys, webhook and syncing are Banij's
            // (owner, 2026-12-21).
            'link' => $this->linkOf($record),
            'store_version' => app(StoreUpdateView::class)->forWebsite($record),
            'can' => [
                'pay' => $person->can('pay', $record),
                'manage' => $person->can('manage', $record),
            ],
        ]);
    }

    /**
     * How the store is linked to Banij, in one word a partner can use: set up
     * yet, connected, or being looked at by Banij. Never the technical detail.
     *
     * @return array{state: string, label: string}
     */
    protected function linkOf(Website $website): array
    {
        $state = match (true) {
            $website->api_connected_at === null => 'setting_up',
            $website->connection_health === WebsiteConnectionHealth::Failing => 'checking',
            default => 'connected',
        };

        return ['state' => $state, 'label' => __('website.partner_link.'.$state)];
    }

    /**
     * Pay one outstanding charge out of the wallet (§24, P5-10).
     */
    public function payCharge(
        Request $request,
        string $website,
        string $charge,
        SettleWebsiteCharge $settle,
    ): RedirectResponse {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('pay', $record);

        /** @var WebsiteCharge|null $due */
        $due = WebsiteCharge::query()
            ->where('website_id', $record->id)
            ->where('public_id', $charge)
            ->first();

        abort_if($due === null, 404);

        $this->attempt(fn () => $settle->handle($due, $this->person($request)));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website.flash.charge_paid')]);

        return $this->toSection($request, 'websites.show', $record->public_id);
    }

    /**
     * Put the storefront into maintenance, or take it back out (§16.4, P5-15).
     *
     * The one §16.4 state the partner chooses for themselves. Everything else
     * happens to a website; this is somebody deciding to work on their shop.
     */
    public function updateMaintenance(
        Request $request,
        string $website,
        MoveWebsiteStatus $move,
    ): RedirectResponse {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'message' => ['nullable', 'string', 'max:500'],
        ]);

        $enabled = (bool) $validated['enabled'];
        $target = $enabled ? WebsiteStatus::Maintenance : WebsiteStatus::Active;

        if (! $record->canTransitionTo($target)) {
            throw ValidationException::withMessages(['status' => __('website.refused.status_does_not_allow')]);
        }

        $this->attempt(fn () => $move->handle(
            $record,
            $target,
            WebsiteStatusChangeSource::Account,
            new StatusChange(
                actorId: $this->person($request)->id,
                reason: $enabled ? 'maintenance_on' : 'maintenance_off',
            ),
            ['maintenance_message' => $enabled ? ($validated['message'] ?? null) : null],
        ));

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $enabled ? __('website.flash.maintenance_on') : __('website.flash.maintenance_off'),
        ]);

        // Back on the status page it was switched from: the website's own
        // address opens Logo and colours since #206.
        return $this->scope() === 'partner'
            ? to_route('websites.section', ['website' => $record->public_id, 'section' => 'storefront-update'])
            : $this->toSection($request, 'websites.show', $record->public_id);
    }

    /**
     * Run one refusable step, reporting it where the person is looking.
     *
     * @param  callable(): mixed  $step
     */
    protected function attempt(callable $step): void
    {
        try {
            $step();
        } catch (WebsiteRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        } catch (LockTimeout) {
            throw ValidationException::withMessages(['website' => __('website.refused.busy')]);
        }
    }

    /**
     * What the wallet can put towards a charge right now.
     *
     * @return array{available: array<string, mixed>|null, currency: string}
     */
    protected function walletFigures(BusinessAccount $account): array
    {
        $wallet = $this->guard->walletFor($account);

        return [
            'available' => $wallet?->usableBalance()->jsonSerialize(),
            'currency' => $wallet === null ? Currency::base()->value : $wallet->currency_code,
        ];
    }

    protected function websiteFor(Request $request, string $website): Website
    {
        $record = $this->overview->findForAccount($this->businessAccountFor($request), $website);

        abort_if($record === null, 404);

        return $record;
    }

    protected function person(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
