<?php

namespace App\Domain\Website\Actions;

use App\Domain\Package\Entitlements;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Wallet\DepositGuard;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Enums\WebsiteStatusChangeSource;
use App\Domain\Website\Enums\WebsiteStatusReason;
use App\Domain\Website\Models\Website;
use App\Support\StatusHistory\StatusChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The daily pass over every website's clock (§16.4, §24.3, §41, P5-11, P5-15).
 *
 * Nothing in §16.4 happens because somebody clicked something. A package lapses,
 * a balance falls below what was agreed, a domain reaches its last month — all
 * of them are dates passing while nobody is looking, so something has to come
 * round and ask.
 *
 * Two questions per website, in this order, because the second depends on
 * the first:
 *
 *   1. **Is the package still entitling one?** If not the website enters its
 *      grace period, and when that runs out, package expired. §24.3 is explicit
 *      that a lapse is a grace period rather than a severed shop.
 *   2. **Does the wallet still hold what was agreed?** A shortfall flags the
 *      website; meeting it again clears the flag.
 *
 * Domain and hosting dates are no longer asked about (owner, 2026-12-19, D88):
 * they are the partner's own third-party services. A website still waiting on
 * a renewal from before is let go live again.
 *
 * What brings a website back runs every few minutes as well
 * ({@see restoreReady()}), so a shop held back because its account could not
 * trade is back on within minutes of it trading again, not the next morning.
 *
 * **Idempotent by construction.** Every move goes through
 * {@see MoveWebsiteStatus}, which refuses a move the map does not allow and
 * does nothing when the website is already there — so a second pass, or two
 * servers running it at once, finds the work done. The reminder stage stored on
 * each service is what stops a message being sent twice.
 *
 * A closed website is not swept: it is finished with.
 */
class SweepWebsiteLifecycle
{
    public function __construct(
        protected Entitlements $entitlements,
        protected DepositGuard $guard,
        protected MoveWebsiteStatus $move,
    ) {}

    /**
     * Websites held back for the package or the wallet, brought back the moment
     * the account may have one again (owner decision, 2026-12-18).
     *
     * @return int how many came back
     */
    public function restoreReady(): int
    {
        $counts = [
            'grace' => 0, 'expired' => 0, 'restored' => 0,
            'low_balance' => 0, 'renewals' => 0, 'disabled' => 0, 'reminders' => 0,
        ];

        Website::query()
            ->whereIn('status', [
                WebsiteStatus::GracePeriod->value,
                WebsiteStatus::PackageExpired->value,
                WebsiteStatus::LowWalletBalance->value,
            ])
            ->with(['businessAccount'])
            ->chunkById(100, function (Collection $websites) use (&$counts) {
                foreach ($websites as $website) {
                    if ($this->entitled($website)) {
                        $this->comeBack($website, $counts);
                    }
                }
            });

        return $counts['restored'];
    }

    protected function entitled(Website $website): bool
    {
        $account = $website->businessAccount;

        return $account->canTransact()
            && $this->entitlements->allows($account, PackageFeature::DedicatedWebsite);
    }

    /**
     * @return array{grace: int, expired: int, restored: int, low_balance: int, renewals: int, disabled: int, reminders: int}
     */
    public function handle(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        $counts = [
            'grace' => 0, 'expired' => 0, 'restored' => 0,
            'low_balance' => 0, 'renewals' => 0, 'disabled' => 0, 'reminders' => 0,
        ];

        // A closed account's websites wait as they are for it to be reopened (D148).
        Website::query()
            ->open()
            ->ofOpenAccounts()
            ->with(['businessAccount'])

            // Chunked: a daily pass over every website ever opened would load
            // the table into memory on a platform of any size (§39).
            ->chunkById(100, function (Collection $websites) use (&$counts, $now) {
                foreach ($websites as $website) {
                    $this->sweep($website, $counts, $now);
                }
            });

        return $counts;
    }

    /**
     * @param  array{grace: int, expired: int, restored: int, low_balance: int, renewals: int, disabled: int, reminders: int}  $counts
     */
    protected function sweep(Website $website, array &$counts, CarbonImmutable $now): void
    {
        if (! $this->entitled($website)) {
            $this->withdraw($website, $counts, $now);

            return;
        }

        $this->comeBack($website, $counts);
        $this->releaseRenewalHolds($website, $counts);
    }

    /**
     * Domains and hosting are the partner's own third-party services, not
     * Banij's (owner, 2026-12-19): their dates no longer move a website. One
     * still waiting on a renewal from before is simply live again.
     *
     * @param  array{grace: int, expired: int, restored: int, low_balance: int, renewals: int, disabled: int, reminders: int}  $counts
     */
    protected function releaseRenewalHolds(Website $website, array &$counts): void
    {
        if (! in_array($website->status, [WebsiteStatus::DomainRenewalPending, WebsiteStatus::HostingRenewalPending], true)) {
            return;
        }

        $this->move->handle(
            $website,
            WebsiteStatus::Active,
            WebsiteStatusChangeSource::Scheduler,
            new StatusChange(
                reason: WebsiteStatusReason::SwitchedBackOn->value,
                publicNote: WebsiteStatusReason::SwitchedBackOn->note(),
            ),
        );

        $counts['restored']++;
    }

    /**
     * Back from being held for the package or the wallet, where it may be; a
     * term that ended meanwhile is flagged once it is active again, after the
     * wallet has had its say.
     *
     * @param  array{grace: int, expired: int, restored: int, low_balance: int, renewals: int, disabled: int, reminders: int}  $counts
     */
    protected function comeBack(Website $website, array &$counts): void
    {
        $this->restore($website, $counts);
        $this->checkTheWallet($website, $counts);
    }

    /**
     * The package no longer includes a website: grace first, then expiry (§24.3).
     *
     * @param  array{grace: int, expired: int, restored: int, low_balance: int, renewals: int, disabled: int, reminders: int}  $counts
     */
    protected function withdraw(Website $website, array &$counts, CarbonImmutable $now): void
    {
        if ($website->status->isLive() && $website->status !== WebsiteStatus::GracePeriod) {
            $this->move->handle(
                $website,
                WebsiteStatus::GracePeriod,
                WebsiteStatusChangeSource::Scheduler,
                new StatusChange(
                    reason: WebsiteStatusReason::PackageLapsed->value,
                    publicNote: WebsiteStatusReason::PackageLapsed->note(),
                ),
                ['grace_ends_at' => $now->addDays((int) config('website.grace_days', 7))],
            );

            $counts['grace']++;

            return;
        }

        if ($website->status === WebsiteStatus::GracePeriod
            && $website->grace_ends_at !== null
            && $website->grace_ends_at->isBefore($now)) {
            $this->move->handle(
                $website,
                WebsiteStatus::PackageExpired,
                WebsiteStatusChangeSource::Scheduler,
                new StatusChange(
                    reason: WebsiteStatusReason::GraceEnded->value,
                    publicNote: WebsiteStatusReason::GraceEnded->note(),
                ),
            );

            $counts['expired']++;
        }
    }

    /**
     * The package is entitling again, so a website held back for it comes back.
     *
     * @param  array{grace: int, expired: int, restored: int, low_balance: int, renewals: int, disabled: int, reminders: int}  $counts
     */
    protected function restore(Website $website, array &$counts): void
    {
        if (! in_array($website->status, [WebsiteStatus::GracePeriod, WebsiteStatus::PackageExpired], true)) {
            return;
        }

        $this->move->handle(
            $website,
            WebsiteStatus::Active,
            WebsiteStatusChangeSource::Scheduler,
            new StatusChange(reason: WebsiteStatusReason::PackageRestored->value, publicNote: WebsiteStatusReason::PackageRestored->note()),
            ['grace_ends_at' => null],
        );

        $counts['restored']++;
    }

    /**
     * What the account agreed to hold, checked against what it holds (§24.3).
     *
     * @param  array{grace: int, expired: int, restored: int, low_balance: int, renewals: int, disabled: int, reminders: int}  $counts
     */
    protected function checkTheWallet(Website $website, array &$counts): void
    {
        $wallet = $this->guard->walletFor($website->businessAccount);

        if ($wallet === null) {
            return;
        }

        $meets = $this->guard->permits($wallet);

        if (! $meets && $website->status === WebsiteStatus::Active) {
            $this->move->handle(
                $website,
                WebsiteStatus::LowWalletBalance,
                WebsiteStatusChangeSource::Scheduler,
                new StatusChange(reason: WebsiteStatusReason::BalanceBelowMinimum->value, publicNote: WebsiteStatusReason::BalanceBelowMinimum->note()),
            );

            $counts['low_balance']++;

            return;
        }

        if ($meets && $website->status === WebsiteStatus::LowWalletBalance) {
            $this->move->handle(
                $website,
                WebsiteStatus::Active,
                WebsiteStatusChangeSource::Scheduler,
                new StatusChange(reason: WebsiteStatusReason::BalanceRestored->value, publicNote: WebsiteStatusReason::BalanceRestored->note()),
            );

            $counts['restored']++;
        }
    }
}
