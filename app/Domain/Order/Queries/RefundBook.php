<?php

namespace App\Domain\Order\Queries;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Billing\Actions\ProcessRefund;
use App\Domain\Billing\Documents\BillingDocument;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Notification\Enums\StaffQueue;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\OrderRevisionAdjustment;
use App\Domain\Order\Models\OrderUndeliveredRefund;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\Search\Search;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Every refund asked for, and where it stands (D75): what staff decide, send and
 * look up in Refunds. Reads only; every figure is the request's or the payment's own.
 *
 * A request says which payment it is for, never which order: what it is about is
 * read from the records that point at it.
 */
class RefundBook
{
    public const PER_PAGE = 25;

    /** A filter of its own: approved, and nobody has given the money back yet. */
    public const TO_SEND = 'to_send';

    public function __construct(
        protected RefundableAmount $refundable,
        protected ProcessRefund $process,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{search: string|null, status: string|null}
     */
    public function filters(array $input): array
    {
        $text = fn (string $key): ?string => is_string($input[$key] ?? null) && trim($input[$key]) !== '' ? trim($input[$key]) : null;
        $status = $text('status');

        return [
            'search' => $text('search') === null ? null : mb_substr((string) $text('search'), 0, 100),
            'status' => $status === self::TO_SEND ? self::TO_SEND : RefundStatus::tryFrom((string) $status)?->value,
        ];
    }

    /**
     * Oldest first while they wait for somebody, newest first otherwise.
     *
     * @param  array{search: string|null, status: string|null}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function paginate(array $filters, User $reader): LengthAwarePaginator
    {
        $waiting = in_array($filters['status'], [RefundStatus::Requested->value, self::TO_SEND], true);

        $page = $this->matching($filters)
            ->with(['payment:id,public_id,reference,gateway,payable_type,payable_id', 'businessAccount:id,public_id,name', 'requestedBy:id,name'])
            ->orderBy('id', $waiting ? 'asc' : 'desc')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $about = $this->about(collect($page->items()), $reader);

        return $page->through(fn (RefundRequest $refund) => $this->row($refund, $about[$refund->id], $reader));
    }

    /**
     * What waits for a decision and what waits to be sent.
     *
     * @return array{requested: array{count: int, amount: array<string, mixed>}, to_send: array{count: int, amount: array<string, mixed>}}
     */
    public function totals(): array
    {
        $sum = function (Builder $waiting): array {
            $row = $waiting->toBase()
                ->where('currency_code', Currency::base()->value)
                ->selectRaw('COUNT(*) AS waiting, COALESCE(SUM(amount), 0)::text AS amount')
                ->first();

            return [
                'count' => (int) ($row->waiting ?? 0),
                'amount' => Money::fromDecimal((string) ($row->amount ?? '0'), Currency::base())->jsonSerialize(),
            ];
        };

        return [
            'requested' => $sum(RefundRequest::query()->where('status', RefundStatus::Requested->value)),
            'to_send' => $sum($this->toSend(RefundRequest::query())),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function statuses(): array
    {
        return [
            ['value' => RefundStatus::Requested->value, 'label' => RefundStatus::Requested->label()],
            ['value' => self::TO_SEND, 'label' => __('refunds.to_send')],
            ['value' => RefundStatus::Processed->value, 'label' => RefundStatus::Processed->label()],
            ['value' => RefundStatus::Rejected->value, 'label' => RefundStatus::Rejected->label()],
        ];
    }

    /**
     * One refund in full: what it is for, what the payment still holds, and every
     * step it has been through.
     *
     * @return array<string, mixed>
     */
    public function detail(RefundRequest $refund, User $reader): array
    {
        $refund->loadMissing(['payment', 'businessAccount', 'requestedBy:id,name', 'decidedBy:id,name', 'sentBy:id,name']);
        $payment = $refund->payment;
        $about = $this->about(collect([$refund]), $reader)[$refund->id];

        return [
            ...$this->row($refund, $about, $reader),
            'reason' => $refund->reason,
            'component' => $refund->allocation_type->label(),
            // How much of it is a wholesale order's Platform fee (D140); null when none is.
            'platform_fee' => $refund->platform_fee_amount?->isPositive() === true ? $refund->platform_fee_amount->jsonSerialize() : null,
            'customer' => $about['customer'],
            'payment' => [
                'reference' => $payment->reference,
                'url' => route('admin.payments.show', $payment->public_id),
                'method' => $this->method($payment),
                'gateway_reference' => $payment->gateway_settlement_reference ?? $payment->gateway_reference,
                'paid' => $payment->amount->jsonSerialize(),
                'refunded' => $this->refundable->claimed($payment, excluding: $refund)->jsonSerialize(),
                'remaining' => $this->refundable->handle($payment, excluding: $refund)->jsonSerialize(),
            ],
            'decision_note' => $refund->decision_note,
            'failure_reason' => $refund->failure_reason,
            'hand_note' => $refund->status === RefundStatus::Processed ? $refund->hand_note : null,
            // Ours, when a person gave no reference of their own: nothing to look up.
            'refund_reference' => $refund->gateway_refund_reference === 'by-hand-'.$refund->public_id ? null : $refund->gateway_refund_reference,
            'sends_itself' => $this->process->canSend($payment, $refund->amount),
            'to_wallet' => WalletPaymentMethod::is((string) $payment->gateway),
            'in_flight' => $refund->isInFlight(),
            // Asked once and never answered: it may have gone through.
            'unanswered' => $refund->status === RefundStatus::Approved && $refund->submitted_at !== null && ! $refund->isInFlight(),
            'steps' => array_values(array_filter([
                ['key' => 'requested', 'by' => $refund->requestedBy?->name, 'at' => $refund->created_at?->toIso8601String()],
                $refund->decided_at === null ? null : [
                    'key' => $refund->status === RefundStatus::Rejected ? 'rejected' : 'approved',
                    'by' => $refund->decidedBy?->name,
                    'at' => $refund->decided_at->toIso8601String(),
                ],
                $refund->processed_at === null ? null : [
                    'key' => $refund->hand_note === null ? 'sent' : 'recorded',
                    'by' => $refund->sentBy?->name,
                    'at' => $refund->processed_at->toIso8601String(),
                ],
            ])),
        ];
    }

    /**
     * The cancelled storefront order a refused refund left unpaid: its customer was told
     * they would be refunded, and nothing is open for it now. Null for any other refund.
     */
    public function cancelledOrderOf(RefundRequest $refund): ?Order
    {
        if ($refund->status !== RefundStatus::Rejected) {
            return null;
        }

        /** @var Order|null $order */
        $order = Order::query()
            ->where('payment_id', $refund->payment_id)
            ->where('source', OrderSource::Website->value)
            ->where('status', OrderStatus::RefundPending->value)
            ->whereNotNull('cancelled_at')
            ->first();

        return $order !== null && $this->waitingFor($order)->doesntExist() && $this->refundable->handle($refund->payment)->isPositive()
            ? $order
            : null;
    }

    /**
     * @return Builder<RefundRequest>
     */
    protected function waitingFor(Order $order): Builder
    {
        return RefundRequest::query()
            ->whereIn('payment_id', Payment::query()
                ->where(fn (Builder $query) => $query->whereKey($order->payment_id)
                    ->orWhere(fn (Builder $change) => $change->where('payable_type', $order->getMorphClass())->where('payable_id', $order->id)))
                ->select('id'))
            ->whereIn('status', [RefundStatus::Requested->value, RefundStatus::Approved->value, RefundStatus::Failed->value]);
    }

    /**
     * An order's refunds that still wait for somebody, for its own page and its case's:
     * how much, where it stands, and the way to it for those who may open it.
     *
     * @return list<array{id: string, reference: string, state: string, amount: array<string, mixed>, url: string|null}>
     */
    public function waitingOn(Order $order, User $reader): array
    {
        $url = $this->may($reader, PermissionModule::Payment);

        return array_values($this->waitingFor($order)
            ->orderBy('id')
            ->get()
            ->map(fn (RefundRequest $refund) => [
                'id' => $refund->public_id,
                'reference' => StaffQueue::RefundRequest->referenceFor($refund),
                'state' => $refund->isInFlight() ? 'in_flight' : $refund->status->value,
                'amount' => $refund->amount->jsonSerialize(),
                'url' => $url ? route('admin.refunds.show', $refund->public_id) : null,
            ])
            ->all());
    }

    /**
     * @param  array{kind: string, order: array<string, mixed>|null, case: array<string, mixed>|null, customer: array<string, mixed>|null}  $about
     * @return array<string, mixed>
     */
    protected function row(RefundRequest $refund, array $about, User $reader): array
    {
        return [
            'id' => $refund->public_id,
            'reference' => StaffQueue::RefundRequest->referenceFor($refund),
            'status' => $refund->status->value,
            'status_label' => $refund->isInFlight() ? __('refunds.in_flight') : $refund->status->label(),
            'status_tone' => $this->tone($refund),
            'kind' => $about['kind'],
            'kind_label' => __('refunds.kinds.'.$about['kind']),
            'amount' => $refund->amount->jsonSerialize(),
            'business' => [
                'name' => $refund->businessAccount->name,
                'url' => $this->may($reader, PermissionModule::Account) ? route('admin.accounts.show', $refund->businessAccount->public_id) : null,
            ],
            'order' => $about['order'],
            'case' => $about['case'],
            'method' => $this->method($refund->payment),
            'requested_by' => $refund->requestedBy?->name,
            'requested_at' => $refund->created_at?->toIso8601String(),
        ];
    }

    protected function tone(RefundRequest $refund): string
    {
        return match ($refund->status) {
            RefundStatus::Requested => 'warning',
            RefundStatus::Approved => 'info',
            RefundStatus::Processed => 'success',
            RefundStatus::Failed => 'danger',
            RefundStatus::Rejected => 'neutral',
        };
    }

    protected function method(Payment $payment): ?string
    {
        return $payment->gateway === null ? null : BillingDocument::gatewayLabel($payment->gateway);
    }

    /**
     * What each refund is about: the order its payment was for, the return case or
     * the undelivered order that asked for it, and who the customer is.
     *
     * @param  Collection<int, RefundRequest>  $refunds
     * @return array<int, array{kind: string, order: array<string, mixed>|null, case: array<string, mixed>|null, customer: array<string, mixed>|null}>
     */
    protected function about(Collection $refunds, User $reader): array
    {
        $ids = $refunds->pluck('id');
        $seesOrders = $this->may($reader, PermissionModule::Order);
        // Whoever gives the money back has to know whom to.
        $seesCustomer = $seesOrders || $this->may($reader, PermissionModule::Payment, PermissionAction::ReverseTransaction);
        $payments = $refunds->pluck('payment')->unique('id');
        $orderType = (new Order)->getMorphClass();

        $cases = OrderReturn::query()->whereIn('refund_request_id', $ids)->get()->keyBy('refund_request_id');
        $undelivered = OrderUndeliveredRefund::ordersFor($ids);
        $changed = OrderRevisionAdjustment::query()->where('subject_type', (new RefundRequest)->getMorphClass())->whereIn('subject_id', $ids)->pluck('subject_id')->flip();

        // A payment an order was placed with, or one made for a change to it (D71).
        $byPayment = Order::query()->whereIn('payment_id', $payments->pluck('id'))->get()->keyBy('payment_id');
        $byId = Order::query()
            ->whereIn('id', [
                ...$payments->where('payable_type', $orderType)->pluck('payable_id')->all(),
                ...$cases->pluck('order_id')->all(),
                ...$undelivered->values()->all(),
            ])
            ->get()
            ->keyBy('id');

        $about = [];

        foreach ($refunds as $refund) {
            /** @var OrderReturn|null $case */
            $case = $cases->get($refund->id);
            /** @var Order|null $order */
            $order = $byId->get($case->order_id ?? $undelivered->get($refund->id))
                ?? $byPayment->get($refund->payment_id)
                ?? ($refund->payment->payable_type === $orderType ? $byId->get($refund->payment->payable_id) : null);

            $about[$refund->id] = [
                'kind' => match (true) {
                    $case !== null => 'return',
                    $undelivered->has($refund->id) => 'undelivered',
                    $changed->has($refund->id) => 'order_changed',
                    $order === null => 'fee',
                    $order->cancelled_at !== null && $refund->created_at?->greaterThanOrEqualTo($order->cancelled_at) === true => 'cancelled',
                    $order->delivery_status === OrderDeliveryStatus::PartiallyDelivered => 'partial_delivery',
                    default => 'order',
                },
                'order' => $order === null ? null : [
                    'reference' => $order->reference,
                    'url' => $seesOrders ? route('admin.orders.show', $order->public_id) : null,
                ],
                'case' => $case === null ? null : [
                    'reference' => $case->reference,
                    'url' => $this->may($reader, $case->isExchange() ? PermissionModule::Exchange : PermissionModule::ReturnCase) ? route('admin.returns.show', $case->public_id) : null,
                ],
                'customer' => $order !== null && $seesCustomer ? $this->customer($order) : null,
            ];
        }

        return $about;
    }

    protected function may(User $reader, PermissionModule $module, PermissionAction $action = PermissionAction::View): bool
    {
        return $reader->can(PermissionCatalogue::name($module, $action));
    }

    /**
     * Who the money goes back to: a shop's customer, or the business itself for a
     * wholesale order.
     *
     * @return array{name: string|null, phone: string|null}|null
     */
    protected function customer(Order $order): ?array
    {
        if ($order->source === OrderSource::ErpWholesale) {
            return null;
        }

        $details = $order->customer ?? [];

        return [
            'name' => is_string($details['name'] ?? null) ? $details['name'] : null,
            'phone' => is_string($details['mobile'] ?? null) ? $details['mobile'] : null,
        ];
    }

    /**
     * Approved, and nobody has given the money back: not those the gateway has.
     *
     * @param  Builder<RefundRequest>  $query
     * @return Builder<RefundRequest>
     */
    protected function toSend(Builder $query): Builder
    {
        return $query->where(fn (Builder $any) => $any
            ->where('status', RefundStatus::Failed->value)
            ->orWhere(fn (Builder $approved) => $approved->where('status', RefundStatus::Approved->value)->whereNull('gateway_refund_reference')));
    }

    /**
     * @param  array{search: string|null, status: string|null}  $filters
     * @return Builder<RefundRequest>
     */
    protected function matching(array $filters): Builder
    {
        return RefundRequest::query()
            ->when($filters['status'] === self::TO_SEND, fn (Builder $query) => $this->toSend($query))
            ->when($filters['status'] !== null && $filters['status'] !== self::TO_SEND, fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['search'] !== null, fn (Builder $query) => Search::in($query, $filters['search'], [
                // The short code a notice shows (`RFD-1A2B3C4D`) is the end of the request's own id.
                Search::custom(whole: function ($any, string $typed): void {
                    $tail = Search::compact((string) preg_replace('/^[A-Z]{3}[\s\-]+/i', '', $typed));

                    if (strlen($tail) >= 4) {
                        $any->orWhere('refund_requests.public_id', 'ilike', '%'.$tail);
                    }
                }),
                Search::code('refund_requests.gateway_refund_reference'),
                Search::custom(word: fn ($any, string $word) => $any->orWhereIn('refund_requests.payment_id', $this->paymentsReferenced($word))),
                Search::partner('refund_requests.business_account_id'),
            ]));
    }

    /**
     * The payments a typed word points at: by their own reference, or by the
     * reference of the order they were for or that was paid by them.
     *
     * @return Builder<Payment>
     */
    protected function paymentsReferenced(string $word): Builder
    {
        $orders = fn (): Builder => Order::query()->tap(fn (Builder $order) => Search::in($order, $word, [Search::code('orders.reference')]));

        return Payment::query()->select('payments.id')->where(fn (Builder $payment) => $payment
            ->tap(fn (Builder $own) => Search::in($own, $word, [Search::code('payments.reference')]))
            ->orWhere(fn (Builder $change) => $change
                ->where('payments.payable_type', (new Order)->getMorphClass())
                ->whereIn('payments.payable_id', $orders()->select('orders.id')))
            ->orWhereIn('payments.id', $orders()->whereNotNull('orders.payment_id')->select('orders.payment_id')));
    }
}
