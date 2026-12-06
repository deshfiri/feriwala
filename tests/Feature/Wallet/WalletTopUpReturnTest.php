<?php

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Models\User;
use App\Notifications\Billing\PaymentReceived;
use App\Support\Money\Money;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Coming back from the payment provider after a wallet top-up (§24, §26.4).
 *
 * The return used to treat every payment as the activation payment: a trading
 * Partner who had just topped up was sent to the onboarding checklist, or to
 * the activation checkout (which sends them on to packages), and told nothing
 * about the money. A top-up now lands on its own result page, which reads the
 * payment itself, and the bell says the wallet was topped up.
 */

beforeEach(function () {
    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->wallet = app(OpenWallet::class)->handle($this->account);

    // The provider has nothing to add: a status lookup on return finds no payment.
    Http::fake(['*' => Http::response(['status' => 'FAILED'])]);
});

function topUpReturnPayment(PaymentStatus $status, PaymentPurpose $purpose = PaymentPurpose::WalletTopUp, ?int $accountId = null): Payment
{
    return Payment::create([
        'business_account_id' => $accountId ?? test()->account->id,
        'purpose' => $purpose,
        'status' => $status,
        'gateway' => 'sslcommerz',
        'amount' => Money::fromDecimal('2500.00'),
        'currency_code' => 'BDT',
    ]);
}

describe('the return', function () {
    it('lands a top-up the provider already confirmed on its result page, not on activation', function () {
        // The account's first-day activation payment, long settled...
        topUpReturnPayment(PaymentStatus::Paid, PaymentPurpose::Activation);
        // ...and the top-up the IPN settled before the browser got back.
        $topUp = topUpReturnPayment(PaymentStatus::Paid);

        $this->actingAs($this->account->owner)
            ->get(route('checkout.return'))
            ->assertRedirect(route('wallet.top-up.result', ['payment' => $topUp->public_id, 'outcome' => 'paid']));
    });

    it('says it is still checking when the provider has not confirmed yet', function () {
        $topUp = topUpReturnPayment(PaymentStatus::Initiated);

        $this->actingAs($this->account->owner)
            ->get(route('checkout.return'))
            ->assertRedirect(route('wallet.top-up.result', ['payment' => $topUp->public_id, 'outcome' => 'checking']));
    });

    it('brings a cancelled or failed top-up back to its result page too, changing nothing', function (string $route, string $outcome) {
        $topUp = topUpReturnPayment(PaymentStatus::Initiated);

        $this->actingAs($this->account->owner)
            ->get(route($route))
            ->assertRedirect(route('wallet.top-up.result', ['payment' => $topUp->public_id, 'outcome' => $outcome]));

        expect($topUp->refresh()->status)->toBe(PaymentStatus::Initiated);
    })->with([
        'cancelled' => ['checkout.cancelled', 'cancelled'],
        'failed' => ['checkout.failed', 'failed'],
    ]);

    it('still sends an activation payment back to activation', function () {
        topUpReturnPayment(PaymentStatus::Paid, PaymentPurpose::Activation);

        $this->actingAs($this->account->owner)
            ->get(route('checkout.return'))
            ->assertRedirect(route('onboarding.status'));
    });
});

describe('the result page', function () {
    it('shows a paid top-up with the wallet as it stands now', function () {
        $topUp = topUpReturnPayment(PaymentStatus::Paid);

        $this->actingAs($this->account->owner)
            ->get(route('wallet.top-up.result', ['payment' => $topUp->public_id, 'outcome' => 'paid']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('wallet/top-up-result')
                ->where('payment.state', 'paid')
                ->where('payment.reference', $topUp->reference)
                ->where('payment.amount.amount', '2500.00')
                ->has('balances.usable'));
    });

    it('never calls a payment paid on the redirect\'s word', function () {
        $topUp = topUpReturnPayment(PaymentStatus::Initiated);

        $this->actingAs($this->account->owner)
            ->get(route('wallet.top-up.result', ['payment' => $topUp->public_id, 'outcome' => 'paid']))
            ->assertInertia(fn (Assert $page) => $page->where('payment.state', 'checking'));
    });

    it('tells a cancelled attempt from one still being confirmed', function () {
        $topUp = topUpReturnPayment(PaymentStatus::Initiated);

        $this->actingAs($this->account->owner)
            ->get(route('wallet.top-up.result', ['payment' => $topUp->public_id, 'outcome' => 'cancelled']))
            ->assertInertia(fn (Assert $page) => $page->where('payment.state', 'cancelled'));
    });

    it('finds only the account\'s own wallet payments', function () {
        $other = testBusinessAccount(AccountStatus::Active);
        $theirs = topUpReturnPayment(PaymentStatus::Paid, accountId: $other->id);
        $activation = topUpReturnPayment(PaymentStatus::Paid, PaymentPurpose::Activation);

        $this->actingAs($this->account->owner)
            ->get(route('wallet.top-up.result', ['payment' => $theirs->public_id]))
            ->assertNotFound();

        $this->actingAs($this->account->owner)
            ->get(route('wallet.top-up.result', ['payment' => $activation->public_id]))
            ->assertNotFound();
    });
});

describe('the notification', function () {
    it('tells the bell the wallet was topped up, and links to the result', function () {
        $topUp = topUpReturnPayment(PaymentStatus::Paid);
        /** @var User $owner */
        $owner = $this->account->owner;

        $owner->notifyNow(new PaymentReceived($topUp->reference, $topUp->amount, $topUp->purpose, $topUp->public_id), ['database']);

        $this->actingAs($owner)
            ->get(route('wallet.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('notifications.0.title', __('notification.events')['payment.received.wallet']['title'])
                ->where('notifications.0.href', route('wallet.top-up.result', $topUp->public_id)));
    });
});

it('shows a message a controller flashed as a toast', function () {
    $this->actingAs($this->account->owner)
        ->withSession(['success' => 'Saved.'])
        ->get(route('wallet.show'))
        ->assertInertia(fn (Assert $page) => $page->hasFlash('toast', ['type' => 'success', 'message' => 'Saved.']));
});
