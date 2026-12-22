<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\PaymentLogRedactor;
use App\Domain\Notification\Actions\CheckSmsBalance;
use App\Domain\Notification\Actions\ConfigureSms;
use App\Domain\Notification\Actions\ConfigureSmsCredentials;
use App\Domain\Notification\Actions\SendTestSms;
use App\Domain\Notification\Actions\ToggleSmsEvent;
use App\Domain\Notification\Enums\MailServer;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\Enums\SmsStatus;
use App\Domain\Notification\MailSettings;
use App\Domain\Notification\Models\SmsMessageRecord;
use App\Domain\Notification\Policies\SmsSettingsPolicy;
use App\Domain\Notification\SmsEventSwitch;
use App\Domain\Notification\Website\SmsPricing;
use App\Domain\Website\Actions\ConfigureCheckoutVerificationPolicy;
use App\Domain\Website\CheckoutVerification;
use App\Http\Controllers\Controller;
use App\Integrations\Sms\Exceptions\SmsProviderUnavailable;
use App\Integrations\Sms\SmsProviderManager;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Rules\DecimalAmountRule;
use App\Support\Search\Search;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * SMS: whether it is on, and who carries it (§30).
 *
 * Every configured provider is listed, with whether it is built and ready.
 *
 * No provider credential is ever sent to the browser: the screen reports
 * whether a credential is present and the *names* of the ones that are not;
 * the value itself only travels inbound, exactly as
 * {@see PaymentGatewayController} already holds
 * gateway credentials to (§42).
 */
class SmsController extends Controller
{
    /** Recent messages shown at a time. */
    private const MESSAGES_PER_PAGE = 10;

    public function __construct(
        protected ConfigureSms $configure,
        protected ConfigureSmsCredentials $configureCredentials,
        protected SmsProviderManager $providers,
        protected PaymentLogRedactor $redactor,
        protected SmsEventSwitch $events,
        protected CheckoutVerification $storefrontVerification,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);

        abort_unless(SmsSettingsPolicy::canView($actor), 403);

        $status = SmsStatus::tryFrom($request->string('status')->toString())?->value;
        $search = $request->string('search')->toString();

        return Inertia::render('admin/sms', [
            'settings' => [
                'enabled' => $this->providers->isEnabled(),
                'provider' => $this->providers->active(),
                'can_send' => $this->providers->canSend(),
                // Whether every storefront must ask its cash-on-delivery customers
                // for an SMS code, whatever each Partner prefers.
                'storefront_verification_required' => $this->storefrontVerification->requiredByPlatform(),
            ],
            'providers' => $this->providers->catalogue(),

            /*
             * §30.2's delivery status, failed-SMS log and history, in one list:
             * ten at a time, newest first, narrowed by status or by the number
             * it went to (2026-12-18: it was one endless column of fifty).
             */
            'messages' => SmsMessageRecord::query()
                ->when($status !== null, fn ($query) => $query->where('status', $status))
                // Searched by the number it went to, however it is typed.
                ->tap(fn ($query) => Search::in($query, $search, [Search::phone('sms_messages.recipient')]))
                ->orderByDesc('id')
                ->paginate(self::MESSAGES_PER_PAGE)
                ->withQueryString()
                ->through(fn (SmsMessageRecord $message) => [
                    'id' => $message->public_id,
                    'event' => $message->event,

                    // Masked here even though the row holds it in full: this is
                    // a screen, and a screen full of phone numbers is a screen
                    // that leaks them over somebody's shoulder (§42).
                    'recipient' => $this->redactor->mask($message->recipient),

                    'status' => $message->status->value,
                    'status_label' => $message->status->label(),
                    'status_tone' => $message->status->tone(),
                    'segments' => $message->segments,
                    'attempts' => $message->attempts,
                    'provider' => $message->provider,
                    'error' => $message->error,
                    'at' => $message->created_at?->toIso8601String(),
                ]),
            'message_filters' => ['status' => $status],
            'message_statuses' => array_map(
                fn (SmsStatus $one) => ['value' => $one->value, 'label' => $one->label()],
                SmsStatus::cases(),
            ),

            /*
             * §30's per-event switch: every event that sends a text, whether
             * its own switch is on, and how many it has sent. One-time codes
             * warn before being switched off — see {@see SmsEvent}.
             */
            'events' => $this->eventRows(),

            // What one website SMS costs its owner, and Banij's SMTP server (D42).
            'website_sms_price' => app(SmsPricing::class)->perSms()->jsonSerialize(),
            'mail' => app(MailSettings::class)->summary(MailServer::Platform),
            // The second server: what partners' storefronts send their shoppers.
            'storefront_mail' => app(MailSettings::class)->summary(MailServer::Storefront),
            // Whether each server's mail actually reaches anybody right now.
            'mail_delivery' => [
                'platform' => app(MailSettings::class)->delivery(MailServer::Platform),
                'storefront' => app(MailSettings::class)->delivery(MailServer::Storefront),
            ],

            'can' => ['manage' => SmsSettingsPolicy::canManage($actor)],
        ]);
    }

    /**
     * What one website SMS (per part) costs its owner (D42). ৳0 charges nothing.
     */
    public function updateWebsitePrice(Request $request, SmsPricing $pricing): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(SmsSettingsPolicy::canManage($actor), 403);

        $validated = $request->validate([
            'price' => ['required', new DecimalAmountRule(Currency::BDT)],
        ]);

        $pricing->set($actor, DecimalAmount::parse((string) $validated['price'], Currency::BDT));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('messaging.price.saved')]);

        return back();
    }

    /**
     * Banij's SMTP server for every email (D42). The password is write-only:
     * an empty field keeps the one saved.
     */
    public function updateMail(Request $request, MailSettings $mail): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(SmsSettingsPolicy::canManage($actor), 403);

        $validated = $request->validate([
            'server' => ['nullable', Rule::enum(MailServer::class)],
            'enabled' => ['required', 'boolean'],
            'host' => ['required_if_accepted:enabled', 'nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.-]+$/'],
            'port' => ['required_if_accepted:enabled', 'nullable', 'integer', 'between:1,65535'],
            'encryption' => ['required', Rule::in(MailSettings::ENCRYPTIONS)],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'from_address' => ['required_if_accepted:enabled', 'nullable', 'email', 'max:255'],
            'from_name' => ['nullable', 'string', 'max:120'],
        ]);

        $mail->save($actor, [
            'enabled' => (bool) $validated['enabled'],
            'host' => (string) ($validated['host'] ?? ''),
            'port' => (int) ($validated['port'] ?? 587),
            'encryption' => (string) $validated['encryption'],
            'username' => $validated['username'] ?? null,
            'password' => $validated['password'] ?? null,
            'from_address' => (string) ($validated['from_address'] ?? ''),
            'from_name' => $validated['from_name'] ?? null,
        ], MailServer::tryFrom((string) ($validated['server'] ?? '')) ?? MailServer::Platform);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('messaging.mail.saved')]);

        return back();
    }

    /** One test email through the saved SMTP settings. */
    public function testMail(Request $request, MailSettings $mail): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(SmsSettingsPolicy::canManage($actor), 403);

        $validated = $request->validate([
            'test_email' => ['required', 'email', 'max:255'],
            'server' => ['nullable', Rule::enum(MailServer::class)],
        ]);

        $error = $mail->sendTest(
            (string) $validated['test_email'],
            MailServer::tryFrom((string) ($validated['server'] ?? '')) ?? MailServer::Platform,
        );

        if ($error !== null) {
            throw ValidationException::withMessages(['mail' => __('messaging.mail.test_failed', ['error' => $error])]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('messaging.mail.test_sent', ['email' => $validated['test_email']])]);

        return back();
    }

    /**
     * Switch SMS on or off for one event.
     */
    public function toggleEvent(Request $request, ToggleSmsEvent $toggle): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(SmsSettingsPolicy::canManage($actor), 403);

        $validated = $request->validate([
            'event' => ['required', Rule::enum(SmsEvent::class)],
            'enabled' => ['required', 'boolean'],
        ]);

        $event = SmsEvent::from($validated['event']);
        $enabled = (bool) $validated['enabled'];

        $toggle->handle($actor, $event, $enabled);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(
            $enabled ? 'sms.event_switch.enabled' : 'sms.event_switch.disabled',
            ['event' => $event->describe()['title']],
        )]);

        return back();
    }

    /**
     * Require the order confirmation code of every storefront, or leave it to each
     * Partner.
     */
    public function updateStorefrontVerification(Request $request, ConfigureCheckoutVerificationPolicy $configure): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(SmsSettingsPolicy::canManage($actor), 403);

        $validated = $request->validate([
            'required' => ['required', 'boolean'],
        ]);

        $configure->handle($actor, (bool) $validated['required']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('sms.storefront_verification.saved')]);

        return back();
    }

    /**
     * @return list<array{event: string, title: string, description: string, one_time_code: bool, enabled: bool, sent: int}>
     */
    protected function eventRows(): array
    {
        /** @var array<string, int> $sent */
        $sent = SmsMessageRecord::query()
            ->where('status', SmsStatus::Sent)
            ->whereIn('event', array_map(fn (SmsEvent $event) => $event->value, SmsEvent::cases()))
            ->toBase()
            ->selectRaw('event, count(*) as total')
            ->groupBy('event')
            ->pluck('total', 'event')
            ->map(fn ($total) => (int) $total)
            ->all();

        return array_map(fn (SmsEvent $event) => [
            'event' => $event->value,
            ...$event->describe(),
            'one_time_code' => $event->isOneTimeCode(),
            'enabled' => $this->events->isSwitchedOn($event->value),
            'sent' => $sent[$event->value] ?? 0,
        ], SmsEvent::cases());
    }

    public function update(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(SmsSettingsPolicy::canManage($actor), 403);

        $validated = $request->validate([
            'server' => ['nullable', Rule::enum(MailServer::class)],
            'enabled' => ['required', 'boolean'],
            'provider' => ['nullable', 'string', 'max:40'],
        ]);

        try {
            $this->configure->handle(
                $actor,
                (bool) $validated['enabled'],
                $validated['provider'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['provider' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('sms.saved')]);

        return back();
    }

    /**
     * Store credentials for one SMS provider.
     */
    public function updateCredentials(Request $request): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(SmsSettingsPolicy::canManage($actor), 403);

        $validated = $request->validate([
            // Only providers with a driver can be configured.
            'provider' => ['required', Rule::in($this->providers->available())],
            'credentials' => ['array'],
            'credentials.*' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var array<string, string|null> $credentials */
        $credentials = $validated['credentials'] ?? [];

        try {
            $this->configureCredentials->handle($actor, $validated['provider'], $credentials);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['provider' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('sms.credentials_saved')]);

        return back();
    }

    /**
     * Ask a provider what balance it has left.
     */
    public function checkBalance(Request $request, CheckSmsBalance $check): RedirectResponse
    {
        abort_unless(SmsSettingsPolicy::canManage($this->actor($request)), 403);

        $validated = $request->validate([
            'provider' => ['required', Rule::in($this->providers->available())],
        ]);

        try {
            $balance = $check->handle($validated['provider']);
        } catch (InvalidArgumentException|SmsProviderUnavailable $exception) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $exception->getMessage()]);

            return back();
        }

        Inertia::flash('toast', $balance === null
            ? ['type' => 'info', 'message' => __('sms.balance.not_reported')]
            : ['type' => 'success', 'message' => __('sms.balance.result', ['balance' => $balance])]);

        return back();
    }

    /**
     * Send one test message through a provider, to prove its credentials work.
     */
    public function sendTest(Request $request, SendTestSms $send): RedirectResponse
    {
        $actor = $this->actor($request);

        abort_unless(SmsSettingsPolicy::canManage($actor), 403);

        $validated = $request->validate([
            'provider' => ['required', Rule::in($this->providers->available())],
            'recipient' => ['required', 'string', 'max:20'],
        ]);

        try {
            $result = $send->handle($actor, $validated['provider'], $validated['recipient']);
        } catch (InvalidArgumentException $exception) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $exception->getMessage()]);

            return back();
        }

        Inertia::flash('toast', $result->accepted
            ? ['type' => 'success', 'message' => __('sms.test.sent')]
            : ['type' => 'error', 'message' => __('sms.test.failed', ['reason' => $result->error ?? ''])]);

        return back();
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }
}
