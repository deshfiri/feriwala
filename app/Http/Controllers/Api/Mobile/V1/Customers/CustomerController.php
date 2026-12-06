<?php

namespace App\Http\Controllers\Api\Mobile\V1\Customers;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Enums\AccountPermission;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Queries\CustomerDirectory;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The business's customers, store by store (D29), as on the web's Customers
 * screen and through the same {@see CustomerDirectory}.
 *
 * Read-only, behind the `order:view` permission. Reached only through the
 * account's own websites and stores, so another business's customer is a `404`.
 */
class CustomerController extends MobileController
{
    use ResolvesBusinessAccount;

    public function __construct(protected CustomerDirectory $customers) {}

    /**
     * List customers
     *
     * The people who bought from this account's storefronts and connected stores, most recent
     * order first, 25 to a page. Never merged across stores. Filter with `search` (name, phone or
     * email), `source` (`website` or `external`), `store` (a value from `stores`) and `audience`
     * (`registered`, the default, `guests` or `all`). `filters` echoes what was applied.
     *
     * @response array{data: list<array{id: string, kind: string, kind_label: string, name: string|null, phone: string|null, email: string|null, store: string, orders_count: int, total_spent: array{amount: string, currency: string, formatted: string}|null, registered_at: string|null, last_order_at: string|null}>, links: array<string, string|null>, meta: array<string, mixed>, filters: array{search: string|null, source: string|null, store: string|null, audience: string}, stores: list<array{value: string, label: string}>}
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $account = $this->readerAccount($request);
        $search = trim($request->string('search')->toString());
        $source = $request->string('source')->toString();
        $store = trim($request->string('store')->toString());
        $audience = $request->string('audience')->toString();

        $filters = [
            'search' => $search === '' ? null : mb_substr($search, 0, 120),
            'source' => in_array($source, ['website', 'external'], true) ? $source : null,
            'store' => $store === '' ? null : mb_substr($store, 0, 64),
            'audience' => in_array($audience, ['registered', 'guests', 'all'], true) ? $audience : 'registered',
        ];

        $customers = $this->customers->paginate($account, $filters)
            ->through(fn (array $row) => collect($row)->except('href')->all());

        return JsonResource::collection($customers)->additional([
            'filters' => $filters,
            'stores' => $this->customers->storeOptions($account),
        ]);
    }

    /**
     * Customer detail
     *
     * One customer with their orders in that store. `source` is the customer's `kind` from the
     * list (`website` or `external`). `404` for a customer that is not this account's.
     *
     * @response array{data: array<string, mixed>}
     */
    public function show(Request $request, string $source, string $customer): JsonResponse
    {
        $detail = $this->customers->detail($this->readerAccount($request), $source, $customer);

        abort_if($detail === null, 404);

        return new JsonResponse(['data' => $detail]);
    }

    protected function readerAccount(Request $request): BusinessAccount
    {
        $account = $this->businessAccountFor($request);

        $user = $request->user();

        abort_unless($user instanceof User && ($user->accountRole()?->hasPermission(AccountPermission::ViewOrders) ?? false), 403);

        return $account;
    }
}
