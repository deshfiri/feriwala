<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Order\Queries\OrderCustomerDetails;
use App\Domain\Risk\Actions\ConfigureCourierHistory;
use App\Domain\Risk\Actions\ConfigureFraudProtection;
use App\Domain\Risk\Actions\ManageRiskLists;
use App\Domain\Risk\Courier\CourierHistory;
use App\Domain\Risk\Courier\CourierHistorySettings;
use App\Domain\Risk\Courier\CourierHistoryUnavailable;
use App\Domain\Risk\Enums\RiskHoldState;
use App\Domain\Risk\Enums\RiskLevel;
use App\Domain\Risk\Enums\RiskListEffect;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\Enums\RiskRule;
use App\Domain\Risk\Models\OrderRiskAssessment;
use App\Domain\Risk\Models\RiskListEntry;
use App\Domain\Risk\Policies\FraudProtectionPolicy;
use App\Domain\Risk\RiskFingerprint;
use App\Domain\Risk\RiskSettings;
use App\Domain\Website\Actions\SetWebsiteSmsVerification;
use App\Domain\Website\CheckoutVerification;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Models\Website;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Localization\MobileNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Admin → Fraud protection (D47): the risky orders, the blacklist and
 * whitelist, the checks and their limits, the courier services asked about
 * customers, and which websites ask for an SMS code.
 */
class FraudProtectionController extends Controller
{
    public const TABS = ['orders', 'lists', 'rules', 'couriers', 'websites'];

    public const ORDER_VIEWS = ['held', 'risky', 'all'];

    public const PER_PAGE = 25;

    public function __construct(
        protected RiskSettings $settings,
        protected CourierHistory $couriers,
        protected CourierHistorySettings $courierSettings,
        protected CheckoutVerification $verification,
        protected RiskFingerprint $fingerprint,
        protected MobileNumber $mobiles,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);

        abort_unless(FraudProtectionPolicy::canView($actor), 403);

        $tab = in_array($request->query('tab'), self::TABS, true) ? (string) $request->query('tab') : 'orders';
        $view = in_array($request->query('view'), self::ORDER_VIEWS, true) ? (string) $request->query('view') : 'held';
        $search = mb_substr(trim($request->string('search')->toString()), 0, 120);
        $canManageSettings = FraudProtectionPolicy::canManageSettings($actor);

        return Inertia::render('admin/fraud-protection/index', [
            'tab' => $tab,
            'view' => $view,
            'search' => $search === '' ? null : $search,
            'enabled' => $this->settings->enabled(),
            'held_count' => OrderRiskAssessment::query()->where('hold_state', RiskHoldState::Held)->count(),
            'orders' => $tab === 'orders' ? $this->orders($view) : null,
            'entries' => $tab === 'lists' ? $this->entries($search) : null,
            'settings' => $tab === 'rules' ? $this->settings->values() : null,
            'rules' => $tab === 'rules' ? $this->rules() : null,
            'couriers' => $tab === 'couriers' ? $this->services() : null,
            'websites' => $tab === 'websites' ? $this->websites($search) : null,
            'verification' => [
                'required_everywhere' => $this->verification->requiredByPlatform(),
                'off_everywhere' => $this->verification->disabledByPlatform(),
            ],
            'can' => [
                'review' => FraudProtectionPolicy::canReview($actor),
                'manage_settings' => $canManageSettings,
                'manage_couriers' => FraudProtectionPolicy::canManageCouriers($actor),
            ],
        ]);
    }

    public function update(Request $request, ConfigureFraudProtection $configure): RedirectResponse
    {
        $actor = $this->allowed($request, FraudProtectionPolicy::canManageSettings(...));
        $validated = $request->validate([
            ...array_fill_keys(RiskSettings::SWITCHES, ['sometimes', 'boolean']),
            'blocked_action' => ['sometimes', Rule::in(['refuse', 'hold'])],
            'medium_at' => ['sometimes', 'integer', 'min:1', 'max:99', 'lt:high_at'],
            'high_at' => ['required_with:medium_at', 'integer', 'min:2', 'max:100'],
            'courier_cache_hours' => ['sometimes', 'integer', 'min:1', 'max:168'],
            'retention_days' => ['sometimes', 'integer', 'min:7', 'max:365'],
        ]);

        $values = [];

        foreach ($validated as $name => $value) {
            $values[$name] = match (true) {
                in_array($name, RiskSettings::SWITCHES, true) => (bool) $value,
                $name === 'blocked_action' => (string) $value,
                default => (int) $value,
            };
        }

        $configure->handle($actor, $values);

        return $this->saved(__('fraud.saved'));
    }

    public function updateRules(Request $request, ConfigureFraudProtection $configure): RedirectResponse
    {
        $actor = $this->allowed($request, FraudProtectionPolicy::canManageSettings(...));
        $kind = $request->validate(['kind' => ['required', Rule::in([RiskRule::REFUSE, RiskRule::ADD, RiskRule::REDUCE])]])['kind'];
        $checks = [];

        foreach (RiskRule::cases() as $rule) {
            if ($rule->kind() !== $kind) {
                continue;
            }

            $at = 'rules.'.$rule->value;
            $checks[$at.'.enabled'] = ['required', 'boolean'];

            foreach (array_keys($rule->defaults()) as $figure) {
                $checks[$at.'.'.$figure] = ['required', 'integer', 'min:1', 'max:'.match ($figure) {
                    'limit' => $rule->maxLimit(),
                    'window' => $rule->windowUnit() === 'minutes' ? 1440 : 2160,
                    default => 100,
                }];
            }
        }

        /** @var array{rules: array<string, array{enabled: bool, limit?: int|null, window?: int|null, points?: int|null}>} $validated */
        $validated = $request->validate($checks);
        $configure->handle($actor, [], $validated['rules']);

        return $this->saved(__('fraud.saved'));
    }

    public function updateCourier(Request $request, string $provider, ConfigureCourierHistory $configure): RedirectResponse
    {
        $actor = $this->allowed($request, FraudProtectionPolicy::canManageCouriers(...));

        abort_unless(isset(CourierHistorySettings::SECRETS[$provider]), 404);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            ...array_fill_keys(CourierHistorySettings::SECRETS[$provider], ['nullable', 'string', 'max:1000']),
        ]);

        try {
            $configure->handle($actor, $provider, (bool) $validated['enabled'], $validated);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['enabled' => $refused->getMessage()]);
        }

        return $this->saved(__('fraud.saved'));
    }

    /** Ask the service about one number, to see that its details work. */
    public function testCourier(Request $request, string $provider): RedirectResponse
    {
        $this->allowed($request, FraudProtectionPolicy::canManageCouriers(...));

        $service = $this->couriers->providers()[$provider] ?? abort(404);
        $validated = $request->validate(['mobile' => ['required', 'string', 'max:32']]);
        $local = CourierHistory::localNumber($this->mobiles->normalise($validated['mobile']) ?? '');

        if ($local === null) {
            throw ValidationException::withMessages(['mobile' => __('fraud.lists.bad_mobile')]);
        }

        try {
            $service->lookup($local);
            Inertia::flash('toast', ['type' => 'success', 'message' => __('fraud.courier.test_ok')]);
        } catch (CourierHistoryUnavailable $unavailable) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $unavailable->label()]);
        }

        return back();
    }

    public function storeEntry(Request $request, ManageRiskLists $manage): RedirectResponse
    {
        $actor = $this->allowed($request, FraudProtectionPolicy::canReview(...));
        $validated = $request->validate([
            'kind' => ['required', Rule::in([RiskListKind::Mobile->value, RiskListKind::Ip->value])],
            'effect' => ['required', Rule::enum(RiskListEffect::class)],
            'value' => ['required', 'string', 'max:64'],
            'reason' => ['nullable', 'string', 'max:255'],
            'days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        try {
            $manage->add(
                RiskListKind::from($validated['kind']),
                RiskListEffect::from($validated['effect']),
                $validated['value'],
                $actor,
                reason: $validated['reason'] ?? null,
                expiresAt: isset($validated['days']) ? CarbonImmutable::now()->addDays((int) $validated['days']) : null,
            );
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['value' => $refused->getMessage()]);
        }

        return $this->saved(__('fraud.lists.added'));
    }

    public function destroyEntry(Request $request, string $entry, ManageRiskLists $manage): RedirectResponse
    {
        $actor = $this->allowed($request, FraudProtectionPolicy::canReview(...));

        /** @var RiskListEntry $found */
        $found = RiskListEntry::query()->where('public_id', $entry)->firstOrFail();
        $manage->remove($found, $actor);

        return $this->saved(__('fraud.lists.removed'));
    }

    /** Whether one website asks its customers for the SMS code. */
    public function updateWebsite(Request $request, string $website, SetWebsiteSmsVerification $set): RedirectResponse
    {
        $actor = $this->allowed($request, FraudProtectionPolicy::canManageSettings(...));
        $validated = $request->validate(['enabled' => ['required', 'boolean']]);

        /** @var Website $found */
        $found = Website::query()->where('public_id', $website)->firstOrFail();

        try {
            $set->handle($found, $actor, (bool) $validated['enabled']);
        } catch (WebsiteRefused $refused) {
            throw ValidationException::withMessages(['enabled' => $refused->getMessage()]);
        }

        return $this->saved(__('fraud.saved'));
    }

    /**
     * @return array<string, mixed> one page
     */
    protected function orders(string $view): array
    {
        return OrderRiskAssessment::query()
            ->with(['order', 'website:id,name', 'businessAccount:id,name', 'reviewer:id,name'])
            ->when($view === 'held', fn (Builder $query) => $query->where('hold_state', RiskHoldState::Held))
            ->when($view === 'risky', fn (Builder $query) => $query->whereIn('level', [RiskLevel::Medium, RiskLevel::High]))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(function (OrderRiskAssessment $assessment): array {
                $order = $assessment->order;
                $customer = OrderCustomerDetails::of($order);

                return [
                    'id' => $order->public_id,
                    'reference' => $order->reference,
                    'customer' => $customer['name'],
                    'phone' => $customer['phone'],
                    'shop' => $assessment->website?->name,
                    'partner' => $assessment->businessAccount->name,
                    'total' => $order->total->jsonSerialize(),
                    'placed_at' => $order->placed_at->toIso8601String(),
                    'status_label' => $order->status->label(),
                    'status_tone' => $order->status->tone(),
                    'score' => $assessment->score,
                    'level_label' => $assessment->level->label(),
                    'tone' => $assessment->level->tone(),
                    'held' => $assessment->isHeld(),
                    'reasons' => array_values(array_map(
                        fn (array $signal) => RiskRule::tryFrom($signal['rule'])?->label() ?? __('fraud.signals.blocked'),
                        array_filter($assessment->signals, fn (array $signal) => $signal['points'] > 0),
                    )),
                    'reviewed' => $assessment->reviewed_at === null ? null : [
                        'label' => __('fraud.hold.'.$assessment->hold_state->value),
                        'by' => $assessment->reviewer?->name,
                    ],
                ];
            })
            ->toArray();
    }

    /**
     * @return array<string, mixed> one page
     */
    protected function entries(string $search): array
    {
        $hash = $search === '' ? null : $this->fingerprint->of(RiskListKind::Mobile, $this->mobiles->normalise($search));
        $ipHash = $search === '' ? null : $this->fingerprint->of(RiskListKind::Ip, $search);

        return RiskListEntry::query()
            ->with(['businessAccount:id,name', 'creator:id,name'])
            // What is listed is not readable in the database, so a whole number
            // or address is looked up by its hash.
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->whereIn('value_hash', array_values(array_filter([$hash, $ipHash])))
                ->orWhere('reason', 'ilike', "%{$search}%")))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (RiskListEntry $entry) => [
                'id' => $entry->public_id,
                'kind' => $entry->kind->value,
                'kind_label' => $entry->kind->label(),
                'effect' => $entry->effect->value,
                'label' => $entry->label,
                'partner' => $entry->businessAccount?->name,
                'reason' => $entry->reason,
                'by' => $entry->creator?->name,
                'added_at' => $entry->created_at->toIso8601String(),
                'expires_at' => $entry->expires_at?->toIso8601String(),
                'expired' => $entry->expires_at?->isPast() ?? false,
            ])
            ->toArray();
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function rules(): array
    {
        return array_map(function (RiskRule $rule): array {
            $figures = $this->settings->rule($rule);

            return [
                'code' => $rule->value,
                'kind' => $rule->kind(),
                'enabled' => $figures['enabled'],
                'limit' => $rule->limitUnit() === null ? null : $figures['limit'],
                'limit_unit' => $rule->limitUnit(),
                'max_limit' => $rule->maxLimit(),
                'window' => $rule->windowUnit() === null ? null : $figures['window'],
                'window_unit' => $rule->windowUnit(),
                'points' => isset($rule->defaults()['points']) ? $figures['points'] : null,
            ];
        }, RiskRule::cases());
    }

    /**
     * Whether each saved detail is there, never what it is.
     *
     * @return list<array<string, mixed>>
     */
    protected function services(): array
    {
        $services = [];

        foreach ($this->couriers->providers() as $code => $provider) {
            $services[] = [
                'code' => $code,
                'enabled' => $this->courierSettings->enabled($code),
                'configured' => $provider->isConfigured(),
                'fields' => array_map(fn (string $field) => [
                    'name' => $field,
                    'saved' => $this->courierSettings->secret($code, $field) !== null,
                ], CourierHistorySettings::SECRETS[$code]),
            ];
        }

        return $services;
    }

    /**
     * @return array<string, mixed> one page
     */
    protected function websites(string $search): array
    {
        return Website::query()
            ->with('businessAccount:id,name')
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('name', 'ilike', "%{$search}%")
                ->orWhere('subdomain', 'ilike', "%{$search}%")))
            ->orderBy('name')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (Website $website) => [
                'id' => $website->public_id,
                'name' => $website->name,
                'partner' => $website->businessAccount->name,
                'asks_code' => $this->verification->requiredFor($website),
                'chosen' => (bool) $website->sms_verification_enabled,
                'locked' => $this->verification->lockedFor($website) || $website->status->isTerminal(),
            ])
            ->toArray();
    }

    protected function saved(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /**
     * @param  callable(User): bool  $may
     */
    protected function allowed(Request $request, callable $may): User
    {
        $actor = $this->actor($request);

        abort_unless($may($actor), 403);

        return $actor;
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }
}
