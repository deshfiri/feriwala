<?php

namespace App\Http\Controllers;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Enums\AccountPermission;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Queries\AccountSpendSummary;
use App\Domain\Kyc\Enums\KycRoundPurpose;
use App\Domain\Kyc\Enums\KycStatus;
use App\Domain\Kyc\Models\KycSubmission;
use App\Domain\Learning\LearningViewer;
use App\Domain\Learning\Queries\LearningLibrary;
use App\Domain\Package\Entitlements;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Queries\PartnerOverview;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Website\Models\Website;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The business ERP's home screen (§33.3).
 *
 * Everything that reaches this page has an **activated** business account —
 * `business.activated` sends an unactivated one to the stepper, and sends
 * platform staff, who have no account at all, to their own queues (D23). So
 * there is no onboarding funnel here and no admin panel: both were tried and
 * both are unreachable by construction.
 *
 * What is left is not one state but six. {@see AccountStatus::isActivated()}
 * admits `PackageRenewalDue`, `PackageExpired`, `LowWalletBalance`,
 * `WalletTopupRequired` and `TemporarilyRestricted` alongside `Active`, and
 * §33.3 names package status and the minimum-balance warning as things the
 * dashboard should carry. An account whose package lapsed yesterday still
 * reaches this page, and telling it so is the most useful thing here.
 *
 * It carries no invitation list, deliberately. Under D1 only someone with no
 * account of their own can accept an invitation, and someone with no account
 * never reaches this page — the §5.4 gate sends them to the invitation itself.
 * A list here could therefore only ever be shown to people who cannot act on it.
 */
class DashboardController extends Controller
{
    use ResolvesBusinessAccount;

    public function __invoke(Request $request, AccountSpendSummary $spend, PartnerOverview $overview, LearningLibrary $learning): Response
    {
        $account = $this->businessAccountFor($request);

        // The business overview below the fold: always this business only.
        $filters = DashboardFilters::forAccount($request, $account);
        $role = $request->user('web')?->accountRole();
        $viewsOrders = $role?->hasPermission(AccountPermission::ViewOrders) ?? false;

        /*
         * Sales and profit are Partner Selling's (D136). A package without it,
         * and no website, sees what it bought at wholesale instead; with
         * neither, there is no overview to show and none is worked out.
         */
        $entitlements = app(Entitlements::class);
        $sells = $entitlements->allows($account, PackageFeature::PartnerSellingEnabled)
            || Website::accountHasOpen((int) $account->id);
        $mode = match (true) {
            $sells => 'sales',
            $entitlements->allows($account, PackageFeature::WholesaleEnabled) => 'wholesale',
            default => null,
        };

        return Inertia::render('dashboard', [
            'greeting' => $this->greeting($request->user('web')),
            'standing' => $this->standing($account),

            /*
             * Deferred: the spend chart is below the fold and costs a second
             * query, while the standing above it is what the page is for. The
             * skeleton resolves in its own round trip rather than holding up
             * the whole screen.
             */
            'spend' => Inertia::defer(fn () => $spend->forAccount($account)),

            /*
             * The whole business at a glance, like the admin's dashboard but
             * only ever this account: one set of filters, each block loaded on
             * its own so a slow or failing one never holds up the rest.
             */
            'filters' => $filters->toArray(),
            'overview' => $mode,
            'websiteOptions' => $mode === 'sales' && $viewsOrders ? $overview->websiteOptions($account) : [],
            'kpis' => Inertia::defer(fn () => match ($mode) {
                'sales' => $this->safely(fn () => $overview->kpis($filters, $viewsOrders)),
                'wholesale' => $this->safely(fn () => $overview->wholesaleKpis($filters, $viewsOrders)),
                default => [],
            }, 'overview'),
            'charts' => Inertia::defer(fn () => match ($mode) {
                'sales' => $this->safely(fn () => $overview->charts($filters, $viewsOrders)),
                'wholesale' => $this->safely(fn () => $overview->wholesaleCharts($filters, $viewsOrders)),
                default => [],
            }, 'overview'),
            'lists' => Inertia::defer(fn () => match ($mode) {
                'sales' => $this->safely(fn () => $overview->lists($filters, $viewsOrders)),
                'wholesale' => $this->safely(fn () => $overview->wholesaleLists($filters, $viewsOrders)),
                default => [],
            }, 'lists'),
            // The Learning Center's newest videos, for every member alike (decided 2026-12-14).
            'learning' => Inertia::defer(fn () => $this->safely(fn () => [
                'videos' => $request->user('web') === null ? [] : $learning->dashboard(LearningViewer::partner($request->user('web'))),
                'url' => route('learning.index'),
            ]), 'learning'),
            'generatedAt' => $overview->generatedAt(),
            'kycRequest' => $this->kycRequest($account),
        ]);
    }

    /**
     * Banij is waiting on this business's verification: asked to verify again
     * (§7.2), or sent back to correct it. Said at the top of the dashboard with
     * the way to it, rather than left under a menu (Project Owner, 2026-12-17).
     *
     * @return array{kind: string, deadline_at: string|null}|null
     */
    protected function kycRequest(BusinessAccount $account): ?array
    {
        $latest = KycSubmission::query()
            ->where('business_account_id', $account->id)
            ->whereNull('cancelled_at')
            ->orderByDesc('round')
            ->first();

        if ($latest === null) {
            return null;
        }

        $kind = match (true) {
            $latest->status === KycStatus::ResubmissionRequired,
            $latest->status->isEditable() && $latest->purpose === KycRoundPurpose::Correction => 'sent_back',
            $latest->status->isEditable() && $latest->isReverification() => 'verify_again',
            default => null,
        };

        return $kind === null ? null : [
            'kind' => $kind,
            'deadline_at' => $latest->deadline_at?->toIso8601String(),
        ];
    }

    /**
     * Run one widget; if it fails, report it and send an error state instead.
     *
     * @param  callable(): array<string, mixed>  $widget
     * @return array<string, mixed>
     */
    protected function safely(callable $widget): array
    {
        try {
            return $widget();
        } catch (Throwable $exception) {
            report($exception);

            return ['error' => true];
        }
    }

    /**
     * Who this is and what time of day it is for them.
     *
     * The period is chosen server-side. A browser clock can be set to anything,
     * and "Good morning" at nine in the evening is the kind of small wrongness
     * that makes an application feel unreliable.
     *
     * @return array{name: string, period: string}
     */
    protected function greeting(?User $user): array
    {
        $hour = (int) Carbon::now()->format('G');

        return [
            // First name only. "Good morning, Mohammad Abdul Karim" is a form
            // field talking, not a greeting.
            'name' => $user === null
                ? ''
                : explode(' ', trim($user->name))[0],

            'period' => match (true) {
                $hour < 12 => 'morning',
                $hour < 17 => 'afternoon',
                default => 'evening',
            },
        ];
    }

    /**
     * How the account stands, and the one thing to do about it.
     *
     * `needsAttention` is separate from the tone on purpose. Tone decides how
     * the pill is painted; this decides whether the dashboard leads with the
     * status at all. Reading a colour name to make that decision in the front
     * end would put the rule in the wrong place.
     *
     * @return array{status: string, label: string, tone: string, needsAttention: bool, action: array{label: string, href: string}|null}
     */
    protected function standing(BusinessAccount $account): array
    {
        $status = $account->status;

        return [
            'status' => $status->value,
            'label' => $status->label(),
            'tone' => $status->tone(),
            'needsAttention' => $status !== AccountStatus::Active,
            'action' => $this->action($status),
        ];
    }

    /**
     * The single thing to do about a status that is not plain `Active`.
     *
     * Null wherever there is nothing to click. The wallet statuses resolve to
     * null because the wallet screens are not built — a button leading nowhere
     * is worse than a status that simply states the problem, and inventing a
     * route here would only move the failure to the moment someone believed it.
     *
     * @return array{label: string, href: string}|null
     */
    protected function action(AccountStatus $status): ?array
    {
        return match ($status) {
            AccountStatus::PackageRenewalDue,
            AccountStatus::PackageExpired => [
                'label' => __('dashboard.actions.renew_package'),
                'href' => route('packages.index'),
            ],

            default => null,
        };
    }
}
