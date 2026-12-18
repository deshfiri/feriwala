<?php

namespace App\Domain\Billing\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Invoice;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * The figures at the top of Invoices and receipts (owner, 2026-12-18): what the
 * business was billed and has not paid yet, what it has paid, and how many
 * invoices it has. Its own invoices only; "paid" is the payment's word, as the
 * list's own pill reads it.
 */
class BillingFigures
{
    /**
     * @return array{awaiting: array<string, mixed>, paid: array<string, mixed>, invoices: int}
     */
    public function forAccount(BusinessAccount $account): array
    {
        $currency = Currency::base();
        $settled = [PaymentStatus::Paid->value, PaymentStatus::PartiallyRefunded->value];
        $mine = fn () => Invoice::query()->where('business_account_id', $account->id)->where('currency_code', $currency->value);
        $total = fn ($query) => Money::fromDecimal((string) ($query->sum('total') ?: '0'), $currency)->jsonSerialize();

        return [
            'awaiting' => $total($mine()->whereDoesntHave('payment', fn ($payment) => $payment->whereIn('status', $settled))),
            'paid' => $total($mine()->whereHas('payment', fn ($payment) => $payment->whereIn('status', $settled))),
            'invoices' => $mine()->count(),
        ];
    }
}
