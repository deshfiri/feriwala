<?php

namespace App\Domain\Order\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Order\Enums\ChargeParty;
use App\Domain\Order\Enums\DeliveryChargeStatus;
use App\Domain\Order\Enums\ReturnChargeStatus;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Order\Models\ReturnCharge;
use App\Domain\Wallet\Actions\PlanWalletTopUp;
use App\Domain\Wallet\Models\Wallet;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * Everything a Partner owes Banij and has not paid: delivery and return charges
 * their wallet could not carry (D55, D35), and what sales below their wholesale
 * price left missing (D72). The same three the recovery takes, summed here once.
 */
class PartnerOwed
{
    public function __construct(protected PlanWalletTopUp $topUps) {}

    /** What is still owed for sales below their wholesale price. */
    public function payables(int $accountId, Currency $currency): Money
    {
        return PartnerPayable::query()
            ->owed()
            ->where('business_account_id', $accountId)
            ->where('currency_code', $currency->value)
            ->get()
            ->reduce(fn (Money $sum, PartnerPayable $payable) => $sum->plus($payable->remaining()), Money::zero($currency));
    }

    public function total(int $accountId, Currency $currency): Money
    {
        $delivery = OrderDeliveryCharge::query()
            ->where('business_account_id', $accountId)
            ->where('entry_type', OrderDeliveryCharge::CHARGE)
            ->where('party', ChargeParty::Partner->value)
            ->where('status', DeliveryChargeStatus::Outstanding->value)
            ->get()
            ->reduce(fn (Money $sum, OrderDeliveryCharge $charge) => $sum->plus($charge->amount), Money::zero($currency));

        return ReturnCharge::query()
            ->where('business_account_id', $accountId)
            ->where('entry_type', ReturnCharge::CHARGE)
            ->where('status', ReturnChargeStatus::Outstanding->value)
            ->get()
            ->reduce(fn (Money $sum, ReturnCharge $charge) => $sum->plus($charge->amount), $delivery)
            ->plus($this->payables($accountId, $currency));
    }

    /**
     * What to say on the wallet and the top-up page: what is owed, and how much
     * to add so that all of it is paid. Null when nothing is owed for sales.
     *
     * @return array{payables: array<string, mixed>, total: array<string, mixed>, top_up: array<string, mixed>, has_other_charges: bool, url: string}|null
     */
    public function forWallet(BusinessAccount $account, Wallet $wallet): ?array
    {
        $currency = Currency::from($wallet->currency_code);
        $payables = $this->payables($account->id, $currency);

        if (! $payables->isPositive()) {
            return null;
        }

        $total = $this->total($account->id, $currency);

        return [
            'payables' => $payables->jsonSerialize(),
            'total' => $total->jsonSerialize(),
            'top_up' => $this->topUpFor($wallet, $total)->jsonSerialize(),
            'has_other_charges' => ! $total->equals($payables),
            'url' => route('wallet.payables.index'),
        ];
    }

    /**
     * How much to add for something else the wallet should then pay, such as a
     * change to an order: whatever is owed is taken from the money first.
     */
    public function topUpWith(BusinessAccount $account, Wallet $wallet, Money $more): Money
    {
        return $this->topUpFor($wallet, $this->total($account->id, Currency::from($wallet->currency_code))->plus($more));
    }

    /**
     * How much to add so the wallet can pay all of it: what it cannot cover, what
     * its own deposit is short of first, and never less than a top-up may be.
     */
    protected function topUpFor(Wallet $wallet, Money $owed): Money
    {
        $needed = $owed->minus($wallet->usableBalance())->plus($wallet->obligationShortfall());
        $minimum = $this->topUps->minimumFor($wallet);

        return $needed->lessThan($minimum) ? $minimum : $needed;
    }
}
