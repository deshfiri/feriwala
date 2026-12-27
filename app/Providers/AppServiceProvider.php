<?php

namespace App\Providers;

use App\Domain\Account\ContactVerification\ContactVerificationLog;
use App\Domain\Billing\Events\PartnerGatewayPaymentVerified;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Catalog\Events\WholesalePriceChanged;
use App\Domain\Courier\Events\SteadfastStatusNeedsReview;
use App\Domain\Health\Listeners\RecordWorkerHeartbeat;
use App\Domain\Notification\Listeners\BroadcastStoredNotification;
use App\Domain\Notification\MailSettings;
use App\Domain\Order\Actions\SyncCancelledOrderRefund;
use App\Domain\Order\Actions\SyncReturnRefund;
use App\Domain\Order\Actions\SyncUndeliveredRefund;
use App\Domain\PlatformFee\Events\PlatformFeeRatesChanged;
use App\Domain\Restriction\FeatureRestrictions;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Events\WalletCredited;
use App\Http\Middleware\RequirePasswordInPlace;
use App\Listeners\AnnounceSteadfastReview;
use App\Listeners\CollectPartnerReceivableOnVerifiedPayment;
use App\Listeners\CollectSmsChargesOnWalletCredit;
use App\Listeners\RecalculateStorefrontProfitsOnPlatformFeeChange;
use App\Listeners\RecalculateStorefrontProfitsOnPriceChange;
use App\Listeners\RecordContactVerificationEvent;
use App\Listeners\RecordEmailVerification;
use App\Listeners\RecoverOutstandingChargesOnWalletCredit;
use App\Listeners\ReleasePartnerReceivablesOnWalletCredit;
use App\Listeners\SecureAccountAfterPasswordReset;
use App\Notifications\Queue\SendQueuedNotificationWithRetries;
use App\Support\Errors\ErrorReference;
use App\Support\Mail\OneWaitSmtpTransport;
use App\Support\Mail\PacedTransport;
use App\Support\Security\PasswordPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
         * One settings reader per request.
         *
         * It holds the whole table for the life of the request so ten reads
         * cost one Redis call — which only works if there is one of it.
         * Resolved fresh each time, two instances kept divergent caches, and a
         * write through one was invisible to the other for the rest of the
         * request: a gateway credential saved and then immediately read back as
         * "not configured", a switch turned off that the same request still
         * reported as on.
         */
        $this->app->singleton(SettingsRepository::class);

        // One error reference per request: the log, the error report and the pop-up quote the same one.
        $this->app->scoped(ErrorReference::class);
        $this->app->scoped(FeatureRestrictions::class);
        $this->app->scoped(ContactVerificationLog::class);

        // Every queued notification waits and tries again before it counts as failed.
        $this->app->bind(SendQueuedNotifications::class, SendQueuedNotificationWithRetries::class);

        // Every "confirm your password" is asked over the page the person is on,
        // and what they were doing then carries on (D91).
        $this->app->bind(RequirePassword::class, fn (Application $app) => new RequirePasswordInPlace(
            $app->make(ResponseFactory::class),
            $app->make(UrlGenerator::class),
            $app->make('config')->get('auth.password_timeout'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // What a visitor typed into a contact form, or a shop sent, is shown in
        // an email as typed: never read as a link or a picture to fetch.
        Markdown::withSecuredEncoding();

        // Registered explicitly rather than left to discovery: an audit entry
        // that stops being written because a convention changed is one nobody
        // notices is missing.
        Event::listen(Verified::class, RecordEmailVerification::class);
        Event::listen(Verified::class, RecordContactVerificationEvent::class);

        /*
         * A reset changes the password and, on its own, changes nothing about
         * a session that is already open — which is exactly the situation a
         * reset is usually being done about (§6, P1-19).
         */
        Event::listen(PasswordReset::class, SecureAccountAfterPasswordReset::class);

        // Every stored notification reaches its recipient's open tabs live.
        Event::listen(NotificationSent::class, BroadcastStoredNotification::class);

        // Every queue worker says it is alive, so Banij notices when none is.
        Event::listen(Looping::class, RecordWorkerHeartbeat::class);

        // A Steadfast parcel flagged for a person to look at is told to staff, once.
        Event::listen(SteadfastStatusNeedsReview::class, AnnounceSteadfastReview::class);

        /*
         * Banij's share of a Partner-gateway order is taken from the Partner's Wallet
         * when the Partner's payment is verified and again whenever money arrives
         * (D36). Both go through the same oldest-first path and are idempotent.
         */
        Event::listen(PartnerGatewayPaymentVerified::class, CollectPartnerReceivableOnVerifiedPayment::class);
        Event::listen(WalletCredited::class, ReleasePartnerReceivablesOnWalletCredit::class);
        // What the account owes for website SMS is taken from the money that arrived (D42).
        Event::listen(WalletCredited::class, CollectSmsChargesOnWalletCredit::class);
        // What the Partner owes for delivery outcomes and return cases, oldest first (D55).
        Event::listen(WalletCredited::class, RecoverOutstandingChargesOnWalletCredit::class);
        // A Storefront profit follows the product's wholesale price until it is credited.
        Event::listen(WholesalePriceChanged::class, RecalculateStorefrontProfitsOnPriceChange::class);
        // And the Platform fee's rate, for as long as its order awaits payment (D140).
        Event::listen(PlatformFeeRatesChanged::class, RecalculateStorefrontProfitsOnPlatformFeeChange::class);

        // Banij's own SMTP server, when an administrator has set it up (D42). Not
        // before the database exists: a fresh install has no settings yet.
        // Storefront mail sends as the default mailer does until told otherwise —
        // set before the database is read, so a database that is down cannot
        // leave the storefront mailer half-configured.
        /*
         * Every SMTP server is sent to no faster than it accepts (2026-12-18):
         * MAIL_PER_SECOND each second, counted per server account across all
         * workers, waiting and trying again when it still says "too many". One
         * that goes silent is waited for once (OneWaitSmtpTransport).
         */
        $this->callAfterResolving('mail.manager', function (MailManager $manager): void {
            $manager->extend('smtp', fn (array $config): TransportInterface => new PacedTransport(
                OneWaitSmtpTransport::from((fn (array $config) => $this->createSmtpTransport($config))->call($manager, $config)),
                app(RateLimiter::class),
                sha1(($config['url'] ?? '').'|'.($config['host'] ?? '').'|'.($config['username'] ?? '')),
                (int) config('mail.per_second', 2),
            ));
        });

        MailSettings::mirrorDefaultForStorefront();

        try {
            app(MailSettings::class)->apply();
        } catch (Throwable) {
            // No settings table yet, or the database is not reachable: mail as .env says.
        }

        /*
         * Queued mail (partner updates, storefront order emails) is sent by
         * workers that run for days. Before each job, read the mail servers
         * again, so one saved in Settings is used straight away rather than
         * after the next worker restart.
         */
        Queue::before(function (): void {
            try {
                app(SettingsRepository::class)->refresh();
                app(MailSettings::class)->apply();
            } catch (Throwable) {
                // Keep sending as before; the job itself decides what to do.
            }
        });

        /*
         * A refund for returned goods tells its return what happened to the
         * money (P6-12). Hung off the refund row itself because a decision, a
         * gateway answer and the pending-refund sweep all move it, and one hook
         * here reaches all three — and billing stays unaware that returns exist.
         */
        RefundRequest::updated(function (RefundRequest $refund): void {
            if ($refund->wasChanged('status')) {
                app(SyncReturnRefund::class)->handle($refund);
                // An undelivered order refunded at its customer's request (D56).
                app(SyncUndeliveredRefund::class)->handle($refund);
                // A cancelled order whose customer has all their money back (D75).
                app(SyncCancelledOrderRefund::class)->handle($refund);
            }
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        /*
         * §6's strong-password rule, in every environment.
         *
         * It was production-only, and returning null there means Laravel falls
         * back to eight characters and nothing else — so development, staging
         * and the entire test suite ran a policy nobody had chosen, and the real
         * one was never exercised anywhere it could be observed.
         */
        Password::defaults(fn (): Password => PasswordPolicy::rules());
    }
}
