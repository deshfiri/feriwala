<?php

use App\Domain\Billing\Data\QuoteLine;
use App\Domain\Billing\Data\SplitPaymentQuote;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Tax\Data\TaxBreakdown;
use App\Domain\Tax\Data\TaxCharge;
use App\Domain\Tax\Enums\TaxMode;
use App\Domain\Wholesale\Data\WholesalePaymentQuote;
use App\Support\Money\Currency;
use App\Support\Money\Money;

function splitQuoteTaka(string $amount): Money
{
    return Money::fromDecimal($amount, Currency::BDT);
}

/**
 * Two kettles and a fan, a coupon, delivery, 5% VAT added on the goods and a 1.5%
 * Platform fee on them: 3,000 + 1,333.33 − 200 + 120 + 206.67 + 62.00 = 4,522.00.
 */
function splitQuoteWhole(): WholesalePaymentQuote
{
    return new WholesalePaymentQuote(
        lines: [
            new QuoteLine(AllocationType::WholesaleGoods, splitQuoteTaka('3000.00'), 'Kettle × 2'),
            new QuoteLine(AllocationType::WholesaleGoods, splitQuoteTaka('1333.33'), 'Fan × 1'),
            new QuoteLine(AllocationType::Discount, splitQuoteTaka('200.00'), 'Coupon SAVE'),
            new QuoteLine(AllocationType::DeliveryCharge, splitQuoteTaka('120.00')),
            new QuoteLine(AllocationType::Tax, splitQuoteTaka('206.67')),
            new QuoteLine(AllocationType::PlatformFee, splitQuoteTaka('62.00'), 'Platform fee (1.5%)'),
        ],
        currency: Currency::BDT,
        tax: TaxBreakdown::of([
            new TaxCharge('VAT5', 'VAT 5%', 500, TaxMode::Exclusive, splitQuoteTaka('4133.33'), splitQuoteTaka('206.67')),
        ], Currency::BDT),
    );
}

/**
 * @param  list<QuoteLine>  $lines
 */
function splitQuoteSum(array $lines, AllocationType $type): Money
{
    return array_reduce($lines, fn (Money $sum, QuoteLine $line) => $line->type === $type ? $sum->plus($line->amount) : $sum, splitQuoteTaka('0.00'));
}

it('shares every line, the discount and the tax per rate, so each part adds up and the two carry the whole once', function () {
    $whole = splitQuoteWhole();
    ['online' => $online, 'wallet' => $wallet] = SplitPaymentQuote::share($whole, splitQuoteTaka('1234.56'));

    expect($whole->total()->toDecimal())->toBe('4522.00')
        ->and($wallet->total()->toDecimal())->toBe('1234.56')
        ->and($online->total()->toDecimal())->toBe('3287.44');

    foreach ([AllocationType::WholesaleGoods, AllocationType::Discount, AllocationType::DeliveryCharge, AllocationType::Tax, AllocationType::PlatformFee] as $type) {
        expect(splitQuoteSum($online->paymentLines(), $type)->plus(splitQuoteSum($wallet->paymentLines(), $type))->toDecimal())
            ->toBe(splitQuoteSum($whole->paymentLines(), $type)->toDecimal());
    }

    // Each part's rates come to its own Tax line, and together to the whole.
    foreach ([$online, $wallet] as $part) {
        expect($part->taxBreakdown()->total()->toDecimal())->toBe(splitQuoteSum($part->paymentLines(), AllocationType::Tax)->toDecimal());
    }

    expect($online->taxBreakdown()->taxableTotal()->plus($wallet->taxBreakdown()->taxableTotal())->toDecimal())->toBe('4133.33')
        ->and($online->revenue()->plus($wallet->revenue())->toDecimal())->toBe($whole->revenue()->toDecimal());
});

it('refuses a split where the wallet pays nothing or everything', function (string $fromWallet) {
    SplitPaymentQuote::share(splitQuoteWhole(), splitQuoteTaka($fromWallet));
})->with(['0.00', '4522.00', '5000.00'])->throws(InvalidArgumentException::class);
