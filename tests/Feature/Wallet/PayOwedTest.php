<?php

use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Models\Payment;
use App\Domain\Order\Actions\PartnerPayables;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerPayable;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Events\WalletCredited;
use App\Domain\Wallet\WalletService;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * "Pay now" on what is owed to Banij (owner, 2026-12-18): in the wallet only,
 * never on the dashboard. The wallet pays first, as far as it can; what is
 * left goes straight to the online payment as a top-up, taken for what is
 * owed the moment it arrives.
 */

beforeEach(function () {
    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    Http::fake(['*' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://sandbox.example/redirect'])]);

    $this->account = testBusinessAccount(AccountStatus::Active);
    testBillingAddress($this->account);
    $this->wallet = app(OpenWallet::class)->handle($this->account);
});

/** A loss of `$amount` the empty wallet could not pay when it was raised. */
function payOwedLoss(string $amount): PartnerPayable
{
    return app(PartnerPayables::class)->raise(
        Order::factory()->create(['business_account_id' => test()->account->id]),
        Money::fromDecimal($amount, Currency::BDT),
        ['lines' => []],
    );
}

/** Payments into the wallet: what Pay now opens (an order brings its own). */
function payOwedTopUps(): Builder
{
    return Payment::query()->whereIn('purpose', [PaymentPurpose::WalletTopUp->value, PaymentPurpose::WalletDeposit->value]);
}

/** Money lands in the wallet without the recovery that a credit sets off. */
function payOwedFund(string $amount): void
{
    Event::fakeFor(fn () => app(WalletService::class)->credit(
        test()->wallet->refresh(),
        LedgerTransactionType::TopUpCredit,
        Money::fromDecimal($amount, Currency::BDT),
        new PostingContext(source: 'test', description: 'Money arrives', idempotencyKey: 'pay-owed-fund-'.Str::random(8)),
    ), [WalletCredited::class]);
}

it('pays all of it from the wallet when the wallet has it, and opens no payment', function () {
    $payable = payOwedLoss('120.70');
    payOwedFund('500.00');

    $this->actingAs($this->account->owner)
        ->from(route('wallet.show'))
        ->post(route('wallet.owed.pay'))
        ->assertRedirect(route('wallet.show'));

    expect($payable->refresh()->remaining()->toDecimal())->toBe('0.00')
        ->and($this->wallet->refresh()->total->toDecimal())->toBe('379.30')
        ->and(payOwedTopUps()->count())->toBe(0);
});

it('takes what the wallet has, then sends the rest straight to the online payment', function () {
    $payable = payOwedLoss('120.70');
    payOwedFund('20.70');

    $this->actingAs($this->account->owner)
        ->post(route('wallet.owed.pay'))
        ->assertRedirect('https://sandbox.example/redirect');

    $payment = payOwedTopUps()->sole();

    expect($payable->refresh()->remaining()->toDecimal())->toBe('100.00')
        ->and($payment->purpose)->toBe(PaymentPurpose::WalletTopUp)
        ->and($payment->business_account_id)->toBe($this->account->id)
        ->and($payment->gateway)->toBe('sslcommerz');
});

it('asks for the billing address the first time, then goes straight to the payment and keeps it', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    app(OpenWallet::class)->handle($account);
    app(PartnerPayables::class)->raise(Order::factory()->create(['business_account_id' => $account->id]), Money::fromDecimal('50.00', Currency::BDT), ['lines' => []]);

    // The wallet says the Pay now box must ask for it.
    $this->actingAs($account->owner)->get(route('wallet.show'))
        ->assertInertia(fn (Assert $page) => $page->whereNot('owed_now.payer_address', null));

    $this->actingAs($account->owner)
        ->post(route('wallet.owed.pay'))
        ->assertSessionHasErrors(['address.line_1', 'address.area_id']);
    expect(payOwedTopUps()->count())->toBe(0);

    $this->actingAs($account->owner)
        ->post(route('wallet.owed.pay'), ['address' => ['line_1' => 'House 4, Road 7', 'area_id' => testBillingArea()->area_key]])
        ->assertRedirect('https://sandbox.example/redirect');

    expect(payOwedTopUps()->count())->toBe(1);
    $this->actingAs($account->owner)->get(route('wallet.show'))
        ->assertInertia(fn (Assert $page) => $page->where('owed_now.payer_address', null));
});

it('says so when nothing is owed', function () {
    $this->actingAs($this->account->owner)
        ->from(route('wallet.show'))
        ->post(route('wallet.owed.pay'))
        ->assertRedirect(route('wallet.show'));

    expect(payOwedTopUps()->count())->toBe(0);
});

it('is only for people who may manage the account, who alone see the button', function () {
    payOwedLoss('120.70');
    $staff = User::factory()->staffOf($this->account, AccountRole::Staff)->create();

    $this->actingAs($staff)->post(route('wallet.owed.pay'))->assertForbidden();
    $this->actingAs($staff)->get(route('wallet.show'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('owed_now.amount.amount', '120.70')
            ->where('owed_now.pay_url', null));

    $this->actingAs($this->account->owner)->get(route('wallet.show'))
        ->assertInertia(fn (Assert $page) => $page->where('owed_now.pay_url', route('wallet.owed.pay')));
});
