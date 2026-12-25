<?php

namespace App\Http\Controllers\Api\Mobile\V1\Websites;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Domain\Wallet\DepositGuard;
use App\Domain\Website\Actions\AllocatePackageWebsite;
use App\Domain\Website\Actions\RequestWebsite;
use App\Domain\Website\Actions\SettleWebsiteCharge;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCharge;
use App\Domain\Website\Queries\WebsiteOverview;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Controllers\Api\Mobile\V1\Websites\Concerns\ResolvesOwnWebsite;
use App\Http\Resources\Mobile\MoneyResource;
use App\Http\Resources\Mobile\Websites\WebsiteAllocationResource;
use App\Http\Resources\Mobile\Websites\WebsiteDetailResource;
use App\Http\Resources\Mobile\Websites\WebsiteResource;
use App\Support\Money\Currency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The account's own dedicated websites (§16).
 *
 * Self-scoped through the signed-in person's own account, as on the web: a
 * website is found among this account's or not at all, so another partner's
 * identifier is a `404`. Nothing here decides what anything costs — charges were
 * priced when the website was asked for and are paid out of the wallet; the app
 * names which charge, never how much.
 */
class WebsiteController extends MobileController
{
    use ResolvesOwnWebsite;

    public function __construct(
        protected WebsiteOverview $overview,
        protected DepositGuard $guard,
    ) {}

    /**
     * List websites
     *
     * The account's websites, newest first (closed ones are gone), with the website
     * slots its package entitles it to (`allocations`, one card each, set up or still
     * waiting) and what its package allows (`entitlement`). `can.create` is always
     * `false`: Banij sets websites up (D125). `can.contact_support` says whether
     * this person may open a support ticket: show the "Contact" button only then.
     *
     * @response array{data: list<WebsiteResource>, allocations: list<WebsiteAllocationResource>, entitlement: array{allowed: bool, expired: bool, limit: int|null, used: int, remaining: int|null}, can: array{create: bool, contact_support: bool}}
     */
    public function index(Request $request, AllocatePackageWebsite $allocator, RequestWebsite $requestWebsite, SupportTicketAccess $support): JsonResponse
    {
        $account = $this->businessAccountFor($request);

        // An account whose package became active before allocations existed is
        // recognised here. Idempotent, exactly as on the web list.
        $allocator->forAccount($account);

        return new JsonResponse([
            'data' => WebsiteResource::collection($this->overview->forAccount($account))->resolve($request),
            'allocations' => WebsiteAllocationResource::collection($this->overview->allocationsForAccount($account))->resolve($request),
            'entitlement' => $requestWebsite->allowance($account),
            // Kept for apps that still read it; Banij sets websites up (D125).
            'can' => [
                'create' => false,
                'contact_support' => $support->partnerMay($this->person($request), $account),
            ],
        ]);
    }

    /**
     * Website request quote
     *
     * No longer offered (D125): Banij sets every website up from its own admin
     * panel. Always `403` with the code `website_set_up_by_banij` and a message to
     * show. Remove "Request a website" from the app.
     *
     * @deprecated
     */
    public function create(Request $request): JsonResponse
    {
        $this->businessAccountFor($request);

        return $this->setUpByBanij();
    }

    /**
     * Request a website
     *
     * No longer offered (D125): Banij sets every website up from its own admin
     * panel. Always `403` with the code `website_set_up_by_banij` and a message to
     * show; nothing is created and nothing is charged.
     *
     * @deprecated
     */
    public function store(Request $request): JsonResponse
    {
        $this->businessAccountFor($request);

        return $this->setUpByBanij();
    }

    protected function setUpByBanij(): JsonResponse
    {
        return new JsonResponse([
            'code' => 'website_set_up_by_banij',
            'message' => __('website.refused.set_up_by_banij'),
        ], 403);
    }

    /**
     * Website detail
     *
     * Everything one website's page shows: branding, contact, the prices it was asked
     * for at, its lifecycle and connection, its charges, domain and hosting terms and
     * its status history. The registrar, the hosting provider and platform notes are
     * never included. `wallet.available` is what can be put towards a charge now.
     *
     * @response array{data: WebsiteDetailResource, wallet: array{available: MoneyResource|null, currency: string}, can: array{pay: bool, manage: bool}}
     */
    public function show(Request $request, string $website): JsonResponse
    {
        $record = $this->websiteFor($request, $website);
        $person = $this->person($request);

        return new JsonResponse([
            'data' => (new WebsiteDetailResource($this->overview->detail($record)))->resolve($request),
            'wallet' => $this->walletFigures($record->businessAccount),
            'can' => [
                'pay' => $person->can('pay', $record),
                'manage' => $person->can('manage', $record),
            ],
        ]);
    }

    /**
     * Pay a charge
     *
     * Pays one outstanding charge out of the wallet and returns the website. The
     * amount is the server's — the request names the charge only. `403` when this
     * person may not spend the account's money, `404` for a charge that is not this
     * website's, `422` when the wallet cannot cover it or the charge is not payable.
     */
    public function payCharge(Request $request, string $website, string $charge, SettleWebsiteCharge $settle): WebsiteDetailResource
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('pay', $record);

        /** @var WebsiteCharge|null $due */
        $due = WebsiteCharge::query()
            ->where('website_id', $record->id)
            ->where('public_id', $charge)
            ->first();

        abort_if($due === null, 404);

        $this->attempt(fn () => $settle->handle($due, $this->person($request)));

        return $this->detail($record);
    }

    /**
     * Set maintenance mode
     *
     * No longer a partner's to change (D94): Banij's own staff put a store into
     * maintenance and take it back out. Always `403` with the code
     * `maintenance_managed_by_banij` and a message to show. Remove the switch from
     * the app; a website's `status` still says `maintenance` while it is on.
     *
     * @deprecated
     */
    public function updateMaintenance(Request $request, string $website): JsonResponse
    {
        $this->websiteFor($request, $website);

        return new JsonResponse([
            'code' => 'maintenance_managed_by_banij',
            'message' => __('website.refused.maintenance_managed_by_banij'),
        ], 403);
    }

    protected function detail(Website $record): WebsiteDetailResource
    {
        return new WebsiteDetailResource($this->overview->detail($record->refresh()));
    }

    /**
     * What the wallet can put towards a charge right now.
     *
     * @return array{available: MoneyResource|null, currency: string}
     */
    protected function walletFigures(BusinessAccount $account): array
    {
        $wallet = $this->guard->walletFor($account);

        return [
            'available' => MoneyResource::nullable($wallet?->usableBalance()),
            'currency' => $wallet === null ? Currency::base()->value : $wallet->currency_code,
        ];
    }
}
