<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Restriction\Models\RestrictedCustomer;
use App\Domain\Restriction\Queries\RestrictionPanel;
use App\Domain\Risk\Actions\AssessOrderRisk;
use App\Domain\Risk\Actions\CheckCustomerWithCouriers;
use App\Domain\Risk\Actions\HoldOrderForReview;
use App\Domain\Risk\Actions\ManageRiskLists;
use App\Domain\Risk\Actions\ReviewHeldOrder;
use App\Domain\Risk\Enums\RiskListEffect;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\OrderHolds;
use App\Domain\Risk\Policies\FraudProtectionPolicy;
use App\Domain\Risk\Queries\CustomerHistory;
use App\Domain\Risk\Queries\RiskLists;
use App\Domain\Risk\RiskFingerprint;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * "Check customer history" on a customer's order, for staff (D47).
 *
 * Reading it is reading the order (`order.view`). Blocking a customer and
 * deciding about a held order is `fraud_protection.edit`.
 */
class CustomerHistoryController extends Controller
{
    public function __construct(
        protected CustomerHistory $history,
        protected OrderHolds $holds,
        protected ManageRiskLists $manage,
        protected RiskLists $lists,
        protected RiskFingerprint $fingerprint,
        protected AssessOrderRisk $assess,
        protected RestrictionPanel $panel,
    ) {}

    public function show(Request $request, string $order): JsonResponse
    {
        return $this->answer($request, $this->order($request, $order));
    }

    public function check(Request $request, string $order, CheckCustomerWithCouriers $check): JsonResponse
    {
        $record = $this->order($request, $order);
        $problems = $check->handle($record, $this->actor($request));

        return $this->answer($request, $record->refresh(), $problems);
    }

    /** Block, trust, or take off the list: the number, or where the order came from. */
    public function list(Request $request, string $order): JsonResponse
    {
        $record = $this->order($request, $order);
        $actor = $this->reviewer($request);
        $validated = $request->validate([
            'kind' => ['required', Rule::enum(RiskListKind::class)],
            'effect' => ['required', Rule::in(['block', 'allow', 'none'])],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $kind = RiskListKind::from($validated['kind']);
        $effect = RiskListEffect::tryFrom($validated['effect']);
        $assessment = $record->riskAssessment;

        if ($kind === RiskListKind::Mobile) {
            $mobile = $this->history->mobileOf($record) ?? throw ValidationException::withMessages(['kind' => __('fraud.lists.bad_mobile')]);

            if ($effect !== null) {
                $this->manage->add($kind, $effect, $mobile, $actor, reason: $validated['reason'] ?? null);
            } elseif (($entry = $this->lists->mobileEntry(null, $this->fingerprint->of($kind, $mobile))) !== null) {
                $this->manage->remove($entry, $actor);
            }
        } else {
            [$hash, $label] = $kind === RiskListKind::Ip
                ? [$assessment?->ip_hash, $assessment?->ip_masked]
                : [$assessment?->device_hash, RiskFingerprint::deviceCode($assessment?->device_hash)];

            if ($hash === null || $effect === null) {
                throw ValidationException::withMessages(['kind' => __('fraud.lists.not_known')]);
            }

            $this->manage->addHash($kind, $effect, $hash, (string) $label, $actor, $validated['reason'] ?? null);
        }

        $this->assess->again($record);

        return $this->answer($request, $record->refresh());
    }

    public function hold(Request $request, string $order, HoldOrderForReview $hold): JsonResponse
    {
        $record = $this->order($request, $order);
        $actor = $this->reviewer($request);
        $validated = $request->validate(['note' => ['required', 'string', 'max:500']]);

        return $this->act($request, $record, fn () => $hold->byStaff($record, $actor, $validated['note']));
    }

    public function release(Request $request, string $order, ReviewHeldOrder $review): JsonResponse
    {
        $record = $this->order($request, $order);
        $actor = $this->reviewer($request);
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->act($request, $record, fn () => $review->release($record, $actor, $validated['note'] ?? null));
    }

    public function reject(Request $request, string $order, ReviewHeldOrder $review): JsonResponse
    {
        $record = $this->order($request, $order);
        $actor = $this->reviewer($request);
        $validated = $request->validate(['note' => ['required', 'string', 'max:500']]);

        return $this->act($request, $record, fn () => $review->reject($record, $actor, $validated['note']));
    }

    /**
     * @param  callable(): mixed  $action
     */
    protected function act(Request $request, Order $order, callable $action): JsonResponse
    {
        try {
            $action();
        } catch (StoreOrderRefused $refused) {
            throw ValidationException::withMessages(['note' => $refused->getMessage()]);
        }

        return $this->answer($request, $order->refresh());
    }

    /**
     * @param  array<string, string>|null  $problems  null: asked too often
     */
    protected function answer(Request $request, Order $order, ?array $problems = []): JsonResponse
    {
        $order->unsetRelation('riskAssessment');
        $reviews = FraudProtectionPolicy::canReview($this->actor($request));
        $held = $this->holds->isHeld($order);
        $id = $order->public_id;

        $restricts = FraudProtectionPolicy::canRestrictCustomers($this->actor($request));
        $mobile = $this->history->mobileOf($order);
        $customer = $mobile === null ? null : (RestrictedCustomer::findByMobile($mobile) ?? new RestrictedCustomer);

        return new JsonResponse([
            ...$this->history->for($order),
            // Staff only: the restrictions panel for this number, reasons and all (D137).
            'restriction_panel' => $customer === null ? null : $this->panel->for($customer),
            'problems' => $problems ?? [__('fraud.courier.too_often')],
            'urls' => [
                'check' => route('admin.orders.customer-history.check', $id),
                'list' => $reviews ? route('admin.orders.customer-history.list', $id) : null,
                'hold' => $reviews && in_array($order->status, OrderHolds::HOLDABLE, true) ? route('admin.orders.customer-history.hold', $id) : null,
                'release' => $reviews && $held ? route('admin.orders.customer-history.release', $id) : null,
                'reject' => $reviews && $held ? route('admin.orders.customer-history.reject', $id) : null,
                'restrictions' => $restricts && $customer !== null ? [
                    'store' => route('admin.orders.customer-restrictions.store', $id),
                    // The restriction's own id goes where the placeholder is.
                    'update' => route('admin.orders.customer-restrictions.update', [$id, '__restriction__']),
                    'remove' => route('admin.orders.customer-restrictions.remove', $id),
                ] : null,
            ],
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    protected function order(Request $request, string $publicId): Order
    {
        /** @var Order $order */
        $order = Order::query()
            ->where('public_id', $publicId)
            ->where('source', OrderSource::Website->value)
            ->firstOrFail();

        Gate::forUser($this->actor($request))->authorize('viewAny', Order::class);

        return $order;
    }

    protected function reviewer(Request $request): User
    {
        $actor = $this->actor($request);

        abort_unless(FraudProtectionPolicy::canReview($actor), 403);

        return $actor;
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }
}
