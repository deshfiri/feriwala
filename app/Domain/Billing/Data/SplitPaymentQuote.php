<?php

namespace App\Domain\Billing\Data;

use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Tax\Data\TaxBreakdown;
use App\Domain\Tax\Data\TaxCharge;
use App\Domain\Tax\Enums\TaxMode;
use App\Domain\Wholesale\DiscountShares;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use InvalidArgumentException;

/**
 * One purchase paid in two (D138): what the gateway takes, and the rest from the
 * wallet.
 *
 * Every line of the whole quote is shared between the two payments in
 * proportion to what each pays, the discount with them and the tax per rate
 * too, so each payment and its invoice add up on their own and together carry
 * the purchase, its tax and its discount exactly once, to the paisa. The same
 * sharing a change to a paid wholesale order uses (D71).
 */
final readonly class SplitPaymentQuote implements PaymentQuote
{
    /**
     * @param  list<QuoteLine>  $lines
     */
    private function __construct(
        private array $lines,
        private Currency $currency,
        private TaxBreakdown $tax,
    ) {}

    /**
     * @return array{online: self, wallet: self}
     *
     * @throws InvalidArgumentException when the wallet would pay nothing or everything
     */
    public static function share(PaymentQuote $whole, Money $fromWallet): array
    {
        $total = $whole->total();
        $online = $total->minus($fromWallet);

        if (! $fromWallet->isPositive() || ! $online->isPositive()) {
            throw new InvalidArgumentException('A payment is split only when the wallet pays part of it and the gateway the rest.');
        }

        $lines = $whole->paymentLines();
        $zero = Money::zero($total->currency);
        $takenOff = array_reduce($lines, fn (Money $sum, QuoteLine $line) => $line->type->isDeduction() ? $sum->plus($line->amount) : $sum, $zero);
        $offOnline = DiscountShares::of($takenOff, [$online, $fromWallet])[0];

        $added = array_values(array_filter($lines, fn (QuoteLine $line) => ! $line->type->isDeduction()));
        $deducted = array_values(array_filter($lines, fn (QuoteLine $line) => $line->type->isDeduction()));

        // What the online payment carries before its share of the discount comes off.
        $addedShares = DiscountShares::of($online->plus($offOnline), array_map(fn (QuoteLine $line) => $line->amount, $added));
        $deductedShares = DiscountShares::of($offOnline, array_map(fn (QuoteLine $line) => $line->amount, $deducted));

        $parts = ['online' => [], 'wallet' => []];

        foreach ($lines as $line) {
            $index = array_search($line, $line->type->isDeduction() ? $deducted : $added, true);
            $share = ($line->type->isDeduction() ? $deductedShares : $addedShares)[$index];

            $parts['online'][] = new QuoteLine($line->type, $share, $line->recordedDescription());
            $parts['wallet'][] = new QuoteLine($line->type, $line->amount->minus($share), $line->recordedDescription());
        }

        $taxOnline = array_reduce($parts['online'], fn (Money $sum, QuoteLine $line) => $line->type === AllocationType::Tax ? $sum->plus($line->amount) : $sum, $zero);
        $tax = self::shareTax($whole->taxBreakdown(), $taxOnline, [$online, $fromWallet]);

        $kept = fn (array $lines): array => array_values(array_filter($lines, fn (QuoteLine $line) => $line->amount->isPositive()));

        return [
            'online' => new self($kept($parts['online']), $total->currency, $tax['online']),
            'wallet' => new self($kept($parts['wallet']), $total->currency, $tax['wallet']),
        ];
    }

    /**
     * The tax per rate, shared so that each payment's rates add up to its own
     * Tax line, and its taxable amounts in the proportion the payments share.
     *
     * @param  array{0: Money, 1: Money}  $weights  online, then wallet
     * @return array{online: TaxBreakdown, wallet: TaxBreakdown}
     */
    private static function shareTax(TaxBreakdown $whole, Money $addedTaxOnline, array $weights): array
    {
        $added = array_values(array_filter($whole->charges, fn (TaxCharge $charge) => $charge->mode === TaxMode::Exclusive));
        $addedTaxShares = DiscountShares::of($addedTaxOnline, array_map(fn (TaxCharge $charge) => $charge->tax, $added));

        $online = [];
        $wallet = [];

        foreach ($whole->charges as $charge) {
            $index = array_search($charge, $added, true);

            // Tax added on top follows the Tax line; tax already in the price, the payments' own weights.
            $taxOnline = $index !== false ? $addedTaxShares[$index] : DiscountShares::of($charge->tax, $weights)[0];
            $netOnline = DiscountShares::of($charge->net, $weights)[0];

            $online[] = new TaxCharge($charge->code, $charge->label, $charge->rateBasisPoints, $charge->mode, $netOnline, $taxOnline);
            $wallet[] = new TaxCharge($charge->code, $charge->label, $charge->rateBasisPoints, $charge->mode, $charge->net->minus($netOnline), $charge->tax->minus($taxOnline));
        }

        // A rate whose share came to nothing is dropped, as on any invoice.

        return [
            'online' => TaxBreakdown::of($online, $whole->currency),
            'wallet' => TaxBreakdown::of($wallet, $whole->currency),
        ];
    }

    /**
     * @return array<int, QuoteLine>
     */
    public function paymentLines(): array
    {
        return $this->lines;
    }

    public function paymentCurrency(): Currency
    {
        return $this->currency;
    }

    public function total(): Money
    {
        $total = Money::zero($this->currency);

        foreach ($this->lines as $line) {
            $total = $total->plus($line->signedAmount());
        }

        return $total;
    }

    /**
     * What is revenue, less its share of the discount. Tax is collected on
     * someone else's behalf and is not revenue.
     */
    public function revenue(): Money
    {
        $total = Money::zero($this->currency);

        foreach ($this->lines as $line) {
            if ($line->type->isRevenue()) {
                $total = $total->plus($line->amount);
            } elseif ($line->type === AllocationType::Discount) {
                $total = $total->minus($line->amount);
            }
        }

        return $total;
    }

    public function taxBreakdown(): TaxBreakdown
    {
        return $this->tax;
    }
}
