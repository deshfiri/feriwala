<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Courier\Actions\ConfigureCourierAccount;
use App\Domain\Courier\Actions\RotateCourierWebhookSecret;
use App\Domain\Courier\CourierAccounts;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Policies\CourierSettingsPolicy;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Http\Controllers\Controller;
use App\Integrations\Courier\Booking\ParcelBookers;
use App\Integrations\Courier\Booking\ParcelBookingFailed;
use App\Integrations\Courier\CourierManager;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Settings → Couriers: Banij's account with each courier it books parcels
 * with, and the default one every "Book courier" uses.
 *
 * No saved key is ever sent to the page: only whether each is saved. Store
 * numbers and login names, which are not secret, are shown.
 */
class CourierSettingsController extends Controller
{
    public function __construct(
        protected CourierAccounts $accounts,
        protected CourierManager $couriers,
        protected SettingsRepository $settings,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeManage($request);

        return Inertia::render('admin/courier/index', [
            'default' => $this->accounts->defaultCourier()->value,
            'steadfast' => [
                ...SteadfastSettingsController::details($this->settings),
                'webhook_seen_at' => $this->accounts->webhookSeenAt(CourierProviderCode::Steadfast),
            ],
            'couriers' => array_map(fn (CourierProviderCode $code) => [
                'code' => $code->value,
                'name' => $code->label(),
                'logo' => $code->logoPath(),
                'enabled' => $this->couriers->isEnabled($code),
                'configured' => $this->accounts->isConfigured($code),
                'ready' => $this->accounts->isReady($code),
                'missing' => $this->accounts->missing($code),
                'sandbox' => $code === CourierProviderCode::Steadfast ? false : $this->accounts->sandbox($code->value),
                'last_test_at' => $code === CourierProviderCode::Steadfast ? null : $this->settings->get(CourierAccounts::key($code->value, 'last_test_at')),
                'last_test_ok' => $code !== CourierProviderCode::Steadfast && (bool) $this->settings->get(CourierAccounts::key($code->value, 'last_test_ok'), false),
                // Where the courier sends status updates, and whether its secret is made.
                'callback' => $code === CourierProviderCode::Steadfast ? null : [
                    'url' => route('webhooks.courier', $code->value),
                    'has_secret' => $this->accounts->webhookSecret($code) !== null,
                    'last_seen_at' => $this->accounts->webhookSeenAt($code),
                ],
                'fields' => array_map(fn (string $field) => [
                    'name' => $field,
                    'saved' => $this->accounts->value($code->value, $field) !== null,
                    'value' => in_array($field, CourierAccounts::PLAIN, true) ? $this->accounts->value($code->value, $field) : null,
                    'secret' => ! in_array($field, CourierAccounts::PLAIN, true),
                    'optional' => in_array($field, CourierAccounts::OPTIONAL, true),
                ], CourierAccounts::FIELDS[$code->value] ?? []),
            ], CourierAccounts::bookable()),
        ]);
    }

    public function update(Request $request, string $courier, ConfigureCourierAccount $configure): RedirectResponse
    {
        $actor = $this->authorizeManage($request);
        $code = $this->courier($courier);
        $fields = CourierAccounts::FIELDS[$code->value] ?? abort(404);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'sandbox' => ['required', 'boolean'],
            ...array_fill_keys($fields, ['nullable', 'string', 'max:2000']),
            ...array_fill_keys(array_intersect($fields, ['store_id', 'pickup_store_id']), ['nullable', 'string', 'max:40', 'regex:/^[0-9A-Za-z_-]+$/']),
        ]);

        try {
            $configure->handle($actor, $code, (bool) $validated['enabled'], (bool) $validated['sandbox'], $validated);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['enabled' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('courier.accounts.saved', ['courier' => $code->label()])]);

        return back();
    }

    public function makeDefault(Request $request, ConfigureCourierAccount $configure): RedirectResponse
    {
        $actor = $this->authorizeManage($request);

        $validated = $request->validate([
            'courier' => ['required', Rule::in(array_map(fn (CourierProviderCode $code) => $code->value, CourierAccounts::bookable()))],
        ]);

        $code = CourierProviderCode::from((string) $validated['courier']);

        try {
            $configure->makeDefault($actor, $code);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['courier' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('courier.accounts.default_saved', ['courier' => $code->label()])]);

        return back();
    }

    /** Signs in with the saved keys and reads something small. */
    public function test(Request $request, string $courier, ParcelBookers $bookers): RedirectResponse
    {
        $this->authorizeManage($request);
        $code = $this->courier($courier);

        abort_unless($bookers->has($code), 404);

        try {
            $bookers->for($code)->test();
            $this->rememberTest($code, true);
            Inertia::flash('toast', ['type' => 'success', 'message' => __('courier.accounts.test_ok', ['courier' => $code->label()])]);
        } catch (ParcelBookingFailed $failed) {
            $this->rememberTest($code, false);
            Inertia::flash('toast', ['type' => 'error', 'message' => __('courier.accounts.test_failed', ['courier' => $code->label(), 'reason' => $failed->label()])]);
        }

        return back();
    }

    /**
     * The one answer that carries the new secret: JSON, never stored by the
     * browser, never a flash or a log. Also the link with the secret in it,
     * for RedX, which can only send it that way.
     */
    public function rotateWebhookSecret(Request $request, string $courier, RotateCourierWebhookSecret $rotate): JsonResponse
    {
        $actor = $this->authorizeManage($request);
        $code = $this->courier($courier);
        $secret = $rotate->handle($actor, $code);

        return new JsonResponse([
            'token' => $secret,
            'url' => route('webhooks.courier', ['courier' => $code->value, 'token' => $secret]),
        ], 200, ['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache']);
    }

    /** When the keys were last tried, and whether they worked: shown on the page. */
    protected function rememberTest(CourierProviderCode $code, bool $ok): void
    {
        $at = CourierAccounts::key($code->value, 'last_test_at');
        $worked = CourierAccounts::key($code->value, 'last_test_ok');

        $this->settings->define($at, 'courier', SettingType::String, label: $code->label().' last test');
        $this->settings->define($worked, 'courier', SettingType::Boolean, default: false, label: $code->label().' last test worked');
        $this->settings->set($at, now()->toIso8601String());
        $this->settings->set($worked, $ok);
    }

    protected function courier(string $courier): CourierProviderCode
    {
        $code = CourierProviderCode::tryFrom($courier);

        abort_unless($code !== null && isset(CourierAccounts::FIELDS[$code->value]), 404);

        return $code;
    }

    protected function authorizeManage(Request $request): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User && CourierSettingsPolicy::canManage($actor), 403);

        return $actor;
    }
}
