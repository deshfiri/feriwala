<?php

use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\ExpireUnpaidPayments;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Package\Data\SubscriptionTerms;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\WalletService;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Paying for a move up from the wallet, or part from it and the rest online
 * (D139, on D138's way of setting money aside). The wallet's money is taken
 * once, set aside while the payer is at the gateway, and given back when the
 * online payment does not come.
 */

beforeEach(function () {
    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    // The gateway opens a session; its confirmation answers with the amount asked.
    $this->validation = new ArrayObject(['status' => 'VALID', 'currency_type' => 'BDT']);

    Http::fake(function (ClientRequest $request) {
        if (str_contains($request->url(), 'gwprocess')) {
            return Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']);
        }

        return Http::response($this->validation->getArrayCopy());
    });

    $this->small = packageWalletPackage('Banij Pro', '49500.00');
    $this->large = packageWalletPackage('Banij Enterprise', '99500.00');

    $this->account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    $this->term = UserPackage::create([
        'business_account_id' => $this->account->id,
        'package_id' => $this->small->id,
        'status' => UserPackageStatus::Active,
        'source' => SubscriptionSource::Purchase,
        'started_at' => now()->subMonth(),
        'expires_at' => null,
        'paid_fee' => $this->small->fee,
        'currency_code' => 'BDT',
        'terms' => SubscriptionTerms::capture($this->small->load(['features', 'charges']))->toArray(),
        'terms_captured_at' => now(),
    ]);
    $this->account->forceFill(['current_user_package_id' => $this->term->id])->save();
    testBillingAddress($this->account);
});

function packageWalletPackage(string $name, string $fee): Package
{
    return Package::create([
        'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
        'name' => $name,
        'fee' => Money::fromDecimal($fee, Currency::BDT),
        'currency_code' => 'BDT',
        'validity_days' => null,
        'grace_period_days' => 0,
        'required_deposit' => Money::zero(Currency::BDT),
        'minimum_balance' => Money::zero(Currency::BDT),
        'is_active' => true,
        'is_public' => true,
    ])->refresh()->load(['features', 'charges']);
}

/** Money in the wallet, as platform credit. */
function packageWalletFunded(string $amount): Wallet
{
    $wallet = app(OpenWallet::class)->handle(test()->account);

    app(WalletService::class)->credit($wallet, LedgerTransactionType::TopUpCredit, Money::fromDecimal($amount, Currency::BDT), new PostingContext(
        source: 'test',
        description: 'Funding',
        idempotencyKey: 'fund:'.$wallet->id.':'.$amount,
    ));

    return $wallet->refresh();
}

/** What the upgrade's checkout asks for. */
function packageWalletTotal(): string
{
    $total = null;

    test()->actingAs(test()->account->owner)
        ->get(route('subscription.change.checkout', test()->large))
        ->assertInertia(function (Assert $page) use (&$total) {
            $total = $page->toArray()['props']['quote']['total']['amount'];
        });

    return (string) $total;
}

/** The gateway's notification that the online payment was made. */
function packageWalletNotify(Payment $payment): void
{
    test()->validation['currency_amount'] = $payment->amount->toDecimal();
    $fields = ['tran_id' => $payment->reference, 'val_id' => 'val-1', 'status' => 'VALID'];
    $signed = [...$fields, 'store_passwd' => md5('pass')];
    ksort($signed);

    test()->post(route('webhooks.payment', 'sslcommerz'), $fields + [
        'verify_key' => 'tran_id,val_id,status',
        'verify_sign' => md5(implode('&', array_map(fn (string $key, string $value) => $key.'='.$value, array_keys($signed), $signed))),
    ]);
}

function packageWalletChange(): ?UserPackage
{
    return UserPackage::query()
        ->where('business_account_id', test()->account->id)
        ->where('source', SubscriptionSource::Upgrade)
        ->latest('id')
        ->first();
}

describe('the checkout', function () {
    it('offers the wallet for the whole price when it can pay it', function () {
        packageWalletFunded('200000.00');

        $this->actingAs($this->account->owner)
            ->get(route('subscription.change.checkout', $this->large))
            ->assertInertia(fn (Assert $page) => $page
                ->where('wallet.name', 'wallet')
                ->where('wallet.sufficient', true)
                ->where('wallet_part', null));
    });

    it('offers part of a short wallet, with the rest online', function () {
        packageWalletFunded('10000.00');
        $total = packageWalletTotal();

        $this->actingAs($this->account->owner)
            ->get(route('subscription.change.checkout', $this->large))
            ->assertInertia(fn (Assert $page) => $page
                ->where('wallet.sufficient', false)
                ->where('wallet_part.wallet.amount', '10000.00')
                ->where('wallet_part.online.amount', bcsub($total, '10000.00', 2)));
    });
});

describe('paying from the wallet', function () {
    it('takes the whole price once and moves the account up at once', function () {
        $wallet = packageWalletFunded('200000.00');
        $total = packageWalletTotal();

        $this->actingAs($this->account->owner)
            ->post(route('subscription.change.store'), ['package' => $this->large->slug, 'gateway' => 'wallet'])
            ->assertRedirect(route('subscription.show'));

        $payment = Payment::query()->where('business_account_id', $this->account->id)->sole();

        expect($payment->status)->toBe(PaymentStatus::Paid)
            ->and($payment->gateway)->toBe('wallet')
            ->and($payment->amount->toDecimal())->toBe($total)
            ->and(packageWalletChange()?->status)->toBe(UserPackageStatus::Active)
            ->and($this->term->fresh()->status)->toBe(UserPackageStatus::Cancelled)
            ->and($wallet->fresh()->usableBalance()->toDecimal())->toBe(bcsub('200000.00', $total, 2));

        Http::assertNothingSent();
    });

    it('is the owner\'s to spend, not a staff member\'s', function () {
        $wallet = packageWalletFunded('200000.00');
        $member = User::factory()->staffOf($this->account, AccountRole::Manager)->create();

        $this->actingAs($member)
            ->post(route('subscription.change.store'), ['package' => $this->large->slug, 'gateway' => 'wallet'])
            ->assertForbidden();

        $this->actingAs($member)
            ->post(route('subscription.change.store'), ['package' => $this->large->slug, 'gateway' => 'sslcommerz', 'wallet_part' => '10.00'])
            ->assertForbidden();

        expect(Payment::query()->count())->toBe(0)
            ->and($wallet->fresh()->usableBalance()->toDecimal())->toBe('200000.00');
    });

    it('refuses a wallet that cannot pay it all, and opens nothing', function () {
        $wallet = packageWalletFunded('100.00');

        $this->actingAs($this->account->owner)
            ->post(route('subscription.change.store'), ['package' => $this->large->slug, 'gateway' => 'wallet'])
            ->assertSessionHasErrors('gateway');

        expect(packageWalletChange())->toBeNull()
            ->and(Payment::query()->count())->toBe(0)
            ->and($wallet->fresh()->usableBalance()->toDecimal())->toBe('100.00');
    });
});

describe('part from the wallet, the rest online', function () {
    it('sets the wallet part aside and sends only the rest to the gateway', function () {
        $wallet = packageWalletFunded('10000.00');
        $total = packageWalletTotal();

        $this->actingAs($this->account->owner)
            ->post(route('subscription.change.store'), ['package' => $this->large->slug, 'gateway' => 'sslcommerz', 'wallet_part' => '10000.00']);

        $online = Payment::query()->whereNull('wallet_part_of_payment_id')->sole();
        $part = Payment::query()->whereNotNull('wallet_part_of_payment_id')->sole();

        expect($online->amount->toDecimal())->toBe(bcsub($total, '10000.00', 2))
            ->and($part->amount->toDecimal())->toBe('10000.00')
            ->and($part->status)->toBe(PaymentStatus::Draft)
            // Set aside: it cannot be spent twice while the payer is at the gateway.
            ->and($wallet->fresh()->usableBalance()->toDecimal())->toBe('0.00');
    });

    it('spends the wallet part and moves the account up when the gateway confirms', function () {
        $wallet = packageWalletFunded('10000.00');
        packageWalletTotal();

        $this->actingAs($this->account->owner)
            ->post(route('subscription.change.store'), ['package' => $this->large->slug, 'gateway' => 'sslcommerz', 'wallet_part' => '10000.00']);

        packageWalletNotify(Payment::query()->whereNull('wallet_part_of_payment_id')->sole());

        expect(Payment::query()->whereNotNull('wallet_part_of_payment_id')->sole()->status)->toBe(PaymentStatus::Paid)
            ->and(packageWalletChange()?->status)->toBe(UserPackageStatus::Active)
            ->and($wallet->fresh()->usableBalance()->toDecimal())->toBe('0.00')
            ->and(Payment::query()->whereNotNull('wallet_part_of_payment_id')->sole()->settled_amount?->toDecimal())->toBe('10000.00');
    });

    it('gives the wallet part back when the online payment runs out of time', function () {
        $wallet = packageWalletFunded('10000.00');
        packageWalletTotal();

        $this->actingAs($this->account->owner)
            ->post(route('subscription.change.store'), ['package' => $this->large->slug, 'gateway' => 'sslcommerz', 'wallet_part' => '10000.00']);

        $this->travel(3)->days();
        app(ExpireUnpaidPayments::class)->handle();

        expect(Payment::query()->whereNull('wallet_part_of_payment_id')->sole()->status)->toBe(PaymentStatus::Cancelled)
            ->and(Payment::query()->whereNotNull('wallet_part_of_payment_id')->sole()->status)->toBe(PaymentStatus::Cancelled)
            ->and($wallet->fresh()->usableBalance()->toDecimal())->toBe('10000.00');
    });

    it('gives the last attempt\'s wallet part back when the account chooses again', function () {
        $wallet = packageWalletFunded('10000.00');
        packageWalletTotal();

        $this->actingAs($this->account->owner)
            ->post(route('subscription.change.store'), ['package' => $this->large->slug, 'gateway' => 'sslcommerz', 'wallet_part' => '10000.00']);
        $this->actingAs($this->account->owner)
            ->post(route('subscription.change.store'), ['package' => $this->large->slug, 'gateway' => 'sslcommerz', 'wallet_part' => '10000.00']);

        expect(Payment::query()->whereNotNull('wallet_part_of_payment_id')->where('status', PaymentStatus::Cancelled)->count())->toBe(1)
            ->and(Payment::query()->whereNotNull('wallet_part_of_payment_id')->where('status', PaymentStatus::Draft)->count())->toBe(1)
            // Only the newest attempt's part is set aside.
            ->and($wallet->fresh()->usableBalance()->toDecimal())->toBe('0.00');
    });

    it('refuses a part that is not what the wallet can spend now', function () {
        packageWalletFunded('10000.00');

        $this->actingAs($this->account->owner)
            ->post(route('subscription.change.store'), ['package' => $this->large->slug, 'gateway' => 'sslcommerz', 'wallet_part' => '12000.00'])
            ->assertSessionHasErrors('wallet_part');

        expect(packageWalletChange())->toBeNull()
            ->and(Payment::query()->count())->toBe(0);
    });
});
