<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Enums\AccountPermission;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\ExternalStore\Models\ExternalOrder;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Risk\Actions\AssessOrderRisk;
use App\Domain\Risk\Actions\CheckCustomerWithCouriers;
use App\Domain\Risk\Actions\ManageRiskLists;
use App\Domain\Risk\Actions\ReviewHeldOrder;
use App\Domain\Risk\Enums\RiskListEffect;
use App\Domain\Risk\Enums\RiskListKind;
use App\Domain\Risk\OrderHolds;
use App\Domain\Risk\Queries\CustomerHistory;
use App\Domain\Risk\Queries\RiskLists;
use App\Domain\Risk\RiskFingerprint;
use App\Domain\Risk\RiskSettings;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * "Check customer history" on a Partner's own order (D47), whether one of their
 * shops on Banij took it or a connected store did.
 *
 * Self-scoped: the order is looked for among this account's orders only, and
 * everything shown starts from the account too. Reading needs `order:view` in
 * it; blocking a customer or deciding about a held order needs to run the shop.
 * Staff switch each part on or off for every Partner.
 */
class CustomerHistoryController extends Controller
{
    use ResolvesBusinessAccount;

    public function __construct(
        protected CustomerHistory $history,
        protected RiskSettings $settings,
        protected OrderHolds $holds,
        protected ManageRiskLists $manage,
        protected RiskLists $lists,
        protected RiskFingerprint $fingerprint,
        protected AssessOrderRisk $assess,
    ) {}

    public function show(Request $request, string $kind, string $order): JsonResponse
    {
        return $this->answer($request, $this->order($request, $kind, $order));
    }

    public function check(Request $request, string $kind, string $order, CheckCustomerWithCouriers $check): JsonResponse
    {
        $record = $this->order($request, $kind, $order);

        abort_unless($this->settings->on('partner_courier'), 403);

        $problems = $check->handle($record, $this->person($request), $this->businessAccountFor($request));

        return $this->answer($request, $record->refresh(), $problems);
    }

    /** Block or trust this customer in this business's own shops. */
    public function list(Request $request, string $kind, string $order): JsonResponse
    {
        $record = $this->order($request, $kind, $order);

        abort_unless($this->mayList($request, $record), 403);

        $validated = $request->validate([
            'effect' => ['required', Rule::in(['block', 'allow', 'none'])],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $account = $this->businessAccountFor($request);
        $mobile = $this->history->mobileOf($record) ?? throw ValidationException::withMessages(['effect' => __('fraud.lists.bad_mobile')]);
        $effect = RiskListEffect::tryFrom($validated['effect']);

        if ($effect !== null) {
            $this->manage->add(RiskListKind::Mobile, $effect, $mobile, $this->person($request), $account, $validated['reason'] ?? null);
        } elseif (($entry = $this->lists->mobileEntry($account->id, $this->fingerprint->of(RiskListKind::Mobile, $mobile))) !== null) {
            $this->manage->remove($entry, $this->person($request));
        }

        if ($record instanceof Order) {
            $this->assess->again($record);
        }

        return $this->answer($request, $record->refresh());
    }

    public function release(Request $request, string $kind, string $order, ReviewHeldOrder $review): JsonResponse
    {
        $record = $this->reviewable($request, $kind, $order);
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->act($request, $record, fn () => $review->release($record, $this->person($request), $validated['note'] ?? null, asPartner: true));
    }

    public function reject(Request $request, string $kind, string $order, ReviewHeldOrder $review): JsonResponse
    {
        $record = $this->reviewable($request, $kind, $order);
        $validated = $request->validate(['note' => ['required', 'string', 'max:500']]);

        return $this->act($request, $record, fn () => $review->reject($record, $this->person($request), $validated['note'], asPartner: true));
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
    protected function answer(Request $request, Order|ExternalOrder $order, ?array $problems = []): JsonResponse
    {
        $order->unsetRelation('riskAssessment');
        $at = [$order instanceof Order ? 'website' : 'external', $order->public_id];
        $reviews = $order instanceof Order && $this->mayReview($request, $order);

        return new JsonResponse([
            ...$this->history->for($order, $this->businessAccountFor($request)),
            'problems' => $problems ?? [__('fraud.courier.too_often')],
            'urls' => [
                'check' => $this->settings->on('partner_courier') ? route('orders.customer-history.check', $at) : null,
                'list' => $this->mayList($request, $order) ? route('orders.customer-history.list', $at) : null,
                'hold' => null,
                'release' => $reviews ? route('orders.customer-history.release', $at) : null,
                'reject' => $reviews ? route('orders.customer-history.reject', $at) : null,
            ],
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    protected function order(Request $request, string $kind, string $publicId): Order|ExternalOrder
    {
        $account = $this->businessAccountFor($request);

        abort_unless($this->person($request)->accountRole()?->hasPermission(AccountPermission::ViewOrders) ?? false, 403);
        abort_unless($this->settings->on('partner_history'), 404);

        return $kind === 'external'
            ? $this->external($account, $publicId)
            : $this->website($account, $publicId);
    }

    protected function website(BusinessAccount $account, string $publicId): Order
    {
        /** @var Order $order */
        $order = Order::query()
            ->where('business_account_id', $account->id)
            ->where('source', OrderSource::Website->value)
            ->where('public_id', $publicId)
            ->firstOrFail();

        return $order;
    }

    protected function external(BusinessAccount $account, string $publicId): ExternalOrder
    {
        /** @var ExternalOrder $order */
        $order = ExternalOrder::query()
            ->where('business_account_id', $account->id)
            ->where('public_id', $publicId)
            ->with('externalCustomer')
            ->firstOrFail();

        return $order;
    }

    protected function reviewable(Request $request, string $kind, string $publicId): Order
    {
        $order = $this->order($request, $kind, $publicId);

        abort_unless($order instanceof Order && $this->mayReview($request, $order), 403);

        return $order;
    }

    protected function mayReview(Request $request, Order $order): bool
    {
        return $this->settings->on('partner_review')
            && $this->holds->isHeld($order)
            && $this->runsShop($request, $order);
    }

    protected function mayList(Request $request, Order|ExternalOrder $order): bool
    {
        return $this->settings->on('partner_lists')
            && $this->history->mobileOf($order) !== null
            && ($order instanceof Order
                ? $this->runsShop($request, $order)
                : ($this->person($request)->accountRole()?->hasPermission(AccountPermission::ManageStores) ?? false));
    }

    protected function runsShop(Request $request, Order $order): bool
    {
        return $order->website !== null && Gate::forUser($this->person($request))->allows('manage', $order->website);
    }

    protected function person(Request $request): User
    {
        $person = $request->user();

        abort_if(! $person instanceof User, 403);

        return $person;
    }
}
