<?php

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\CouponPurchase;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\Payment;
use App\Domain\Package\Actions\ApplyPackageTerms;
use App\Domain\Package\Actions\ManagePackageOffer;
use App\Domain\Package\Data\SubscriptionTerms;
use App\Domain\Package\Enums\SubscriptionSource;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Package\PackageChangePlanner;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * What a partner is shown and charged while a package is on offer (D156):
 * choosing, the checkout, paying, moving up, and the mobile app.
 */

beforeEach(function () {
    $settings = app(SettingsRepository::class);
    $settings->define('billing.registration_fee', 'billing', SettingType::Money, '0.00');
    $settings->define('billing.gateway_charge_percent', 'billing', SettingType::Decimal, '0');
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

    $this->pro = offerCheckoutPackage('Banij Pro', '50000.00', '25000.00');
    $this->account = testBusinessAccount(AccountStatus::PackageSelectionPending);
    testBillingAddress($this->account);
    $this->actingAs($this->account->owner);
});

/** A lifetime package, sold at `$offer` now when it is given. */
function offerCheckoutPackage(string $name, string $fee, ?string $offer = null): Package
{
    return Package::create([
        'name' => $name,
        'slug' => str($name)->slug()->toString(),
        'fee' => Money::fromDecimal($fee, Currency::BDT),
        ...($offer === null ? [] : [
            'offer_enabled' => true,
            'offer_registration_amount' => Money::fromDecimal($fee, Currency::BDT)->minus(Money::fromDecimal($offer, Currency::BDT)),
            'offer_upgrade_amount' => Money::fromDecimal($fee, Currency::BDT)->minus(Money::fromDecimal($offer, Currency::BDT)),
            'offer_starts_at' => now()->subDay(),
        ]),
    ])->refresh();
}

function offerCheckoutEnd(): void
{
    test()->pro->update(['offer_enabled' => false]);
}

function offerCheckoutChoose(): UserPackage
{
    test()->post(route('packages.select', test()->pro))->assertRedirect(route('checkout.show'));

    return UserPackage::query()->where('business_account_id', test()->account->id)->latest('id')->firstOrFail();
}

function offerCheckoutPay(?string $shown = null)
{
    return test()->post(route('checkout.pay'), array_filter(['gateway' => 'sslcommerz', 'shown_total' => $shown]));
}

function offerCheckoutLatest(): Payment
{
    return Payment::query()->with(['allocations', 'invoice.lines'])->latest('id')->firstOrFail();
}

/** The gateway's own confirmation that `$payment` was made. */
function offerCheckoutConfirm(Payment $payment): void
{
    test()->validation['currency_amount'] = $payment->amount->toDecimal();
    $fields = ['tran_id' => $payment->reference, 'val_id' => 'val-'.$payment->id, 'status' => 'VALID'];
    $signed = [...$fields, 'store_passwd' => md5('pass')];
    ksort($signed);

    test()->post(route('webhooks.payment', 'sslcommerz'), $fields + [
        'verify_key' => 'tran_id,val_id,status',
        'verify_sign' => md5(implode('&', array_map(fn (string $key, string $value) => $key.'='.$value, array_keys($signed), $signed))),
    ]);
}

/** An active account that holds `$package`, bought at today's price. */
function offerCheckoutHolder(Package $package): BusinessAccount
{
    $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    $term = UserPackage::create([
        'business_account_id' => $account->id,
        'package_id' => $package->id,
        'status' => UserPackageStatus::Active,
        'source' => SubscriptionSource::Purchase,
        'started_at' => now()->subMonth(),
        'paid_fee' => $package->price(CouponPurchase::Activation)->payable,
        'currency_code' => 'BDT',
        'terms' => SubscriptionTerms::capture($package->load(['features', 'charges']), $package->price(CouponPurchase::Activation)->payable)->toArray(),
        'terms_captured_at' => now(),
    ]);
    $account->forceFill(['current_user_package_id' => $term->id])->save();
    testBillingAddress($account);

    return $account->refresh();
}

/** @param array<string, mixed> $overrides */
function offerCheckoutCoupon(array $overrides = []): Coupon
{
    return Coupon::create([
        'code' => 'SAVE1000',
        'name' => 'Save 1000',
        'discount_type' => DiscountType::Fixed,
        'value' => 0,
        'amount' => Money::fromDecimal('1000.00', Currency::BDT),
        'currency_code' => 'BDT',
        'applies_to' => CouponScope::PackageFee,
        'purchases' => [CouponPurchase::Activation->value],
        'per_account_limit' => 1,
        'effective_from' => now()->subDay(),
        'is_active' => true,
        ...$overrides,
    ]);
}

describe('choosing a package', function () {
    it('shows the offer beside the regular price', function () {
        offerCheckoutPackage('Banij Wholesale', '990.00');

        $this->get(route('packages.index'))->assertInertia(fn (Assert $page) => $page
            ->where('packages.0.activation_total.formatted', '৳25,000.00')
            ->where('packages.0.offer.regular_total.formatted', '৳50,000.00')
            ->where('packages.0.offer.percent_off', 50)
            ->where('packages.0.offer.ends_label', null)
            ->where('packages.1.offer', null));
    });

    it('says when a limited offer ends', function () {
        $this->pro->update(['offer_ends_at' => '2030-01-15 23:59:00+06']);

        $this->get(route('packages.index'))->assertInertia(fn (Assert $page) => $page
            ->where('packages.0.offer.ends_label', '15 Jan 2030'));
    });

    it('counts the registration fee in both totals and in the percentage', function () {
        app(SettingsRepository::class)->set('billing.registration_fee', '1000.00');

        $this->get(route('packages.index'))->assertInertia(fn (Assert $page) => $page
            ->where('packages.0.activation_total.amount', '26000.00')
            ->where('packages.0.offer.regular_total.amount', '51000.00')
            ->where('packages.0.offer.percent_off', 49));
    });

    it('is recorded at the offer price, keeping the regular one', function () {
        $choice = offerCheckoutChoose();

        expect($choice->paid_fee->toDecimal())->toBe('25000.00')
            ->and($choice->terms()->fee->toDecimal())->toBe('50000.00')
            ->and($choice->terms()->soldAt()->toDecimal())->toBe('25000.00');
    });
});

describe('paying', function () {
    it('shows and charges the offer price, and the invoice says so for good', function () {
        offerCheckoutChoose();

        $this->get(route('checkout.show'))->assertInertia(fn (Assert $page) => $page
            ->where('quote.lines.0.amount.amount', '25000.00')
            ->where('quote.lines.0.regular.amount', '50000.00')
            ->where('quote.lines.0.percent_off', 50)
            ->where('quote.total.amount', '25000.00'));

        offerCheckoutPay('25000.00')->assertSessionHasNoErrors();
        offerCheckoutEnd();
        $this->pro->update(['fee' => Money::fromDecimal('70000.00', Currency::BDT)]);

        $payment = offerCheckoutLatest();

        expect($payment->amount->toDecimal())->toBe('25000.00')
            ->and($payment->allocations->sole()->description)->toBe('Banij Pro package (50% off, regular price ৳50,000.00)')
            ->and($payment->invoice->total->toDecimal())->toBe('25000.00');
    });

    it('takes no price from the browser', function () {
        offerCheckoutChoose();

        $this->post(route('checkout.pay'), ['gateway' => 'sslcommerz', 'amount' => '1.00', 'offer_price' => '1.00', 'fee' => '1.00', 'percent_off' => 99]);

        expect(offerCheckoutLatest()->amount->toDecimal())->toBe('25000.00');
    });

    it('asks again when the offer ended while the page was open', function () {
        $choice = offerCheckoutChoose();
        offerCheckoutEnd();

        offerCheckoutPay('25000.00')->assertSessionHasErrors('coupon');
        expect(Payment::query()->count())->toBe(0);

        offerCheckoutPay('50000.00')->assertSessionHasNoErrors();

        expect(offerCheckoutLatest()->amount->toDecimal())->toBe('50000.00')
            // What the account is recorded as buying is what it is charged.
            ->and($choice->refresh()->paid_fee->toDecimal())->toBe('50000.00')
            ->and($choice->terms()->offerFee)->toBeNull();
    });

    it('does not sell at an offer that ended through an unpaid payment opened during it', function () {
        offerCheckoutChoose();
        offerCheckoutPay();
        $during = offerCheckoutLatest();
        offerCheckoutEnd();
        offerCheckoutPay();

        expect($during->refresh()->status)->toBe(PaymentStatus::Cancelled)
            ->and(offerCheckoutLatest()->amount->toDecimal())->toBe('50000.00');
    });

    it('charges the offer when it starts after an unpaid attempt at the regular price', function () {
        offerCheckoutEnd();
        $choice = offerCheckoutChoose();
        offerCheckoutPay();
        $this->pro->update(['offer_enabled' => true]);
        offerCheckoutPay('25000.00')->assertSessionHasNoErrors();

        expect(offerCheckoutLatest()->amount->toDecimal())->toBe('25000.00')
            ->and($choice->refresh()->terms()->soldAt()->toDecimal())->toBe('25000.00');
    });

    it('honours a gateway page opened while the offer ran', function () {
        $choice = offerCheckoutChoose();
        offerCheckoutPay();
        offerCheckoutEnd();
        offerCheckoutConfirm(offerCheckoutLatest());

        expect(offerCheckoutLatest()->status)->toBe(PaymentStatus::Paid)
            ->and($choice->refresh()->paid_fee->toDecimal())->toBe('25000.00');
    });

    it('keeps one payment for a double submit', function () {
        offerCheckoutChoose();
        offerCheckoutPay();
        offerCheckoutPay();

        expect(Payment::query()->count())->toBe(1);
    });

    it('makes a new payment after one that failed, which can be paid', function () {
        offerCheckoutChoose();
        offerCheckoutPay();
        $failed = offerCheckoutLatest();
        $failed->transitionTo(PaymentStatus::Failed);
        $failed->save();

        offerCheckoutPay()->assertSessionHasNoErrors();
        offerCheckoutConfirm(offerCheckoutLatest());

        expect($failed->refresh()->status)->toBe(PaymentStatus::Failed)
            ->and(offerCheckoutLatest()->status)->toBe(PaymentStatus::Paid);
    });

    it('does not take a second payment while one at the old price is being confirmed', function () {
        offerCheckoutChoose();
        offerCheckoutPay();
        $payment = offerCheckoutLatest();
        $payment->transitionTo(PaymentStatus::Pending);
        $payment->save();
        offerCheckoutEnd();

        offerCheckoutPay()->assertSessionHasErrors('gateway');

        expect(Payment::query()->count())->toBe(1);
    });
});

describe('with a coupon', function () {
    it('comes off the offer price, never below the minimum selling price', function () {
        $this->pro->update(['minimum_price' => Money::fromDecimal('24500.00', Currency::BDT)]);
        offerCheckoutCoupon();
        offerCheckoutChoose();
        $this->post(route('checkout.coupon'), ['code' => 'SAVE1000']);

        $this->get(route('checkout.show'))->assertInertia(fn (Assert $page) => $page->where('quote.total.amount', '24500.00'));
    });

    it('is not lost by going back from the gateway and paying again', function () {
        $this->pro->update(['minimum_price' => Money::fromDecimal('20000.00', Currency::BDT)]);
        offerCheckoutCoupon();
        offerCheckoutChoose();
        $this->post(route('checkout.coupon'), ['code' => 'SAVE1000']);
        offerCheckoutPay();
        offerCheckoutPay();

        expect(Payment::query()->count())->toBe(1)
            ->and(offerCheckoutLatest()->amount->toDecimal())->toBe('24000.00');
    });

    it('can be used again when the offer ending closed the attempt that held it', function () {
        $this->pro->update(['minimum_price' => Money::fromDecimal('20000.00', Currency::BDT)]);
        offerCheckoutCoupon();
        offerCheckoutChoose();
        $this->post(route('checkout.coupon'), ['code' => 'SAVE1000']);
        offerCheckoutPay();
        offerCheckoutEnd();
        offerCheckoutPay();

        expect(offerCheckoutLatest()->amount->toDecimal())->toBe('49000.00');
    });
});

describe('moving up', function () {
    beforeEach(function () {
        $this->small = offerCheckoutPackage('Banij Wholesale', '990.00');
    });

    it('takes the offer off what is left to pay after the credit', function () {
        $holder = offerCheckoutHolder($this->small);
        $this->pro->update(['offer_upgrade_amount' => null, 'offer_upgrade_percent' => '50']);
        $this->actingAs($holder->owner);

        $this->get(route('subscription.change.index'))->assertInertia(fn (Assert $page) => $page
            ->where('options.0.payable.amount', '24505.00')
            ->where('options.0.regular_payable.amount', '49010.00')
            ->where('options.0.offer.percent_off', 50));

        $this->post(route('subscription.change.store'), ['package' => $this->pro->slug, 'gateway' => 'sslcommerz', 'shown_total' => '24505.00'])
            ->assertSessionHasNoErrors();

        $change = UserPackage::query()->where('business_account_id', $holder->id)->latest('id')->first();
        $lines = offerCheckoutLatest()->allocations->map(fn ($line) => [$line->type, $line->amount->toDecimal(), $line->description])->all();

        expect(offerCheckoutLatest()->amount->toDecimal())->toBe('24505.00')
            ->and($lines)->toEqualCanonicalizing([
                [AllocationType::PackageFee, '50000.00', __('package.change.line', ['package' => 'Banij Pro'])],
                [AllocationType::Discount, '990.00', __('package.change.credit')],
                [AllocationType::Discount, '24505.00', 'Offer, 50% off'],
            ])
            ->and($change->paid_fee->toDecimal())->toBe('24505.00')
            // What the next move up gives back: the 990 held and the 24,505 paid.
            ->and($change->terms()->soldAt()->toDecimal())->toBe('25495.00');
    });

    it('asks again when the offer ended while the page was open', function () {
        $this->actingAs(offerCheckoutHolder($this->small)->owner);
        offerCheckoutEnd();

        $this->post(route('subscription.change.store'), ['package' => $this->pro->slug, 'gateway' => 'sslcommerz', 'shown_total' => '24010.00'])
            ->assertSessionHasErrors('coupon');

        expect(Payment::query()->count())->toBe(0);
    });

    it('gives back only what a package bought on offer cost', function () {
        $enterprise = offerCheckoutPackage('Banij Enterprise', '100000.00');
        $holder = offerCheckoutHolder($this->pro);
        offerCheckoutEnd();

        $plan = app(PackageChangePlanner::class)->plan($holder->currentPackage, $enterprise);

        expect($plan->credit->toDecimal())->toBe('25000.00')
            ->and($plan->payable()->toDecimal())->toBe('75000.00');
    });

    it('is never free, however low the offer price of the bigger package', function (string $kind, string $off, string $payable) {
        offerCheckoutEnd();
        $holder = offerCheckoutHolder($this->pro);
        $enterprise = offerCheckoutPackage('Banij Enterprise', '100000.00', '40000.00');
        $enterprise->update([
            'offer_upgrade_percent' => $kind === 'percent' ? $off : null,
            'offer_upgrade_amount' => $kind === 'amount' ? Money::fromDecimal($off, Currency::BDT) : null,
        ]);

        $plan = app(PackageChangePlanner::class)->plan($holder->currentPackage, $enterprise);

        expect($plan->isUpgrade())->toBeTrue()
            ->and($plan->payable()->toDecimal())->toBe($payable);
    })->with([
        'a percentage comes off the 50,000 between them' => ['percent', '60', '20000.00'],
        'the biggest percentage still leaves some' => ['percent', '99.99', '5.00'],
        'an amount smaller than the difference' => ['amount', '49000.00', '1000.00'],
        'an amount as big as the difference is not used' => ['amount', '50000.00', '50000.00'],
        'an amount bigger than the difference is not used' => ['amount', '60000.00', '50000.00'],
    ]);

    it('takes no coupon that would leave nothing to pay', function (string $off, bool $accepted, string $total) {
        $this->pro->update(['minimum_price' => Money::zero(Currency::BDT)]);
        offerCheckoutCoupon(['code' => 'UPGRADE', 'purchases' => [CouponPurchase::Upgrade->value], 'amount' => Money::fromDecimal($off, Currency::BDT)]);
        $holder = offerCheckoutHolder($this->small);

        $this->actingAs($holder->owner)->post(route('subscription.change.coupon'), ['code' => 'UPGRADE']);
        $this->get(route('subscription.change.index'))->assertInertia(fn (Assert $page) => $page
            ->where('options.0.coupon.accepted', $accepted)
            ->where('options.0.quote.total.amount', $total));

        Sanctum::actingAs($holder->owner);
        $this->getJson(route('mobile.v1.packages.subscription.change.index', ['coupon' => 'UPGRADE']))
            ->assertJsonPath('options.0.coupon.accepted', $accepted)
            ->assertJsonPath('options.0.quote.total.amount', $total);
    })->with([
        'smaller than what is owed' => ['24000.00', true, '10.00'],
        'all of what is owed' => ['24010.00', false, '24010.00'],
        'more than what is owed' => ['90000.00', false, '24010.00'],
    ]);
});

describe('who it is for', function () {
    beforeEach(function () {
        $this->small = offerCheckoutPackage('Banij Wholesale', '990.00');
        $this->holder = offerCheckoutHolder($this->small);
    });

    it('is shown to and charged for the purchases it covers, and no other', function (array $columns, string $new, string $up) {
        $this->pro->update($columns);
        $onOffer = fn (string $total, string $regular) => $total !== $regular;

        // A new partner: the card, the choice, and the payment.
        $this->get(route('packages.index'))->assertInertia(fn (Assert $page) => $page
            ->where('packages.0.activation_total.amount', $new)
            ->where('packages.0.offer', fn ($offer) => ($offer !== null) === $onOffer($new, '50000.00')));
        expect(offerCheckoutChoose()->paid_fee->toDecimal())->toBe($new);
        offerCheckoutPay($new)->assertSessionHasNoErrors();
        expect(offerCheckoutLatest()->amount->toDecimal())->toBe($new);

        // A partner moving up: the card, and the payment.
        $this->actingAs($this->holder->owner);
        $this->get(route('subscription.change.index'))->assertInertia(fn (Assert $page) => $page
            ->where('options.0.payable.amount', $up)
            ->where('options.0.offer', fn ($offer) => ($offer !== null) === $onOffer($up, '49010.00')));
        $this->post(route('subscription.change.store'), ['package' => $this->pro->slug, 'gateway' => 'sslcommerz', 'shown_total' => $up])
            ->assertSessionHasNoErrors();
        expect(offerCheckoutLatest()->amount->toDecimal())->toBe($up);
    })->with([
        'both' => [[], '25000.00', '24010.00'],
        'new registrations only' => [['offer_upgrade_amount' => null], '25000.00', '49010.00'],
        'upgrades only' => [['offer_registration_amount' => null], '50000.00', '24010.00'],
        'a figure of its own for upgrades' => [['offer_upgrade_amount' => null, 'offer_upgrade_percent' => '20'], '25000.00', '39208.00'],
    ]);

    it('holds in the mobile app too', function () {
        $this->pro->update(['offer_registration_amount' => null]);

        Sanctum::actingAs($this->account->owner);
        $this->getJson(route('mobile.v1.packages.index'))
            ->assertJsonPath('data.0.offer', null)
            ->assertJsonPath('data.0.activation_total.amount', '50000.00');

        Sanctum::actingAs($this->holder->owner);
        $this->getJson(route('mobile.v1.packages.subscription.change.index'))
            ->assertJsonPath('options.0.offer.percent_off', 51)
            ->assertJsonPath('options.0.regular_payable.amount', '49010.00');
    });
});

describe('what is already bought', function () {
    it('does not change when an offer is set, changed or ended', function () {
        offerCheckoutEnd();
        $holder = offerCheckoutHolder($this->pro);
        $before = $holder->currentPackage->getRawOriginal();
        offerCheckoutChoose();
        offerCheckoutPay();
        $payment = offerCheckoutLatest();
        $invoice = $payment->invoice->getRawOriginal();
        offerCheckoutConfirm($payment);

        $this->pro->update(['offer_enabled' => true, 'fee' => Money::fromDecimal('60000.00', Currency::BDT)]);
        app(ManagePackageOffer::class)->end($this->pro, User::factory()->staff()->create());

        expect($holder->currentPackage()->first()->getRawOriginal())->toEqual($before)
            ->and($payment->refresh()->amount->toDecimal())->toBe('50000.00')
            ->and($payment->invoice()->first()->getRawOriginal())->toEqual($invoice);
    });

    it('keeps the price each partner paid when a package\'s new terms are applied', function () {
        $onOffer = offerCheckoutHolder($this->pro)->currentPackage;
        offerCheckoutEnd();
        $regular = offerCheckoutHolder($this->pro)->currentPackage;
        $this->pro->update(['offer_enabled' => true, 'offer_registration_amount' => Money::fromDecimal('40000.00', Currency::BDT)]);

        app(ApplyPackageTerms::class)->apply($this->pro);

        expect($onOffer->refresh()->terms()->soldAt()->toDecimal())->toBe('25000.00')
            ->and($regular->refresh()->terms()->offerFee)->toBeNull();
    });
});

describe('the mobile app', function () {
    it('gets the offer with the package, and the total with it taken off', function () {
        Sanctum::actingAs($this->account->owner);

        $this->getJson(route('mobile.v1.packages.index'))
            ->assertOk()
            ->assertJsonPath('data.0.fee.amount', '50000.00')
            ->assertJsonPath('data.0.offer.price.amount', '25000.00')
            ->assertJsonPath('data.0.offer.percent_off', 50)
            ->assertJsonPath('data.0.activation_total.amount', '25000.00');
    });

    it('pays the offer price, and is asked again once it has ended', function () {
        offerCheckoutChoose();
        Sanctum::actingAs($this->account->owner);
        $pay = fn (string $shown) => $this->postJson(route('mobile.v1.activation.checkout.pay'), ['gateway' => 'sslcommerz', 'shown_total' => $shown]);

        $this->getJson(route('mobile.v1.activation.checkout.show'))->assertJsonPath('data.quote.lines.0.regular.amount', '50000.00');
        $pay('25000.00')->assertOk();
        expect(offerCheckoutLatest()->amount->toDecimal())->toBe('25000.00');

        offerCheckoutEnd();
        $pay('25000.00')->assertUnprocessable()->assertJsonValidationErrors('coupon');
        $pay('50000.00')->assertOk();
        expect(offerCheckoutLatest()->amount->toDecimal())->toBe('50000.00');
    });
});
