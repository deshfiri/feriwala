<?php

use App\Domain\Account\Actions\EndSuspensionsThatRanOut;
use App\Domain\Account\Models\PendingRegistration;
use App\Domain\Audit\Actions\PurgeAuditLogs;
use App\Domain\Audit\Models\ErrorReport;
use App\Domain\Backup\Actions\CheckDatabaseBackups;
use App\Domain\Backup\Enums\BackupStatus;
use App\Domain\Backup\Models\DatabaseBackup;
use App\Domain\Billing\Actions\ExpireUnpaidPayments;
use App\Domain\Billing\Actions\ReconcileGatewayPayments;
use App\Domain\Billing\Actions\ReleaseStrandedCouponHolds;
use App\Domain\Billing\Actions\SettleLatePayments;
use App\Domain\Billing\Actions\SettleRefund;
use App\Domain\Billing\Models\PaymentLinkToken;
use App\Domain\Catalog\Search\ProductSearchIndex;
use App\Domain\ContentLibrary\Actions\ClearUnusedContentFiles;
use App\Domain\ContentLibrary\Actions\PublishDueReleases;
use App\Domain\ExternalStore\Actions\DispatchExternalStoreSyncs;
use App\Domain\Health\Actions\CheckBackgroundWork;
use App\Domain\Health\Queries\BackgroundWorkHealth;
use App\Domain\Inventory\Actions\ReleaseExpiredReservations;
use App\Domain\Kyc\Actions\AskForExpiredDocuments;
use App\Domain\Kyc\Actions\SweepKycDeadlines;
use App\Domain\Learning\Actions\PublishDueLearningVideos;
use App\Domain\Notification\Actions\PublishAnnouncement;
use App\Domain\Notification\Website\CollectSmsCharges;
use App\Domain\Order\Actions\CloseWholesaleChange;
use App\Domain\Order\Actions\ExpireUnconfirmedCodOrders;
use App\Domain\Order\Actions\ExpireUnpaidOrders;
use App\Domain\Order\Actions\FinishWholesaleChange;
use App\Domain\Order\Actions\ForgetUnfinishedOrders;
use App\Domain\Order\Actions\RecoverOutstandingCharges;
use App\Domain\Order\Actions\ReleaseCollectableReceivables;
use App\Domain\Order\Actions\ReleaseDueStorefrontProfits;
use App\Domain\Order\Actions\RemindShoppersByThemselves;
use App\Domain\Order\Actions\RetryCodConfirmationCodes;
use App\Domain\Order\Actions\SettleExchangeShare;
use App\Domain\Package\Actions\ManagePackageOffer;
use App\Domain\Package\Actions\SweepSubscriptionLifecycle;
use App\Domain\Referral\Actions\ReleaseDueReferralCommissions;
use App\Domain\Restriction\Actions\ExpireFeatureRestrictions;
use App\Domain\Risk\Actions\ForgetOldRiskData;
use App\Domain\Storage\Actions\CheckDirectUploads;
use App\Domain\Storage\Actions\ClearServerCopies;
use App\Domain\Storage\Actions\RunStorageMigration;
use App\Domain\Storage\DirectUploads;
use App\Domain\Storage\LargeUploads;
use App\Domain\Storage\R2StorageSettings;
use App\Domain\StoreUpdate\Actions\AdvanceStoreRollout;
use App\Domain\Supplier\Actions\ExpireOverdueFulfilmentCommitments;
use App\Domain\Supplier\Actions\NotifyExpiringSupplierDocuments;
use App\Domain\Supplier\Actions\SweepSupplierKycDeadlines;
use App\Domain\Supplier\Actions\WithdrawLeftOverCommitments;
use App\Domain\Wallet\Actions\SweepWalletBalances;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Website\Actions\AnnouncePromotionWindows;
use App\Domain\Website\Actions\DispatchDueWebhookRetries;
use App\Domain\Website\Actions\PruneStorefrontRequests;
use App\Domain\Website\Actions\RecoverWebsiteConnections;
use App\Domain\Website\Actions\RefreshWebsiteBestSellers;
use App\Domain\Website\Actions\SweepWebsiteLifecycle;
use App\Domain\Website\Actions\SyncWebsiteCatalogue;
use App\Domain\Website\Actions\SyncWebsiteInventory;
use App\Domain\Website\Models\TrackedEvent;
use App\Domain\Website\Tracking\Actions\DispatchDueTrackingRetries;
use Illuminate\Support\Facades\Schedule;

/*
 * Expired staff invitations are not pruned, deliberately.
 *
 * The starter kit deleted them nightly. An expired invitation stops being live
 * the moment its window closes — it occupies no staff seat and cannot be
 * accepted — so deleting it buys nothing and destroys the answer to "who did we
 * invite, and what happened to it", which is the sort of question that only
 * gets asked once the record is gone.
 */

/*
 * The §7.4 KYC deadline pass: warn what is due, act on what is overdue.
 *
 * `onOneServer` and `withoutOverlapping` are not optional here (§41). This sweep
 * restricts accounts and sends messages; running it twice concurrently on two
 * application servers would mean two texts and two audit entries for one event.
 * Both guards use the isolated Redis lock database, so a cache flush cannot drop
 * them.
 *
 * Does nothing until an administrator configures `kyc.deadline_days` — see
 * App\Domain\Kyc\KycDeadlines for why the default is "no deadline at all".
 */
Schedule::call(fn () => app(SweepKycDeadlines::class)->handle())
    // Named before onOneServer: a closure has no command string to key the
    // server lock on, and Laravel refuses rather than guessing.
    ->name('kyc-deadline-sweep')
    ->dailyAt('02:00')
    // 02:00 where the account holders are, not where the server is. Without
    // this a host in another region runs the sweep at a different local hour
    // and "overdue today" means a different day to the person it affects.
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Warn and enforce KYC deadlines (§7.4)');

/*
 * The same for a Vendor asked to verify again (D114): one rule for both.
 */
Schedule::call(fn () => app(SweepSupplierKycDeadlines::class)->handle())
    ->name('supplier-kyc-deadline-sweep')
    ->dailyAt('02:05')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Warn and enforce Vendor KYC deadlines (§7.4, D114)');

/*
 * A passport, driving licence or trade licence that has reached its expiry
 * date: the partner is asked to verify that section again (D111), as staff
 * would ask by hand. Off, or narrowed to some documents, under Settings → KYC.
 */
Schedule::call(fn () => app(AskForExpiredDocuments::class)->handle())
    ->name('kyc-expired-documents')
    ->dailyAt('02:15')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping();

/*
 * Banij's share of Partner-gateway orders (D36): collect what a missed event left
 * waiting, and close the holds whose deadline has passed.
 *
 * The verified-payment and Wallet-credit listeners do this at once; this is the
 * repair for a listener that failed or an event that never came, and the only
 * thing that ends a hold when nobody tops up. Idempotent under row locks, and
 * guarded against overlap for the same reason as every sweep here (§41).
 */
Schedule::call(fn () => app(ReleaseCollectableReceivables::class)->sweep())
    ->name('partner-receivable-collection-sweep')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Collect and expire Partner-gateway receivables (D36)');

/*
 * Notifications scheduled from Admin → Notifications go out when their time
 * comes. Each is locked as it is published, so this and a "Publish now" never
 * both send it; overlap is still guarded, as for every sweep here (§41).
 */
Schedule::call(fn () => app(PublishAnnouncement::class)->due())
    ->name('scheduled-notifications')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Publish scheduled partner and vendor notifications');

/*
 * The §8.4 subscription clock: renewal due, grace period, expiry.
 *
 * Same guards and for the same reason (§41). This pass sends messages and takes
 * package features away; two application servers running it at once would mean
 * two notifications for one event. `onOneServer` and `withoutOverlapping` both
 * use the isolated Redis lock database, so a cache flush cannot drop them.
 *
 * Idempotent on its own as well, not only by the lock: every move is made under
 * a row lock and only from a state that permits it, so a repeat pass finds the
 * term already moved and does nothing.
 *
 * Daily and early, before the KYC sweep, because a term expiring today should be
 * expired before anything else reasons about what the account is entitled to.
 */
Schedule::call(fn () => app(SweepSubscriptionLifecycle::class)->handle())
    ->name('subscription-lifecycle-sweep')
    ->dailyAt('01:30')
    // The account holder's day, not the server's: "expires on the 30th" has to
    // mean the 30th where they are.
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Move subscription terms through renewal, grace and expiry (§8.4)');

/*
 * Steadfast status reconciliation: the backstop for a callback that never came.
 *
 * Every five minutes, but each parcel is only asked about once its own wait has
 * passed (courier.steadfast.poll), and only a bounded batch per run, so this is
 * never a scan of history. It does nothing while Steadfast is switched off.
 * Idempotent with the webhook -- both apply a status through one locked action --
 * and guarded like the sweeps above (§41), so two servers cannot ask twice.
 */
Schedule::command('courier:steadfast-sync')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Check Steadfast for parcel status changes');

/*
 * The §9 payment deadline: close checkouts nobody paid for.
 *
 * Hourly, because the deadline is configured in hours — a daily pass would make
 * "48 hours" mean anything up to 72.
 *
 * Same guards as the sweeps above (§41). This one gives coupon slots back, and
 * two servers releasing the same hold would hand out one more promotion than the
 * limit allows. It is idempotent on its own as well: the cancellation goes
 * through the status map under a row lock, so a second pass finds the payment
 * already cancelled and does nothing — and `Paid` has no move to `Cancelled` at
 * all, so money that arrived can never be swept away.
 *
 * Does nothing until an administrator sets `billing.payment_deadline_hours`.
 * Cancelling real checkouts on a window nobody chose is not a safe default.
 */
Schedule::call(fn () => app(ExpireUnpaidPayments::class)->handle())
    ->name('payment-deadline-sweep')
    ->hourly()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Close unpaid checkouts past their deadline (§9)');

/*
 * A coupon held by a payment that already failed or was cancelled goes back
 * (D124). Every path that ends a payment releases its own hold; this catches
 * one that was missed, so a use and its budget are never stuck.
 */
Schedule::call(fn () => app(ReleaseStrandedCouponHolds::class)->handle())
    ->name('coupon-stranded-holds')
    ->hourly()
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Give back coupon holds of payments that ended unpaid (D124)');

/*
 * The §24.3 balance check: is every account still holding what it agreed to?
 *
 * Balances do not fall below a line by being written to — they fall below it
 * because a deadline arrived or a grace period ran out while nobody was looking.
 * So something has to come round and ask.
 *
 * Early, and before the reconciliation: an account that paid last night should
 * have its services back before anything else looks at it.
 *
 * `onOneServer` and `withoutOverlapping` are not optional here (§41). This pass
 * restricts accounts and sends messages; two application servers running it at
 * once would mean two texts for one shortfall. Idempotent on its own as well —
 * a live restriction can only exist once per stage, and a stamped grace deadline
 * is never moved — so a repeat pass finds the work done and writes nothing.
 */
/*
 * Owed charges (D55): what a Partner's wallet could not cover when a delivery
 * outcome or a return case charged it is collected once the money is there,
 * oldest first. Credits trigger it at once; this catches anything they missed.
 * Each charge is collected once under its own key.
 */
Schedule::call(fn () => app(RecoverOutstandingCharges::class)->handle())
    ->name('recover-outstanding-charges')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Collect owed delivery and return charges once the wallet can cover them (D55)');

Schedule::call(fn () => app(SweepWalletBalances::class)->handle())
    ->name('wallet-balance-check')
    ->dailyAt('02:30')
    // The account holder's day, not the server's: "your grace period ends on
    // the 30th" has to mean the 30th where they are.
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Check every wallet against what its account must hold (§24.3)');

/*
 * The activity log retention sweep (D29): remove entries older than the number of
 * days an administrator set under Settings → Activity log retention.
 *
 * Does nothing while that setting is off, which is the default — deleting a trail
 * is a choice somebody made, never what happens unconfigured. Each run that
 * removes anything leaves a permanent `audit.logs_purged` entry saying how much
 * and why. `onOneServer` keeps two servers from each recording the same purge.
 */
Schedule::call(fn () => app(PurgeAuditLogs::class)->purgeExpired())
    ->name('audit-log-retention')
    ->dailyAt('03:30')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Clear activity log entries older than the retention setting (D29)');

/*
 * The §28.1 wallet reconciliation: does every balance still add up?
 *
 * The ledger and the balance are written in one transaction, so they should
 * never diverge. "Should never" is not a control — this is. It re-derives every
 * wallet from its own entries and shouts when the two disagree, because the
 * failure mode of a financial system is rarely a crash; it is a number that has
 * been quietly wrong for a fortnight.
 *
 * Reads only, and repairs nothing: a sweep that silently corrected a balance
 * would destroy the evidence of whatever caused the drift, and §23.2 already has
 * a way to put things right that leaves a record.
 *
 * `onOneServer` because a second copy would double the alert, not the coverage.
 */
Schedule::call(fn () => app(VerifyLedgerIntegrity::class)->handle())
    ->name('ledger-integrity-check')
    ->dailyAt('03:00')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Re-derive every wallet from its ledger and alert on a mismatch (§28.1)');

/*
 * The §28.1 gateway reconciliation: does every provider agree with us?
 *
 * Notifications go missing. A payer closes the tab, an IPN is posted at a server
 * that was restarting, a webhook endpoint is misconfigured for an afternoon —
 * and a payment sits open while the money is sitting at the provider. Nothing
 * else in the system ever goes and asks.
 *
 * **Hourly**, unlike the daily sweeps above, because this one is about money
 * that has already left somebody's account. A day is a long time to hold a
 * confirmed payment open, and the pass is cheap: it asks only about payments
 * old enough to have finished, and only of providers that publish a status
 * lookup.
 *
 * Never downgrades anything. A settled payment is checked for a *mismatch* and
 * the disagreement is reported rather than applied — a stale provider answer
 * must not be able to un-pay something. A provider that cannot be reached leaves
 * every payment exactly as it was, including its checked timestamp, so an outage
 * is retried rather than recorded as a look.
 *
 * `onOneServer` because a second copy would double the provider traffic, not the
 * coverage. Both guards use the isolated Redis lock database (§41).
 */
Schedule::call(fn () => app(ReconcileGatewayPayments::class)->handle())
    ->name('gateway-reconciliation')
    ->everyTwoMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Ask each gateway what it thinks happened to our payments (§28.1)');

/*
 * The contract §6.1.2 expiry pass: give back stock held by reservations whose
 * window has run out.
 *
 * **Every minute**, because the shortest window is fifteen minutes: an hourly
 * pass would hold an unpaid online order's stock for up to seventy-five, and the
 * contract is explicit that expiry is the scheduler's job, not something that
 * happens lazily when somebody next reads the figure.
 *
 * `onOneServer` and `withoutOverlapping` for the same reasons as the sweeps
 * above (§41), and the pass is idempotent on its own as well: each reservation is
 * re-read under its own lock and expired only if it is still active and due, so
 * a second copy finds nothing left to do.
 */
Schedule::call(fn () => app(ReleaseExpiredReservations::class)->handle())
    ->name('stock-reservation-expiry')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Release stock reservations whose window has run out (§19.1)');

/*
 * ERP wholesale orders still waiting for payment (§14, §19.1, P4-10).
 *
 * Beside the reservation sweep and **every minute** for the same reason: an
 * unpaid order's stock is held against a fifteen-minute window. Confirms an order
 * whose payment settled without it, and cancels — giving the stock back — an
 * order whose payment failed, was cancelled or ran out of time.
 *
 * `onOneServer` and `withoutOverlapping` as above (§41). Idempotent on its own:
 * each order is re-read under its payment's settlement lock and its row lock.
 */
Schedule::call(fn () => app(ExpireUnpaidOrders::class)->handle())
    ->name('wholesale-order-payment-sweep')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Confirm or cancel wholesale orders waiting for payment (§14, §19.1)');

/*
 * Money that arrived after its order, change or top-up was over (D146).
 *
 * Settlement puts it where it belongs as it arrives: back to who paid it, or into the
 * wallet. This comes back to whatever stopped then. Every five minutes, as somebody's
 * money is waiting; a pass with nothing to do is one read of a small index.
 */
Schedule::call(fn () => app(SettleLatePayments::class)->handle())
    ->name('late-money-sweep')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Put money that came too late where it belongs (D146)');

/*
 * Changes to paid wholesale orders that wait for money (D71).
 *
 * First the ones whose payment arrived and whose settlement stopped before them:
 * made now, or the money given back. Then the ones nobody paid for in time: let
 * go, and what the wallet had set aside spendable again. The order itself was
 * never touched, so there is nothing to undo on it.
 */
Schedule::call(function () {
    app(FinishWholesaleChange::class)->catchUp();
    app(CloseWholesaleChange::class)->expire();
})
    ->name('wholesale-change-sweep')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Finish paid wholesale order changes and let go of those nobody paid for (D71)');

/*
 * Cash-on-delivery orders nobody confirmed (contract §6.1.2, P6-10).
 *
 * Beside the sweep above rather than inside it: that one follows payments,
 * this one follows confirmations. The window belongs to the stock the order is
 * holding, so closing it gives those units back — once, under the same locks
 * a confirmation arriving at that instant takes, so the order ends in one
 * state whichever of them is second.
 */
Schedule::call(fn () => app(ExpireUnconfirmedCodOrders::class)->handle())
    ->name('cod-confirmation-sweep')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Close cash-on-delivery orders nobody confirmed (P6-10)');

/*
 * Vendor orders nobody needs any more (D131, amended 2026-12-29): their order ended,
 * was changed, or the line went to another source. Whatever ends an order withdraws
 * them itself; this finds the ones left from before, and any forgotten. Ahead of the
 * sweep below, so a vendor reads that the goods are not needed, not that it was late.
 */
Schedule::call(fn () => app(WithdrawLeftOverCommitments::class)->handle())
    ->name('vendor-orders-left-over-sweep')
    ->hourly()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Withdraw vendor orders whose order ended or changed (D131)');

/*
 * Supplier fulfilment commitments nobody confirmed in time (Advanced Order
 * Management batch, Commit 2). A Supplier confirmation deadline is measured
 * in hours, not minutes, so an hourly pass is frequent enough; the line
 * returns to staff review without corrupting the order, payable or
 * inventory state.
 */
Schedule::call(fn () => app(ExpireOverdueFulfilmentCommitments::class)->handle())
    ->name('supplier-fulfilment-confirmation-sweep')
    ->hourly()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Cancel Vendor fulfilment commitments past their confirmation deadline');

/*
 * Confirmation codes the SMS provider did not take (§6.2, P6-10). Only those:
 * a code that reached the provider is never resent unasked. Each retry is an
 * ordinary send, held to the resend cooldown and the per-order ceiling.
 */
Schedule::call(fn () => app(RetryCodConfirmationCodes::class)->handle())
    ->name('cod-confirmation-code-retry')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Resend cash-on-delivery codes the SMS provider did not take (P6-10)');

/*
 * Refunds a gateway accepted and has not yet confirmed (§26.3, P6-12). Asks
 * the provider what became of each and moves it forward only on an answer;
 * an unreachable provider leaves it exactly where it was. A refund that
 * failed outright is never re-sent from here: sending money is a person's
 * decision, behind a confirmed password, and stays one.
 */
Schedule::call(function (): void {
    $settle = app(SettleRefund::class);

    foreach ($settle->pending() as $refund) {
        $settle->handle($refund);
    }
})
    ->name('refund-settlement-sweep')
    ->everyFifteenMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Ask gateways what became of refunds they accepted (§26.3)');

/*
 * The §16.4 website clock: grace, expiry, low balance, renewals (P5-11, P5-15).
 *
 * Nothing in §16.4 happens because somebody clicked something — a package
 * lapses, a balance falls below what was agreed, a domain reaches its last
 * month. Daily, and **after** the subscription sweep at 01:30: a term that
 * expired overnight should already have expired before this asks whether the
 * package still entitles a website.
 *
 * `onOneServer` and `withoutOverlapping` are not optional (§41). This pass
 * moves websites and sends renewal warnings; two application servers
 * running it at once would mean two messages for one expiry. Idempotent on its
 * own as well: every move goes through the status map under a row lock, and the
 * reminder stage stored on each service is what stops a second message.
 */
Schedule::call(fn () => app(SweepWebsiteLifecycle::class)->handle())
    ->name('website-lifecycle-sweep')
    ->dailyAt('02:15')
    // The partner's day, not the server's: "your domain expires on the 30th"
    // has to mean the 30th where they are.
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Move websites through grace, expiry, renewal and low balance (§16.4, §24.3)');

/*
 * Banij watching its own background work (Admin → System health). Every
 * minute: note that the scheduler ran, and tell the Super Admin and System
 * staff when no worker is reading the queues, a queue is backing up, or jobs
 * keep failing — and again when it is over.
 */
Schedule::call(fn () => app(CheckBackgroundWork::class)->handle())
    ->name('background-work-health')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Check the queues, workers and failed jobs, and tell staff when something is stuck');

/*
 * And while no worker is reading the queues, the scheduler works them itself,
 * a minute at a time, so payments, SMS and webhooks keep moving until
 * Supervisor is back. Does nothing while a worker is running.
 */
Schedule::command('health:drain-queues')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(5)
    ->runInBackground()
    ->when(fn () => config('health.fallback.enabled') === true && app(BackgroundWorkHealth::class)->workersNeeded())
    ->description('Work the queues while no queue worker is running');

/*
 * Webhook retries that have come due (contract §7.3, P5-26).
 *
 * Every minute, because the first retry is ten seconds after a failure and the
 * schedule lives in the delivery record rather than in delayed queue jobs — a
 * worker restarting mid-backoff loses nothing. Idempotent: each attempt re-reads
 * its delivery under a row lock and sends nothing that is already finished.
 */
Schedule::call(fn () => app(DispatchDueWebhookRetries::class)->handle())
    ->name('website-webhook-retries')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Queue webhook deliveries whose next attempt is due (contract §7.3)');

/*
 * Partner storefront connections put right without a person (2026-12-18).
 *
 * Every five minutes: each website's health worked out again, a refresh sent
 * for catalogue changes that did not arrive, given-up deliveries sent again
 * once the store is back, and long waits cut short; and a website held back
 * for its package or wallet brought back once the account may have one. Daily:
 * every storefront told to read its catalogue again, so nothing a lost
 * delivery left behind lasts more than a day. Each is idempotent.
 */
Schedule::call(fn () => app(RecoverWebsiteConnections::class)->handle())
    ->name('website-connection-recovery')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Put partner storefront connections right');

Schedule::call(fn () => app(SweepWebsiteLifecycle::class)->restoreReady())
    ->name('website-restore-ready')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Bring back websites whose account may have one again');

Schedule::call(fn () => app(RecoverWebsiteConnections::class)->refreshAll())
    ->name('website-daily-refresh')
    ->dailyAt('04:30')
    ->timezone(config('app.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Tell every partner storefront to read its catalogue again');

/*
 * Marketing and conversion tracking: queue every event whose next attempt is
 * due, and keep the event log to `website.tracking.retain_days`.
 */
Schedule::call(fn () => app(DispatchDueTrackingRetries::class)->handle())
    ->name('website-tracking-retries')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Queue tracking events whose next attempt is due');

Schedule::call(fn () => TrackedEvent::query()
    ->whereIn('status', [TrackedEvent::SENT, TrackedEvent::SKIPPED, TrackedEvent::FAILED])
    ->where('created_at', '<', now()->subDays((int) config('website.tracking.retain_days', 90)))
    ->delete())
    ->name('website-tracking-prune')
    ->dailyAt('03:40')
    ->onOneServer()
    ->description('Remove tracking events older than the retention period');

/*
 * Near-real-time stock for storefronts (§17.2, P5-22, P5-25).
 *
 * Every five minutes: stock moves for reasons no website action announces, so
 * this compares each published product's availability with what its storefront
 * was last told and sends only the change.
 */
Schedule::call(fn () => app(SyncWebsiteInventory::class)->handle())
    ->name('website-inventory-sync')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Tell storefronts about stock that changed (contract §7.1)');

/*
 * Scheduled catalogue reconciliation (§17.2, P5-22, P5-25).
 *
 * Every fifteen minutes: catches what no partner action announced — Banij
 * changing a product centrally, a selection whose last event never went out.
 */
Schedule::call(fn () => app(SyncWebsiteCatalogue::class)->sweep())
    ->name('website-catalogue-sync')
    ->everyFifteenMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Re-announce storefront products that are out of date (§17.2)');

/*
 * Storefront updates (D49, D51). Every minute: stores that update automatically
 * join the newest release, those due are asked, a sending stops on trouble, and
 * the next store begins. Nothing to do costs a few small queries.
 */
Schedule::call(fn () => app(AdvanceStoreRollout::class)->tick())
    ->name('store-updates')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Move the sending of storefront versions on (D49, D51)');

/*
 * Best sellers (C3). Every fifteen minutes the 30-day sales summary is rebuilt
 * in one transaction, so `sort=best_selling` is at most fifteen minutes behind
 * and never aggregates orders on a storefront request.
 */
Schedule::call(fn () => app(RefreshWebsiteBestSellers::class)->handle())
    ->name('website-best-sellers')
    ->everyFifteenMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Rebuild each website\'s 30-day best sellers (C3)');

/*
 * The Learning Center (decided 2026-12-14): every scheduled learning video
 * whose publication time has come goes live, and Partners are told when staff
 * asked for it. Each video is re-read under its lock, so it goes live once.
 */
Schedule::call(fn () => app(PublishDueLearningVideos::class)->handle())
    ->name('learning-publish-due')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Publish learning videos whose scheduled time has come');

/*
 * The Content Library (D92): scheduled releases go out, each read again under its
 * lock so it goes out once; and files nothing refers to any more are deleted.
 */
Schedule::call(fn () => app(PublishDueReleases::class)->handle())
    ->name('content-library-publish-due')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Publish Content Library releases whose scheduled time has come (D92)');

Schedule::call(function (): void {
    app(ClearUnusedContentFiles::class)->handle();
    app(LargeUploads::class)->sweep();
})
    ->name('content-library-clear-unused')
    ->hourlyAt(50)
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Delete Content Library uploads nobody published, replaced files and old ZIPs (D92)');

/*
 * Flash deals opening and closing (C4). Every minute, because a window's edge
 * changes the price on its own; each edge is announced once, however often
 * this runs.
 */
Schedule::call(fn () => app(AnnouncePromotionWindows::class)->handle())
    ->name('website-promotion-windows')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Announce storefront promotions that have opened or closed (C4)');

/*
 * Package offers starting and ending by themselves (D156). The price follows
 * the clock on its own; this only writes each change down once, for the audit
 * log, so a late or missed run never charges anybody the wrong price.
 */
Schedule::call(fn () => app(ManagePackageOffer::class)->recordClockChanges())
    ->name('package-offer-changes')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Record package offers that started or ended by themselves (D156)');

/*
 * The referral commission outbox (D24, P7-43). Pays commissions whose holding
 * period has passed and retries reversals a wallet could not carry. Each row
 * is re-read under a lock and posted with its own idempotency key, so this
 * running beside the post-activation job pays nothing twice.
 */
/*
 * Answers to storefront writes, kept well past the contract's 24-hour replay
 * window and then forgotten (P5-21). The orders they created are untouched.
 */
Schedule::call(fn () => app(PruneStorefrontRequests::class)->handle())
    ->name('storefront-request-prune')
    ->dailyAt('03:40')
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Forget storefront write answers nobody may replay (P5-21)');

Schedule::call(fn () => app(ReleaseDueReferralCommissions::class)->handle())
    ->name('referral-commission-release')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Pay due Partner Network commissions and retry owed reversals (D24)');

/*
 * Partner Storefront profit. Every minute: credit each profit whose 24-hour
 * hold after Delivered has ended, look again at blocked ones, take owed
 * reversals the Wallet can now carry, and catch up a delivered order with no
 * profit yet. Each credit is keyed by its order, so a repeated run adds nothing.
 */
Schedule::call(fn () => app(ReleaseDueStorefrontProfits::class)->handle())
    ->name('storefront-profit-release')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Credit Partner Storefront profit after its 24-hour hold');

Schedule::call(fn () => app(SettleExchangeShare::class)->releaseDue())
    ->name('exchange-share-release')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description("Post the Partner's share of an exchange's price difference after its 24-hour hold");

/*
 * External store orders (D29). Every ten minutes each live connection is
 * queued for a sync — the safety net under its webhooks. The syncs run on the
 * queue and lock per store; nothing here calls a store itself.
 */
Schedule::call(fn () => app(DispatchExternalStoreSyncs::class)->handle())
    ->name('external-store-sync')
    ->everyTenMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Queue order syncs for connected external stores (D29)');

/*
 * Payment hub links a month past their expiry (D41): nothing reads them any
 * more. The token was never stored, only its hash.
 */
Schedule::call(fn () => app(CollectSmsCharges::class)->sweep())
    ->name('website-sms-charges')
    ->hourly()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Take website SMS charges still owed from wallets that now have money (D42)');

Schedule::command('model:prune', ['--model' => [PaymentLinkToken::class]])
    ->daily()
    ->name('payment-hub:prune-links')
    ->withoutOverlapping();

/*
 * Fraud protection (D47): where old orders came from is forgotten after the
 * retention period, and couriers' answers within thirty days.
 */
Schedule::call(fn () => app(ForgetOldRiskData::class)->handle())
    ->name('fraud-protection-forget')
    ->dailyAt('03:55')
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Forget fraud protection data past its retention (D47)');

// Files sent to R2 for a form that was never sent (D73).
Schedule::call(fn () => app(DirectUploads::class)->sweep())
    ->hourlyAt(20)
    ->name('uploads:sweep')
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Delete files sent to Cloudflare R2 that no form ever claimed (D73)');

// Whether browsers can send files straight to R2 (D73): every hour while they
// cannot, because the rule may have been added or R2 could not be reached the last
// time; and once a day while they can, because somebody may change the bucket.
Schedule::call(fn () => app(CheckDirectUploads::class)->handle())
    ->name('uploads:check')
    ->hourlyAt(40)
    ->when(fn () => app(R2StorageSettings::class)->isAvailable() && (! app(DirectUploads::class)->isReady() || now()->hour === 4))
    ->onOneServer()
    ->withoutOverlapping()
    ->description('See whether browsers can send files straight to Cloudflare R2 (D73)');

// Uploads live on R2 and nowhere else (D73; Project Owner, 2026-12-17). A file that is
// on this server all the same -- kept while R2 was off, or the original of one moved
// since -- goes to R2 by itself, and its copy here once R2 is proved to hold the same.
Schedule::call(function (): void {
    rescue(fn () => app(RunStorageMigration::class)->handle('migrate'));
    app(ClearServerCopies::class)->handle();
})
    ->name('uploads:leave-the-server')
    ->hourlyAt(50)
    ->when(fn () => app(ClearServerCopies::class)->applies())
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Move files still on this server to Cloudflare R2 and remove the copies (D73)');

// Registrations nobody verified (D152): the personal details in them go as soon
// as they can no longer become an account.
Schedule::command('model:prune', ['--model' => [PendingRegistration::class]])
    ->hourly()
    ->name('pending-registrations:prune')
    ->onOneServer()
    ->withoutOverlapping();

// Error reports are kept 90 days: long enough to answer anyone quoting a reference.
Schedule::command('model:prune', ['--model' => [ErrorReport::class]])
    ->dailyAt('04:10')
    ->name('error-reports:prune')
    ->onOneServer()
    ->withoutOverlapping();

// Failed jobs are kept health.failed_keep_days (7): long enough to look into
// one, and System health shows recent trouble only, with nobody clearing it.
Schedule::command('queue:prune-failed', ['--hours' => max(1, (int) config('health.failed_keep_days')) * 24])
    ->dailyAt('04:20')
    ->name('failed-jobs:prune')
    ->onOneServer()
    ->withoutOverlapping();

/*
 * Supplier KYC documents with an expiry date: a reminder a month before they
 * lapse and another once they have, each sent once.
 */
Schedule::call(fn () => app(NotifyExpiringSupplierDocuments::class)->handle())
    ->dailyAt('08:30')
    ->name('supplier-documents:expiry-reminders')
    ->onOneServer()
    ->withoutOverlapping();

/*
 * The nightly copy of the database, to a bucket of its own (D97). Tried every
 * hour from 03:00 until one is good, so a deploy or a bad connection at that
 * moment costs nothing, and in a process of its own, so nothing else waits.
 */
Schedule::command('backup:database')
    ->cron('0 '.config('backup.first_hour').'-'.config('backup.last_hour').' * * *')
    ->timezone(config('app.timezone'))
    ->name('database-backup')
    ->onOneServer()
    ->withoutOverlapping(180)
    ->runInBackground();

// And the one somebody asked for in Admin → Backups, within a minute.
Schedule::command('backup:database', ['--waiting'])
    ->everyMinute()
    ->when(fn () => DatabaseBackup::query()->where('status', BackupStatus::Waiting)->exists())
    ->name('database-backup:asked-for')
    ->onOneServer()
    ->withoutOverlapping(180)
    ->runInBackground();

// After the night's last try: staff are told when there is no recent good copy.
Schedule::call(fn () => app(CheckDatabaseBackups::class)->handle())
    ->dailyAt('07:30')
    ->timezone(config('app.timezone'))
    ->name('database-backup:check')
    ->onOneServer()
    ->withoutOverlapping();

/*
 * Orders shoppers left unfinished (D99): the one SMS a shop may have sent by
 * itself, and what was kept of a shopper forgotten after 30 days.
 */
Schedule::call(fn () => app(RemindShoppersByThemselves::class)->handle())
    ->name('unfinished-orders-remind')
    ->everyFiveMinutes()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Remind shoppers who left without ordering, for shops that switched it on (D99)');

Schedule::call(fn () => app(ForgetUnfinishedOrders::class)->handle())
    ->name('unfinished-orders-forget')
    ->dailyAt('03:25')
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Delete unfinished orders 30 days after their shopper left (D99)');

/*
 * The words products are found by (D98): what changed is made again every minute,
 * so a search has nothing to wait for, and everything each night, for what no
 * product can tell (a category moved under another, a renamed variation).
 */
Schedule::call(fn () => app(ProductSearchIndex::class)->refresh())
    ->name('product-search-refresh')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Keep the product search in step with the products (D98)');

Schedule::call(fn () => app(ProductSearchIndex::class)->rebuild())
    ->name('product-search-rebuild')
    ->dailyAt('04:10')
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Make the whole product search again (D98)'); /*
 * Feature restrictions whose time ran out (D137). The feature came back the
 * moment its restriction ended, because every check reads the clock; this
 * closes the row, records it and tells the account, once.
 */
Schedule::call(fn () => app(ExpireFeatureRestrictions::class)->sweep())
    ->name('feature-restriction-expiry')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Close and announce feature restrictions that have run out (D137)');

/*
 * Partners and vendors suspended for a period that is over (D149): the account
 * opens again, with its history, audit entry and notice.
 */
Schedule::call(fn () => app(EndSuspensionsThatRanOut::class)->sweep())
    ->name('suspension-expiry')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping()
    ->description('Lift suspensions whose period is over (D149)');
