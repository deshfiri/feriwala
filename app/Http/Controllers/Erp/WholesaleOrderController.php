<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Enums\AccountPermission;
use App\Domain\Billing\Actions\CollectPayerAddress;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Catalog\Enums\SalesChannel;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\Courier\Queries\StoreOrderCourierPanel;
use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\CancelUnpaidOrder;
use App\Domain\Order\Actions\ChangeOrderPaymentMethod;
use App\Domain\Order\Actions\CloseWholesaleChange;
use App\Domain\Order\Actions\FinishWholesaleChange;
use App\Domain\Order\Actions\InitiateOrderPayment;
use App\Domain\Order\Actions\OpenWholesaleChange;
use App\Domain\Order\Actions\PayOrderFromWallet;
use App\Domain\Order\Actions\PlacePartnerStockDelivery;
use App\Domain\Order\Actions\PlaceWholesaleOrder;
use App\Domain\Order\Actions\ReviseOrderDetails;
use App\Domain\Order\Data\OrderDetailsRevision;
use App\Domain\Order\Enums\IntendedResaleChannel;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\UnpaidOrderCancellation;
use App\Domain\Order\Enums\WholesaleChangeMethod;
use App\Domain\Order\Exceptions\OrderRefused;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\WholesaleChangeRequest;
use App\Domain\Order\Queries\PartnerOrderEditor;
use App\Domain\Order\Queries\StoreOrderTimeline;
use App\Domain\Order\Queries\WholesaleChangePanel;
use App\Domain\Order\Queries\WholesaleOrderTracking;
use App\Domain\Order\Queries\WholesaleProductOptions;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wholesale\Actions\ConfirmCheckout;
use App\Domain\Wholesale\Exceptions\CheckoutRefused;
use App\Domain\Wholesale\Queries\PaymentMethodChoices;
use App\Http\Controllers\Concerns\ReadsOrderAmendment;
use App\Http\Controllers\Concerns\RevisesOrderDetailsForAccount;
use App\Http\Controllers\Controller;
use App\Integrations\Payment\Exceptions\GatewayUnavailable;
use App\Integrations\Payment\GatewayNavigation;
use App\Models\User;
use App\Support\Concurrency\Exceptions\LockTimeout;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Rules\DecimalAmountRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * An account's own wholesale orders (§10.2, §14, P4-9–P4-12).
 *
 * **Self-scoped through the signed-in person's own account** (§31.3). There is no
 * account in any URL; an order is found among this account's wholesale orders or
 * not at all, so a reference belonging to anybody else is a 404 rather than a
 * refusal that confirms it exists.
 *
 * Placing an order reads only the fingerprint of the confirmed summary, a note
 * and a resale channel. Every figure is priced again on the server.
 *
 * Orders stay readable after the package stops including wholesale: an order
 * somebody paid for is theirs to follow whatever they buy next.
 */
class WholesaleOrderController extends Controller
{
    use ReadsOrderAmendment;
    use ResolvesBusinessAccount;
    use RevisesOrderDetailsForAccount;

    public function __construct(
        protected WholesaleOrderTracking $tracking,
        protected ProductEligibility $eligibility,
        protected PaymentMethodChoices $paymentChoices,
    ) {}

    /**
     * The older list stays for a member without order access, who has no
     * Orders page; anyone with it is sent to the Orders page's own list (D68).
     */
    public function index(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if ($user instanceof User && ($user->accountRole()?->hasPermission(AccountPermission::ViewOrders) ?? false)) {
            return redirect()->route('orders.wholesale', $request->query());
        }

        $account = $this->businessAccountFor($request);
        $orders = $this->tracking->paginate($account);

        return Inertia::render('wholesale/orders/index', [
            'orders' => [
                'data' => $orders->getCollection()->map(fn (Order $order) => $this->tracking->summary($order))->all(),
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

    public function show(Request $request, string $order, StoreOrderTimeline $timeline, PartnerOrderEditor $editor, StoreOrderCourierPanel $courier, WholesaleChangePanel $changes): Response
    {
        $record = $this->orderFor($request, $order);

        return Inertia::render('wholesale/orders/show', [
            'order' => $this->tracking->detail($record),
            // The same step-by-step progress a storefront order's page shows.
            'timeline' => ['next_action' => null] + $timeline->forPartner($record),
            // Where its parcel is, once a courier has it: the same customer-safe card.
            'courier' => $courier->forPartner($record),
            // Correcting where it goes and the note until packing starts, as on a storefront order.
            'editor' => $editor->for($record, $this->mayRevise($request, $record), route('wholesale.orders.details', $record->public_id)),
            // A change waiting for money, worked out again as it stands now (D71).
            'change' => $this->mayRevise($request, $record) ? $changes->for($record, $this->person($request)) : null,
            // Every change made to it so far, in the buyer's own words: never a staff note.
            'changes' => $changes->history($record),
            // What the buyer can switch to while the order still waits for payment.
            'payment_methods' => $this->canPay($record) ? $this->methodsFor($record) : [],
            'can' => [
                'pay' => $this->canPay($record),
                'cancel' => $this->canCancel($request, $record),
                // A paid order cancelled before processing: refunded to the wallet.
                'cancel_refunds' => CancelPaidWholesaleOrder::cancellable($record) && $this->canCancel($request, $record),
            ],
        ]);
    }

    /**
     * Place the order for the confirmed checkout and send the person to pay (P4-9).
     */
    public function store(
        Request $request,
        PlaceWholesaleOrder $place,
        InitiateOrderPayment $initiate,
        PayOrderFromWallet $wallet,
        ConfirmCheckout $confirm,
    ): SymfonyResponse {
        $account = $this->businessAccountFor($request);

        abort_unless($this->eligibility->allowsChannel($account, SalesChannel::Wholesale), 403);

        $validated = $request->validate([
            'fingerprint' => ['required', 'string', 'size:64'],
            // Chosen on the checkout page itself: confirming the summary and placing the
            // order are one step there (amended 2026-12-13). Without it, the cart's
            // standing confirmation is used, as the mobile app sends it.
            'payment_method' => ['nullable', 'string', 'max:32'],
            // Part from the wallet, the rest through the payment method (D138), and
            // the wallet's part as it was shown: compared, never used.
            'pay_part_from_wallet' => ['sometimes', 'boolean'],
            'wallet_part' => ['nullable', 'string', 'max:32'],
            'customer_note' => ['nullable', 'string', 'max:1000'],
            'intended_resale_channel' => ['nullable', Rule::enum(IntendedResaleChannel::class)],
        ]);

        if (filled($validated['payment_method'] ?? null)) {
            try {
                // Confirming the same summary with the same method again changes
                // nothing, so a repeated click places one order.
                $confirm->handle(
                    $this->person($request),
                    $account,
                    (string) $validated['payment_method'],
                    $validated['fingerprint'],
                    (bool) ($validated['pay_part_from_wallet'] ?? false),
                    $validated['wallet_part'] ?? null,
                );
            } catch (CheckoutRefused $refused) {
                throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
            }
        }

        try {
            $order = $place->handle(
                $this->person($request),
                $account,
                $validated['fingerprint'],
                $validated['customer_note'] ?? null,
                isset($validated['intended_resale_channel']) ? IntendedResaleChannel::from($validated['intended_resale_channel']) : null,
                $validated['wallet_part'] ?? null,
            );
        } catch (OrderRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        if ($this->settlesWithoutGateway($order)) {
            return $this->payFromWallet($request, $order, $wallet);
        }

        return $this->sendToGateway($request, $order, $initiate);
    }

    /**
     * "Send my stock to me" (My Products release C2): what sending these units of
     * the Partner's own stock to one of their saved addresses would cost — the
     * delivery charge and its tax, as the order would be charged — with each way
     * to pay it, and what the wallet would have left. Nothing is held or paid here.
     */
    public function sendQuote(Request $request, PlacePartnerStockDelivery $place): JsonResponse
    {
        $account = $this->businessAccountFor($request);
        $validated = $this->validatedSend($request);

        try {
            $quote = $place->quote($account, $validated['lines'], $validated['address']);
        } catch (OrderRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        $total = $quote['total'];

        return new JsonResponse(['data' => [
            'delivery' => $quote['delivery']->jsonSerialize(),
            'tax' => $quote['tax']->jsonSerialize(),
            'total' => $total->jsonSerialize(),
            'payment_methods' => $this->paymentChoices->for($account, $total),
            // Null when the wallet does not cover it.
            'wallet_after' => WalletPaymentMethod::canCover($account, $total)
                ? WalletPaymentMethod::spendable($account, $total)?->minus($total)->jsonSerialize()
                : null,
        ]]);
    }

    /**
     * "Send my stock to me": hold the units, place the order for its delivery
     * charge, and pay it — from the wallet at once, or online at the gateway.
     */
    public function send(Request $request, PlacePartnerStockDelivery $place, InitiateOrderPayment $initiate, PayOrderFromWallet $wallet): SymfonyResponse
    {
        $account = $this->businessAccountFor($request);
        $validated = $this->validatedSend($request);
        $payment = $request->validate([
            'payment_method' => ['required', 'string', 'max:32'],
            'key' => ['required', 'uuid'],
        ]);

        try {
            $order = $place->handle(
                $this->person($request),
                $account,
                $validated['lines'],
                $validated['address'],
                (string) $payment['payment_method'],
                (string) $payment['key'],
            );
        } catch (OrderRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        } catch (LockTimeout) {
            throw ValidationException::withMessages(['lines' => __('orders.refused.busy')]);
        }

        if ($this->settlesWithoutGateway($order)) {
            return $this->payFromWallet($request, $order, $wallet);
        }

        return $this->sendToGateway($request, $order, $initiate);
    }

    /**
     * @return array{lines: list<array{product: string, variant: string|null, quantity: int}>, address: string}
     */
    protected function validatedSend(Request $request): array
    {
        $validated = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.product' => ['required', 'string', 'max:255'],
            'lines.*.variant' => ['nullable', 'string', 'max:64'],
            'lines.*.quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'address' => ['required', 'string', 'max:64'],
        ]);

        $lines = array_values(array_map(fn (array $line) => [
            'product' => (string) $line['product'],
            'variant' => isset($line['variant']) && $line['variant'] !== '' ? (string) $line['variant'] : null,
            'quantity' => (int) $line['quantity'],
        ], $validated['lines']));

        return [
            'lines' => $lines,
            'address' => (string) $validated['address'],
        ];
    }

    /**
     * Continue to payment for an order still waiting for it.
     */
    public function pay(
        Request $request,
        string $order,
        InitiateOrderPayment $initiate,
        ChangeOrderPaymentMethod $change,
        PayOrderFromWallet $wallet,
    ): SymfonyResponse {
        $account = $this->businessAccountFor($request);
        $record = $this->orderFor($request, $order);

        abort_unless($this->eligibility->allowsChannel($account, SalesChannel::Wholesale), 403);

        $validated = $request->validate([
            // Optional: a different gateway than the one the order started with.
            'payment_method' => ['nullable', 'string', 'max:32'],
        ]);

        if (filled($validated['payment_method'] ?? null)) {
            try {
                $change->handle($record, $validated['payment_method'], $request);
            } catch (OrderRefused $refused) {
                return $this->paymentRefused($refused);
            } catch (LockTimeout) {
                throw ValidationException::withMessages(['order' => __('orders.refused.busy')]);
            }

            $record = $record->refresh();
        }

        if ($this->settlesWithoutGateway($record)) {
            return $this->payFromWallet($request, $record, $wallet, refuseLoudly: true);
        }

        return $this->sendToGateway($request, $record, $initiate, refuseLoudly: true);
    }

    /**
     * Whether no gateway is involved: the order is paid from the wallet, or — for
     * an order placed under the earlier delivery-only rule — its payment is for
     * nothing at all (a Non-Conditional order with no delivery charge), which no
     * gateway can take and nothing needs to.
     *
     * An order paid in full (D34) never settles on a zero amount: a free delivery
     * charge is not a paid order, and a payment of nothing on one is refused
     * downstream rather than marked paid.
     */
    protected function settlesWithoutGateway(Order $order): bool
    {
        $payment = $order->payment;

        return $payment !== null
            && (WalletPaymentMethod::is($payment->gateway)
                || (! $order->usesFullPaymentModel() && ! $payment->amount->isPositive()));
    }

    /**
     * Pay the order out of the account's wallet and show it, paid.
     *
     * No gateway is involved, so nothing here leaves the site. An order that
     * could not be paid stays placed and payable while its window is open.
     */
    protected function payFromWallet(
        Request $request,
        Order $order,
        PayOrderFromWallet $wallet,
        bool $refuseLoudly = false,
    ): RedirectResponse {
        try {
            $wallet->handle($order, $this->person($request));

            Inertia::flash('toast', ['type' => 'success', 'message' => __('wallet.pay.paid')]);
        } catch (OrderRefused $refused) {
            if ($refuseLoudly || $refused->isPlatformFeeChanged()) {
                return $this->paymentRefused($refused);
            }

            Inertia::flash('toast', ['type' => 'error', 'message' => $refused->getMessage()]);
        } catch (LockTimeout) {
            throw ValidationException::withMessages(['order' => __('orders.refused.busy')]);
        }

        return to_route('wholesale.orders.show', $order->public_id);
    }

    /**
     * Say why the order cannot be paid, where the person pressed Pay. One whose Platform
     * fee has changed is closed by now with everything still in the cart (D140), so that
     * person is taken to the checkout instead, where the new total is.
     *
     * @throws ValidationException
     */
    protected function paymentRefused(OrderRefused $refused): RedirectResponse
    {
        if ($refused->isPlatformFeeChanged()) {
            return to_route('wholesale.checkout.show')->withErrors([$refused->field => $refused->getMessage()]);
        }

        throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
    }

    /**
     * Cancel an order nobody has paid for, giving its stock back.
     */
    public function cancel(Request $request, string $order, CancelUnpaidOrder $cancel, CancelPaidWholesaleOrder $cancelPaid): RedirectResponse
    {
        $record = $this->orderFor($request, $order);

        Gate::authorize('cancel', $record);

        // Paid and not yet processed: cancelled with a reason, the money back in the wallet (D34, amended 2026-12-13).
        if (CancelPaidWholesaleOrder::cancellable($record)) {
            $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

            try {
                $cancelPaid->handle($record, $this->person($request), $validated['reason']);
            } catch (OrderRefused $refused) {
                throw ValidationException::withMessages([$refused->field === 'order' ? 'reason' : $refused->field => $refused->getMessage()]);
            }

            Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.wholesale_cancel.done', ['amount' => $record->total->format()])]);

            return to_route('wholesale.orders.show', $record->public_id);
        }

        // Paid, and Banij has started on it: the business no longer cancels it here.
        if ($record->payment?->status->isSettled() === true) {
            throw ValidationException::withMessages(['reason' => __('orders.wholesale_cancel.too_late')]);
        }

        try {
            $cancel->handle($record, UnpaidOrderCancellation::ByAccount, $this->person($request));
        } catch (OrderRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        } catch (LockTimeout) {
            throw ValidationException::withMessages(['order' => __('orders.refused.busy')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.flash.cancelled')]);

        return to_route('wholesale.orders.show', $record->public_id);
    }

    /**
     * Open the gateway session, or say on the order why it could not be.
     *
     * The gateway is another site, so an Inertia visit is told to leave with a
     * full page load rather than following a redirect it cannot read.
     *
     * An order that was placed stays placed when the gateway cannot be reached:
     * its page offers to continue to payment while the window is open.
     */
    protected function sendToGateway(
        Request $request,
        Order $order,
        InitiateOrderPayment $initiate,
        bool $refuseLoudly = false,
    ): SymfonyResponse {
        try {
            return GatewayNavigation::to($initiate->handle($order, $request), (string) $order->payment?->gateway);
        } catch (OrderRefused $refused) {
            if ($refuseLoudly || $refused->isPlatformFeeChanged()) {
                return $this->paymentRefused($refused);
            }

            Inertia::flash('toast', ['type' => 'info', 'message' => $refused->getMessage()]);
        } catch (GatewayUnavailable|LockTimeout) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('orders.flash.gateway_unavailable')]);
        }

        return to_route('wholesale.orders.show', $order->public_id);
    }

    /**
     * @return list<array{name: string, label: string, fx: array<string, mixed>|null, balance: array<string, mixed>|null, sufficient: bool}>
     */
    protected function methodsFor(Order $order): array
    {
        $amount = $order->payment?->amount;

        if ($amount === null) {
            return [];
        }

        return $this->paymentChoices->for($order->businessAccount, $amount);
    }

    protected function canPay(Order $order): bool
    {
        $payment = $order->payment;

        return $order->status === OrderStatus::PaymentPending
            && $payment !== null
            && in_array($payment->status, [PaymentStatus::Draft, PaymentStatus::Initiated], true)
            && $payment->expires_at !== null
            && $payment->expires_at->isFuture();
    }

    /**
     * Correct the order's addresses or note before it is packed (D38, D68):
     * never its items or what it costs.
     */
    public function revise(Request $request, string $order, ReviseOrderDetails $revise): RedirectResponse
    {
        $record = $this->orderFor($request, $order);

        abort_unless($this->mayRevise($request, $record), 403);

        return $this->reviseDetailsForAccount($request, fn (User $actor, OrderDetailsRevision $details) => $revise->handleForAccount($actor, $record, $details));
    }

    /** What changing the products would come to, worked out by doing it and rolling it back. */
    public function previewLines(Request $request, string $order, AmendWholesaleOrder $amend): JsonResponse
    {
        [$actor, $record] = $this->mayChange($request, $order);

        return new JsonResponse(['data' => $amend->previewForAccount($actor, $record, $this->orderAmendment($request, $actor, requireReason: false, byAccount: true))]);
    }

    /**
     * Change the products and quantities of a paid order until Banij starts on
     * it (D71), as one recorded revision with a reason. What it adds is taken
     * from the wallet, and what it takes off goes back there.
     */
    public function amendLines(Request $request, string $order, AmendWholesaleOrder $amend): RedirectResponse
    {
        [$actor, $record] = $this->mayChange($request, $order);
        $amendment = $this->orderAmendment($request, $actor, requireReason: true, byAccount: true);
        $this->assertTotalWasSeen($amendment);

        try {
            $revision = $amend->handleForAccount($actor, $record, $amendment);
        } catch (OrderRevisionRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.revision.applied', ['number' => $revision->revision_number])]);

        return back();
    }

    /**
     * Keep a change the wallet cannot cover yet (D71): saved while the business
     * adds money, or sent to the gateway for all of it or for what is missing.
     */
    public function storeChange(Request $request, string $order, OpenWholesaleChange $open, CollectPayerAddress $payerAddress): SymfonyResponse
    {
        [$actor, $record] = $this->mayChange($request, $order);
        $method = WholesaleChangeMethod::from($request->validate([
            'method' => ['required', Rule::enum(WholesaleChangeMethod::class)],
            'gateway' => ['nullable', 'string', 'max:32'],
        ])['method']);

        // Every payment is made with a complete billing address, asked for once and kept.
        if ($method->usesGateway()) {
            $payerAddress->requireFrom($record->businessAccount, $request);
        }

        $amendment = $this->orderAmendment($request, $actor, requireReason: true, byAccount: true);
        $this->assertTotalWasSeen($amendment);

        try {
            $opened = $open->handle(
                $actor,
                $record,
                $amendment,
                $method,
                $request->string('gateway')->toString() ?: null,
            );
        } catch (OrderRevisionRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        if ($opened['redirect_url'] !== null) {
            return GatewayNavigation::to($opened['redirect_url'], (string) $opened['change']->payment?->gateway);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.changes.saved')]);

        return to_route('wallet.top-up.create');
    }

    /** Finish a saved change from the wallet, at the total the person was shown. */
    public function finishChange(Request $request, string $order, string $change, FinishWholesaleChange $finish): RedirectResponse
    {
        [$actor, $record] = $this->mayChange($request, $order);
        $agreed = $request->validate(['expected_total' => ['required', new DecimalAmountRule]])['expected_total'];

        try {
            $revision = $finish->fromWallet($actor, $this->changeOf($record, $change), DecimalAmount::parse($agreed, $record->total->currency));
        } catch (OrderRevisionRefused $refused) {
            throw ValidationException::withMessages(['change' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.revision.applied', ['number' => $revision->revision_number])]);

        return back();
    }

    /** Back to the gateway for a change still waiting for its payment. */
    public function payChange(Request $request, string $order, string $change, OpenWholesaleChange $open): SymfonyResponse
    {
        [, $record] = $this->mayChange($request, $order);
        $waiting = $this->changeOf($record, $change);

        try {
            return GatewayNavigation::to($open->resume($waiting), (string) $waiting->payment?->gateway);
        } catch (OrderRevisionRefused $refused) {
            throw ValidationException::withMessages(['change' => $refused->getMessage()]);
        }
    }

    public function cancelChange(Request $request, string $order, string $change, CloseWholesaleChange $close): RedirectResponse
    {
        [, $record] = $this->mayChange($request, $order);

        try {
            $close->cancel($this->changeOf($record, $change));
        } catch (OrderRevisionRefused $refused) {
            throw ValidationException::withMessages(['change' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.changes.cancelled')]);

        return back();
    }

    protected function changeOf(Order $order, string $change): WholesaleChangeRequest
    {
        return WholesaleChangeRequest::query()->where('order_id', $order->id)->where('public_id', $change)->firstOrFail();
    }

    /** The products Edit order may add: what the business may buy now, at its wholesale price. */
    public function products(Request $request, string $order, WholesaleProductOptions $options): JsonResponse
    {
        [, $record] = $this->mayChange($request, $order);

        return new JsonResponse(['data' => $options->search($record->businessAccount, (string) $request->query('search', ''))]);
    }

    /**
     * @return array{0: User, 1: Order}
     */
    protected function mayChange(Request $request, string $order): array
    {
        $record = $this->orderFor($request, $order);

        abort_unless($this->mayRevise($request, $record), 403);

        return [$this->person($request), $record];
    }

    /** Whoever may cancel the account's wholesale orders may correct their details. */
    protected function mayRevise(Request $request, Order $order): bool
    {
        return $this->person($request)->can('cancel', $order);
    }

    protected function canCancel(Request $request, Order $order): bool
    {
        $unpaid = $order->status === OrderStatus::PaymentPending
            && $order->payment?->status !== PaymentStatus::Pending
            && ! ($order->payment?->status->isSettled() ?? false);

        return ($unpaid || CancelPaidWholesaleOrder::cancellable($order))
            && $this->person($request)->can('cancel', $order);
    }

    protected function orderFor(Request $request, string $order): Order
    {
        $record = $this->tracking->find($this->businessAccountFor($request), $order);

        abort_if($record === null, 404);

        return $record;
    }

    protected function person(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
