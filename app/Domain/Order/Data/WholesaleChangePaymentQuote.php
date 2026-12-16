<?php

namespace App\Domain\Order\Data;

use App\Domain\Billing\Data\PaymentQuote;
use App\Domain\Billing\Data\QuoteLine;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Tax\Data\TaxBreakdown;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * What a change added to a paid wholesale order, as the payment and the invoice
 * for the difference carry it (D71): a line for each thing that went up, and
 * everything that went down in the same change taken off in one. It always
 * comes to exactly what is being paid.
 */
final readonly class WholesaleChangePaymentQuote implements PaymentQuote
{
    /**
     * @param  list<QuoteLine>  $lines
     */
    private function __construct(
        private array $lines,
        private Currency $currency,
    ) {}

    public static function between(WholesaleChangeQuote $change, Money $due): self
    {
        $currency = $due->currency;
        $lines = [];
        $sum = Money::zero($currency);

        $add = function (AllocationType $type, Money $before, Money $after, ?string $label) use (&$lines, &$sum): void {
            if ($after->greaterThan($before)) {
                $lines[] = new QuoteLine($type, $after->minus($before), $label);
                $sum = $sum->plus($after->minus($before));
            }
        };
        $zero = Money::zero($currency);

        foreach ($change->entries as $entry) {
            if ($entry['change'] === null) {
                continue;
            }

            $before = $entry['item'] === null ? $zero : $entry['item']->line_subtotal->minus($entry['item']->discount);
            $after = $entry['line'] === null ? $zero : $entry['line']->subtotal->minus($entry['line']->discount);
            $name = $entry['line']->product->name ?? $entry['item']->product_name ?? $entry['sku'];

            $add(AllocationType::WholesaleGoods, $before, $after, sprintf(
                '%s (%s): %d → %d',
                $name,
                $entry['sku'],
                $entry['item']->quantity ?? 0,
                $entry['line']->quantity ?? 0,
            ));
        }

        $add(AllocationType::DeliveryCharge, $change->before->delivery, $change->delivery, null);
        $add(AllocationType::AdditionalCharge, $change->before->extra_charge ?? $zero, $change->extraCharge, $change->extraChargeLabel);
        $add(AllocationType::Tax, $change->before->tax, $change->tax, null);

        // Everything that went down in the same change, so the lines come to
        // exactly what is owed.
        if ($sum->greaterThan($due)) {
            $lines[] = new QuoteLine(AllocationType::Discount, $sum->minus($due), 'Reduced in the same change');
        } elseif ($due->greaterThan($sum)) {
            // Something was already owed on the order before this change.
            $lines[] = new QuoteLine(AllocationType::WholesaleGoods, $due->minus($sum), 'Already due on the order');
        }

        return new self($lines, $currency);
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

    public function taxBreakdown(): TaxBreakdown
    {
        return TaxBreakdown::empty($this->currency);
    }

    public function total(): Money
    {
        return array_reduce($this->lines, fn (Money $sum, QuoteLine $line) => $sum->plus($line->signedAmount()), Money::zero($this->currency));
    }

    public function revenue(): Money
    {
        return array_reduce($this->lines, fn (Money $sum, QuoteLine $line) => match (true) {
            $line->type->isRevenue() => $sum->plus($line->amount),
            $line->type === AllocationType::Discount => $sum->minus($line->amount),
            default => $sum,
        }, Money::zero($this->currency));
    }
}
