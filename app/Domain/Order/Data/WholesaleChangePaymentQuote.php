<?php

namespace App\Domain\Order\Data;

use App\Domain\Billing\Data\PaymentQuote;
use App\Domain\Billing\Data\QuoteLine;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\PlatformFee\Data\PlatformFeeCharge;
use App\Domain\Tax\Data\TaxBreakdown;
use App\Domain\Wholesale\DiscountShares;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Support\Str;

/**
 * What a change added to a paid wholesale order, as the payment and the invoice
 * for the difference carry it (D71): a line for each thing that went up, and
 * everything that went down in the same change taken off in one. It always
 * comes to exactly what is being paid.
 *
 * Paid partly from the wallet and partly online, the same lines are shared
 * between the two payments ({@see shared()}): together they carry the change,
 * its tax and its discount once, to the paisa.
 */
final readonly class WholesaleChangePaymentQuote implements PaymentQuote
{
    /** What an invoice line can hold. */
    private const LABEL = 191;

    /**
     * @param  list<QuoteLine>  $lines
     */
    private function __construct(
        private array $lines,
        private Currency $currency,
    ) {}

    /** All of what the change adds, in one payment. */
    public static function between(WholesaleChangeQuote $change, Money $due): self
    {
        return new self(self::linesFor($change, $due), $due->currency);
    }

    /**
     * One change paid in two: what the gateway takes, and the rest from the
     * wallet. The online part takes its share of every line; the wallet's is
     * exactly what that leaves.
     *
     * @return array{online: self, wallet: self}
     */
    public static function shared(WholesaleChangeQuote $change, Money $online, Money $wallet): array
    {
        $due = $online->plus($wallet);
        $lines = self::linesFor($change, $due);
        $takenOff = array_reduce($lines, fn (Money $sum, QuoteLine $line) => $line->type === AllocationType::Discount ? $sum->plus($line->amount) : $sum, Money::zero($due->currency));
        $offOnline = DiscountShares::of($takenOff, [$online, $wallet])[0];

        $added = array_values(array_filter($lines, fn (QuoteLine $line) => $line->type !== AllocationType::Discount));
        $shares = DiscountShares::of($online->plus($offOnline), array_map(fn (QuoteLine $line) => $line->amount, $added));
        $parts = ['online' => [], 'wallet' => []];

        foreach ($added as $index => $line) {
            $parts['online'][] = new QuoteLine($line->type, $shares[$index], $line->description);
            $parts['wallet'][] = new QuoteLine($line->type, $line->amount->minus($shares[$index]), $line->description);
        }

        foreach ($lines as $line) {
            if ($line->type === AllocationType::Discount) {
                $parts['online'][] = new QuoteLine($line->type, $offOnline, $line->description);
                $parts['wallet'][] = new QuoteLine($line->type, $line->amount->minus($offOnline), $line->description);
            }
        }

        $kept = fn (array $lines): array => array_values(array_filter($lines, fn (QuoteLine $line) => $line->amount->isPositive()));

        return ['online' => new self($kept($parts['online']), $due->currency), 'wallet' => new self($kept($parts['wallet']), $due->currency)];
    }

    /**
     * @return list<QuoteLine>
     */
    private static function linesFor(WholesaleChangeQuote $change, Money $due): array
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
            $name = (string) ($entry['line']->product->name ?? $entry['item']->product_name ?? $entry['sku']);
            $what = sprintf(' (%s): %d → %d', $entry['sku'], $entry['item']->quantity ?? 0, $entry['line']->quantity ?? 0);

            // The name gives way, never the code or the quantities.
            $add(AllocationType::WholesaleGoods, $before, $after, Str::limit($name, self::LABEL - mb_strlen($what) - 1, '…').$what);
        }

        $add(AllocationType::DeliveryCharge, $change->before->delivery, $change->delivery, null);
        $add(AllocationType::AdditionalCharge, $change->before->extra_charge ?? $zero, $change->extraCharge, $change->extraChargeLabel);
        $add(AllocationType::Tax, $change->before->tax, $change->tax, null);
        $add(AllocationType::PlatformFee, $change->before->platform_fee, $change->platformFee, PlatformFeeCharge::label($change->before->platformFee->percent ?? '0'));

        // Everything that went down in the same change, so the lines come to
        // exactly what is owed.
        if ($sum->greaterThan($due)) {
            $lines[] = new QuoteLine(AllocationType::Discount, $sum->minus($due), 'Reduced in the same change');
        } elseif ($due->greaterThan($sum)) {
            // Something was already owed on the order before this change.
            $lines[] = new QuoteLine(AllocationType::WholesaleGoods, $due->minus($sum), 'Already due on the order');
        }

        return $lines;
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
