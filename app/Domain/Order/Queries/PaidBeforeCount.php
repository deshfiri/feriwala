<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Actions\SettleExchangeShare;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * What a Partner still holds of what was credited for a partly delivered order
 * before anybody recorded what its customer kept (D74): the profit of a storefront
 * order, or the share of an exchange whose replacement it is.
 */
class PaidBeforeCount
{
    /** Null when nothing was credited, or all of it was taken back. */
    public function for(Order $order): ?Money
    {
        $paid = $order->source === OrderSource::Exchange ? $this->share($order) : $this->profit($order);

        return $paid?->isPositive() === true ? $paid : null;
    }

    protected function profit(Order $order): ?Money
    {
        $profit = PartnerStorefrontProfit::query()->where('order_id', $order->id)->first();

        return $profit?->status === StorefrontProfitStatus::Released ? $profit->netCredited() : null;
    }

    protected function share(Order $order): ?Money
    {
        $case = $order->exchange_return_id === null ? null : OrderReturn::query()->find($order->exchange_return_id);

        if ($case === null || $case->exchange_share_status !== SettleExchangeShare::CREDITED) {
            return null;
        }

        $takenBack = $case->exchange_share_breakdown['taken_back'] ?? null;

        return is_string($takenBack)
            ? $case->exchange_partner_share?->minus(Money::fromDecimal($takenBack, Currency::from($case->currency_code)))
            : $case->exchange_partner_share;
    }
}
