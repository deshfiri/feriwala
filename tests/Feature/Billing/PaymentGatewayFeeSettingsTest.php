<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\PaymentGatewayFee;
use App\Domain\Wallet\Actions\CreditSettledPayment;
use App\Domain\Wallet\Actions\RecordTopUpPayment;
use App\Domain\Wallet\Data\TopUpPlan;
use App\Domain\Website\Models\Website;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The payment gateway fee (D54): its rate and the top-up switch, set by
 * Banij's administrator; who covers it on a storefront's online orders, set
 * by the Partner; and what a top-up costs and credits either way.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
});

function gatewayFeeTopUp(BusinessAccount $account, string $amount): Payment
{
    $money = Money::fromDecimal($amount, Currency::BDT);

    return app(RecordTopUpPayment::class)->handle($account, new TopUpPlan(
        amount: $money,
        toObligation: Money::zero(Currency::BDT),
        toUsable: $money,
        minimum: Money::fromDecimal('1.00', Currency::BDT),
        purpose: PaymentPurpose::WalletTopUp,
    ));
}

describe('the rate and the top-up switch', function () {
    it('starts at 3%, with Partners paying it on top-ups', function () {
        $fee = app(PaymentGatewayFee::class);

        expect($fee->percent())->toBe('3.00')
            ->and($fee->topUpPartnerPays())->toBeTrue();

        $this->actingAs($this->admin)->get(route('admin.gateways.switches'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('gateway_fee.percent', '3.00')
                ->where('gateway_fee.topup_partner_pays', true)
                // Worked examples at the current rate, for the card to show.
                ->where('gateway_fee.examples.topup.partner_pays.amount', '10300.00')
                ->where('gateway_fee.examples.order.customer_pays.customer.amount', '1030.00')
                ->where('gateway_fee.examples.order.partner_pays.partner.amount', '970.00'));
    });

    it('lets an administrator change both, and records who did', function () {
        $this->actingAs($this->admin)
            ->put(route('admin.gateways.fee.update'), ['percent' => '2.5', 'topup_partner_pays' => '0'])
            ->assertSessionHasNoErrors();

        $fee = app(PaymentGatewayFee::class);

        expect($fee->percent())->toBe('2.50')
            ->and($fee->topUpPartnerPays())->toBeFalse()
            ->and(AuditLog::query()->where('action', 'payment.gateway_fee_updated')->sole()->actor_id)->toBe($this->admin->id);
    });

    it('refuses a rate out of range, and staff who may not manage gateways', function () {
        $this->actingAs($this->admin)
            ->put(route('admin.gateways.fee.update'), ['percent' => '25', 'topup_partner_pays' => '1'])
            ->assertSessionHasErrors('percent');

        $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
            ->put(route('admin.gateways.fee.update'), ['percent' => '1', 'topup_partner_pays' => '1'])
            ->assertForbidden();

        expect(app(PaymentGatewayFee::class)->percent())->toBe('3.00');
    });
});

describe('who covers it on a storefront', function () {
    it('is the Partner by default, and the Partner may hand it to the customer', function () {
        $account = testBusinessAccount(AccountStatus::Active);
        $website = Website::factory()->forAccount($account)->active()->create();

        expect(PaymentGatewayFee::customerPays($website))->toBeFalse();

        $this->actingAs($account->owner)
            ->put(route('websites.settings.gateway-fee.update', $website->public_id), ['customer_pays' => '1'])
            ->assertSessionHasNoErrors();

        expect(PaymentGatewayFee::customerPays($website->refresh()))->toBeTrue()
            ->and(AuditLog::query()->where('action', 'website.gateway_fee_payer_changed')->count())->toBe(1);
    });

    it('is never another business\'s to change', function () {
        $website = Website::factory()->forAccount(testBusinessAccount(AccountStatus::Active))->active()->create();
        $stranger = testBusinessAccount(AccountStatus::Active)->owner;

        $response = $this->actingAs($stranger)
            ->put(route('websites.settings.gateway-fee.update', $website->public_id), ['customer_pays' => '1']);

        expect($response->status())->toBeIn([403, 404])
            ->and(PaymentGatewayFee::customerPays($website->refresh()))->toBeFalse();
    });
});

describe('a Banij Hub balance top-up', function () {
    it('adds the fee on top when the Partner pays it, and credits exactly what they asked for', function () {
        $account = testBusinessAccount(AccountStatus::Active);
        $wallet = websiteTestWallet($account, '0.00');

        $payment = gatewayFeeTopUp($account, '10000.00');

        expect($payment->amount->toDecimal())->toBe('10300.00')
            ->and($payment->allocations()->where('type', AllocationType::WalletDeposit->value)->sole()->amount->toDecimal())->toBe('10000.00')
            ->and($payment->allocations()->where('type', AllocationType::GatewayCharge->value)->sole()->amount->toDecimal())->toBe('300.00');

        $payment->transitionTo(PaymentStatus::Initiated)->save();
        $payment->transitionTo(PaymentStatus::Paid);
        $payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'tu-1'])->save();

        $credit = app(CreditSettledPayment::class)->handle($payment->refresh());

        expect($credit?->amount->toDecimal())->toBe('10000.00')
            ->and($wallet->refresh()->toBalances()['total']['amount'] ?? null)->toBe('10000.00');
    });

    it('charges and credits just the amount when Banij covers the fee', function () {
        app(PaymentGatewayFee::class)->configure($this->admin, '3', false);
        $account = testBusinessAccount(AccountStatus::Active);

        $payment = gatewayFeeTopUp($account, '10000.00');

        expect($payment->amount->toDecimal())->toBe('10000.00')
            ->and($payment->allocations()->where('type', AllocationType::GatewayCharge->value)->count())->toBe(0)
            ->and(CreditSettledPayment::creditedAmount($payment)->toDecimal())->toBe('10000.00');
    });
});
