<?php

namespace App\Domain\Account\Queries;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Account\Actions\CloseAccount;
use App\Domain\Account\Data\UnsettledItem;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Billing\Policies\BillingSettingsPolicy;
use App\Domain\Cases\Queries\CaseQueue;
use App\Domain\Damage\Enums\DamageStatus;
use App\Domain\Damage\Models\DamageCharge;
use App\Domain\Damage\Models\OrderDamage;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\ReturnChargeStatus;
use App\Domain\Order\Enums\ReturnStatus;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderProceedsSettlement;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Queries\PartnerOwed;
use App\Domain\Referral\Enums\CommissionStatus;
use App\Domain\Referral\Models\ReferralCommission;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\Policies\WalletPolicy;
use App\Domain\Withdrawal\Enums\AccountWithdrawalStatus;
use App\Domain\Withdrawal\Models\AccountWithdrawal;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * What is still open between Banij and a Partner (D148). An account is closed
 * only once nothing is: {@see CloseAccount} asks here, and the partner's page
 * shows the same list.
 *
 * Every line is read from the record that already says where that money or order
 * stands; nothing is decided again here. Not counted, because nobody has anything
 * to settle: platform credit, the deposit and the minimum balance, which cannot
 * be withdrawn and stay in the wallet, a website fee nobody paid for, and units
 * kept at Banij Warehouse, which stay the partner's.
 */
class PartnerSettlement
{
    /** Where an order has reached its end. An exchange is counted by its case. */
    private const FINISHED = [
        OrderStage::Delivered, OrderStage::PartiallyDelivered, OrderStage::ExchangeRequested, OrderStage::Exchanged,
        OrderStage::Returned, OrderStage::Cancelled, OrderStage::Stored,
    ];

    /** Where a damage case has had its loss posted, or ended without one. */
    private const DAMAGE_POSTED = [
        DamageStatus::Rejected, DamageStatus::Finalized, DamageStatus::DispatchRequested,
        DamageStatus::Dispatched, DamageStatus::ReceivedByPartner,
    ];

    public function __construct(
        protected PartnerOwed $owed,
        protected CaseQueue $cases,
    ) {}

    /**
     * @return list<UnsettledItem> empty once everything is settled
     */
    public function unsettled(BusinessAccount $account): array
    {
        $id = $account->id;
        $currency = Currency::base();
        // What the lists that have no filter of their own for one partner find them by.
        $search = $account->partner_number ?? $account->name;

        $commissions = ReferralCommission::query()->where('beneficiary_account_id', $id);
        $owed = $this->owed->total($id, $currency)
            ->plus($this->sum(DamageCharge::query()
                ->where('business_account_id', $id)
                ->where('entry_type', DamageCharge::CHARGE)
                ->where('status', ReturnChargeStatus::Outstanding->value), 'amount', $currency))
            ->plus($this->sum((clone $commissions)->where('status', CommissionStatus::ReversalOwed->value), 'amount', $currency));

        $profits = $this->profits($id);
        $earnings = $this->resellerEarnings($id);
        $pending = $commissions->where('status', CommissionStatus::Pending->value);
        $withdrawals = AccountWithdrawal::query()
            ->where('business_account_id', $id)
            ->whereIn('status', array_filter(AccountWithdrawalStatus::cases(), fn (AccountWithdrawalStatus $status) => $status->holdsReservation()));

        $items = [
            new UnsettledItem('orders', $this->orders($id)->count(), url: route('admin.orders.index', ['partner' => $account->public_id])),
            new UnsettledItem('cases', $this->openCases($id), url: route('admin.cases.index', ['partner' => $account->public_id])),
            new UnsettledItem('refunds', RefundRequest::query()
                ->where('business_account_id', $id)
                ->whereNotIn('status', [RefundStatus::Rejected->value, RefundStatus::Processed->value])
                ->count(), url: route('admin.refunds.index', ['search' => $search])),
            new UnsettledItem('payments', Payment::query()
                ->where('business_account_id', $id)
                ->where('status', PaymentStatus::ReconciliationRequired->value)
                ->count(), url: route('admin.payments.index', ['status' => 'reconciliation', 'search' => $search])),
            new UnsettledItem('profits', $profits->count(), $this->sum((clone $profits)->where('profit_amount', '>', 0), 'profit_amount - legacy_credited_amount', $currency),
                route('admin.storefront-profits.index', ['search' => $search])),
            new UnsettledItem('earnings', $earnings->count(), url: route('admin.orders.index', ['partner' => $account->public_id])),
            new UnsettledItem('commissions', $pending->count(), $this->sum($pending, 'amount', $currency),
                route('admin.referral-commissions.index', ['search' => $search, 'status' => CommissionStatus::Pending->value])),
            new UnsettledItem('owed', amount: $owed, url: route('admin.partner-payables.index', ['search' => $search])),
            new UnsettledItem('withdrawals', $withdrawals->count(), $this->sum($withdrawals, 'amount', $currency),
                route('admin.account-withdrawals.index', ['account' => $account->public_id])),
        ];

        foreach (Wallet::query()->where('business_account_id', $id)->get() as $wallet) {
            $url = route('admin.wallets.show', $wallet->public_id);

            $items[] = new UnsettledItem('held', amount: $wallet->hold->plus($wallet->pending), url: $url);
            $items[] = new UnsettledItem('wallet', amount: $wallet->availableForWithdrawal(), url: $url);
        }

        return array_values(array_filter($items, fn (UnsettledItem $item): bool => $item->isOpen()));
    }

    /**
     * The same list as the partner's page draws it, each line leading to where it
     * is settled for whoever may open that page.
     *
     * @return list<array{key: string, label: string, count: int|null, amount: array<string, mixed>|null, url: string|null}>
     */
    public function forStaff(BusinessAccount $account, User $viewer): array
    {
        return array_map(fn (UnsettledItem $item): array => $item->toArray($this->mayOpen($item->key, $viewer)), $this->unsettled($account));
    }

    /** @return Builder<Order> */
    protected function orders(int $accountId): Builder
    {
        return Order::query()
            ->where('business_account_id', $accountId)
            ->where('status', '!=', OrderStatus::Draft->value)
            ->whereNotIn('stage', self::FINISHED);
    }

    /** Returns, exchanges and damages nobody has finished deciding. */
    protected function openCases(int $accountId): int
    {
        return OrderReturn::query()
            ->where('business_account_id', $accountId)
            ->whereIn('status', array_filter(ReturnStatus::cases(), fn (ReturnStatus $status) => ! $status->isTerminal()))
            ->count()
            + OrderDamage::query()
                ->where('business_account_id', $accountId)
                ->whereNotIn('status', self::DAMAGE_POSTED)
                ->count();
    }

    /**
     * Sales delivered whose profit has not been paid. One never delivered earns
     * nothing, and while it is on its way its order is what is open.
     *
     * @return Builder<PartnerStorefrontProfit>
     */
    protected function profits(int $accountId): Builder
    {
        return PartnerStorefrontProfit::query()
            ->where('business_account_id', $accountId)
            ->whereIn('status', StorefrontProfitStatus::owing())
            ->whereNotNull('delivered_at');
    }

    /**
     * Lines a Non-Conditional partner sold outside a storefront, delivered, whose
     * cash nobody has confirmed yet.
     *
     * @return Builder<OrderProceedsSettlement>
     */
    protected function resellerEarnings(int $accountId): Builder
    {
        return OrderProceedsSettlement::query()
            ->where('business_account_id', $accountId)
            ->whereNotNull('delivered_at')
            ->whereNull('eligible_at')
            ->whereHas('order', fn (Builder $order) => $order
                ->where('source', '!=', OrderSource::Website->value)
                ->whereIn('stage', [OrderStage::Delivered, OrderStage::PartiallyDelivered]));
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  literal-string  $column
     */
    protected function sum(Builder $query, string $column, Currency $currency): Money
    {
        $total = (clone $query)->where('currency_code', $currency->value)
            ->toBase()
            ->selectRaw("coalesce(sum({$column}), 0)::numeric(19,2)::text as total")
            ->value('total');

        return Money::fromDecimal((string) $total, $currency);
    }

    protected function mayOpen(string $key, User $viewer): bool
    {
        $may = fn (PermissionModule $module): bool => $viewer->can(PermissionCatalogue::name($module, PermissionAction::View));

        return match ($key) {
            'orders', 'earnings' => Gate::forUser($viewer)->allows('viewAny', Order::class),
            'cases' => $this->cases->visibleKinds($viewer) !== [],
            'refunds' => $may(PermissionModule::Payment),
            'payments' => BillingSettingsPolicy::canView($viewer),
            'profits' => $may(PermissionModule::Order),
            'commissions' => $may(PermissionModule::Referral),
            'owed' => Gate::forUser($viewer)->allows('viewAny', PartnerPayable::class),
            'withdrawals' => Gate::forUser($viewer)->allows('viewAny', AccountWithdrawal::class),
            'held', 'wallet' => WalletPolicy::canViewAny($viewer),
            default => false,
        };
    }
}
