<?php

namespace App\Http\Controllers\Api\Mobile\V1\Onboarding;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Enums\AccountPermission;
use App\Domain\Billing\Queries\AccountSpendSummary;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Queries\OrderMetrics;
use App\Domain\Reporting\Queries\PartnerOverview;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Resources\Mobile\Onboarding\DashboardResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The business ERP's home summary (§33.3).
 */
class DashboardController extends MobileController
{
    use ResolvesBusinessAccount;

    /**
     * Dashboard
     *
     * A summary for the home screen: greeting, the account's standing and the one
     * thing to do about it, the usable wallet balance, six months of spend, and the
     * business overview the web dashboard shows: sales and orders placed, profit
     * credited to the wallet, and orders by stage with the delivery success,
     * cancellation and return rates.
     *
     * The overview follows the web dashboard's filters, all optional: `period`
     * (`today`, `yesterday`, `last_7_days`, `last_30_days`, `last_90_days`,
     * `last_365_days`, `this_month`, `last_month`, `this_year`, `all_time` or
     * `custom`; `all_time` by default),
     * `from` and `to` (`YYYY-MM-DD`, for `custom`), and `website` (one of this
     * business's websites, by public id). A value it does not recognise is
     * ignored. It is always this business only.
     *
     * Sales, orders and stages count what the business's customers bought; its
     * own wholesale purchases from Banij are not sales and are left out (D79).
     *
     * Sales, orders and stages need the `order:view` permission and are `null`
     * without it; profit is everyone's in the business, as on the wallet page.
     * Activated accounts only (`403 account_not_activated` otherwise). The login's
     * email must be verified (`403 code: email_unverified`). Every money value is
     * calculated on the server.
     */
    public function show(Request $request, AccountSpendSummary $spend, PartnerOverview $overview, OrderMetrics $orders): DashboardResource|JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || $user->email_verified_at === null) {
            return new JsonResponse([
                'code' => 'email_unverified',
                'message' => __('Verify your email address to continue.'),
            ], 403);
        }

        $account = $this->businessAccountFor($request);
        $filters = DashboardFilters::forAccount($request, $account);
        $viewsOrders = $user->accountRole()?->hasPermission(AccountPermission::ViewOrders) ?? false;

        return new DashboardResource([
            'account' => $account,
            'user' => $user,
            'spend' => $spend->forAccount($account),
            'filters' => $filters,
            'kpis' => $overview->kpis($filters, $viewsOrders),
            // The web dashboard's own `charts.stages`, without its trend query.
            'stages' => $viewsOrders ? $orders->withoutPurchases()->stages($filters) : null,
        ]);
    }
}
