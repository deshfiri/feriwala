<?php

use App\Support\Money\AmountInWords;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/*
 * The total in words under an invoice's figures: Taka in thousands, lakhs and
 * crores, as Bangladesh writes it; other currencies the international way.
 */

it('writes an amount in words', function (string $amount, Currency $currency, string $words) {
    expect(AmountInWords::for(Money::fromDecimal($amount, $currency)))->toBe($words);
})->with([
    ['49500.00', Currency::BDT, 'Forty-Nine Thousand Five Hundred Taka Only'],
    ['2010.00', Currency::BDT, 'Two Thousand Ten Taka Only'],
    ['0.00', Currency::BDT, 'Zero Taka Only'],
    ['0.50', Currency::BDT, 'Zero Taka and Fifty Paisa Only'],
    ['149500.50', Currency::BDT, 'One Lakh Forty-Nine Thousand Five Hundred Taka and Fifty Paisa Only'],
    ['25000000.00', Currency::BDT, 'Two Crore Fifty Lakh Taka Only'],
    ['3000000000.00', Currency::BDT, 'Three Hundred Crore Taka Only'],
    ['1250000.00', Currency::USD, 'One Million Two Hundred Fifty Thousand Dollars Only'],
    ['19.99', Currency::GBP, 'Nineteen Pounds and Ninety-Nine Pence Only'],
    ['-115.00', Currency::BDT, 'Minus One Hundred Fifteen Taka Only'],
]);
