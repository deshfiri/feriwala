<?php

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\IssueInvoice;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\GatewayOwnership;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\PartnerGatewayConfiguration;
use App\Domain\Billing\Models\PartnerGatewayConfigurationVersion;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentAllocation;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Website\Models\Website;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;

/*
 * The business's own payment receipts on the mobile API (§26.4): one row per
 * payment that actually arrived, self-scoped, with the invoice it settles, and
 * each one in full by its id.
 */

/**
 * @param  array<string, mixed>  $attributes
 */
function mobileReceiptPayment(BusinessAccount $account, array $attributes = [], bool $itemised = true): Payment
{
    $payment = Payment::create([
        'business_account_id' => $account->id,
        'purpose' => PaymentPurpose::Activation,
        'status' => PaymentStatus::Paid,
        'currency_code' => 'BDT',
        'amount' => Money::fromDecimal('6000.00', Currency::BDT),
        'gateway' => 'bkash',
        'gateway_reference' => 'TRX-8841',
        'gateway_mode' => 'live',
        'completed_at' => CarbonImmutable::parse('2026-12-01 10:00:00'),
        ...$attributes,
    ]);

    if (! $itemised) {
        return $payment;
    }

    PaymentAllocation::create([
        'payment_id' => $payment->id,
        'type' => AllocationType::PackageFee,
        'currency_code' => 'BDT',
        'amount' => Money::fromDecimal('6000.00', Currency::BDT),
        'description' => 'Growth package',
        'sort_order' => 1,
    ]);

    return $payment;
}

it('lists a settled payment with everything its receipt says', function () {
    config(['app.name' => 'Banij Test Ltd']);
    $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    $payment = mobileReceiptPayment($account);
    $invoice = app(IssueInvoice::class)->handle($payment);
    Sanctum::actingAs($account->owner);

    $response = $this->getJson(route('mobile.v1.receipts.index'));

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $payment->public_id)
        ->assertJsonPath('data.0.receipt_number', 'RCP-'.$payment->reference)
        ->assertJsonPath('data.0.payment_reference', $payment->reference)
        ->assertJsonPath('data.0.invoice', ['id' => $invoice->public_id, 'number' => $invoice->number])
        ->assertJsonPath('data.0.customer.name', $account->name)
        ->assertJsonPath('data.0.paid_amount.amount', '6000.00')
        ->assertJsonPath('data.0.payment_method', 'bkash')
        ->assertJsonPath('data.0.payment_method_label', 'bKash')
        ->assertJsonPath('data.0.transaction_id', 'TRX-8841')
        ->assertJsonPath('data.0.paid_at', '2026-12-01T10:00:00+06:00')
        ->assertJsonPath('data.0.received_by', 'Banij Test Ltd')
        ->assertJsonPath('data.0.remaining_due.amount', '0.00')
        ->assertJsonPath('data.0.status', 'paid')
        ->assertJsonPath('data.0.is_sandbox', false)
        ->assertJsonStructure(['data' => [['customer' => ['name', 'contact', 'email', 'phone', 'address'], 'status_label']], 'links', 'meta']);
});

it('leaves out a payment whose money never arrived', function () {
    $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    mobileReceiptPayment($account, ['status' => PaymentStatus::Initiated, 'completed_at' => null]);
    Sanctum::actingAs($account->owner);

    $response = $this->getJson(route('mobile.v1.receipts.index'));

    $response->assertOk()->assertJsonCount(0, 'data');
});

it('names the business as receiver for a payment taken on its own gateway', function () {
    $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    $website = Website::factory()->forAccount($account)->active()->create();
    $configuration = PartnerGatewayConfiguration::create(['business_account_id' => $account->id, 'website_id' => $website->id, 'provider' => 'sslcommerz', 'status' => 'active']);
    $version = PartnerGatewayConfigurationVersion::create([
        'partner_gateway_configuration_id' => $configuration->id, 'business_account_id' => $account->id, 'website_id' => $website->id,
        'version' => 1, 'provider' => 'sslcommerz', 'mode' => 'live', 'credentials' => ['store_id' => 's', 'store_password' => 'p'],
    ]);
    mobileReceiptPayment($account, [
        'purpose' => PaymentPurpose::WebsiteOrder,
        'gateway' => 'sslcommerz',
        'gateway_ownership' => GatewayOwnership::Partner,
        'funds_destination' => 'partner',
        'website_id' => $website->id,
        'partner_gateway_configuration_version_id' => $version->id,
    ]);
    Sanctum::actingAs($account->owner);

    $response = $this->getJson(route('mobile.v1.receipts.index'));

    $response->assertJsonPath('data.0.received_by', $account->name);
});

it('shows what the invoice still wants after the payment', function () {
    $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    $payment = mobileReceiptPayment($account);
    Invoice::create([
        'business_account_id' => $account->id,
        'payment_id' => $payment->id,
        'purpose' => PaymentPurpose::Activation,
        'currency_code' => 'BDT',
        'subtotal' => Money::fromDecimal('7000.00', Currency::BDT),
        'total' => Money::fromDecimal('7000.00', Currency::BDT),
        'issued_at' => now(),
        'number' => 'INV-TEST-0001',
    ]);
    Sanctum::actingAs($account->owner);

    $response = $this->getJson(route('mobile.v1.receipts.index'));

    $response->assertJsonPath('data.0.remaining_due.amount', '1000.00');
});

it('owes nothing on a payment with no invoice', function () {
    $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    mobileReceiptPayment($account);
    Sanctum::actingAs($account->owner);

    $response = $this->getJson(route('mobile.v1.receipts.index'));

    $response->assertJsonPath('data.0.invoice', null)
        ->assertJsonPath('data.0.remaining_due.amount', '0.00');
});

it('is open before activation, so an applicant can prove what they paid', function () {
    $account = testBusinessAccount(AccountStatus::PaymentPending);
    mobileReceiptPayment($account);
    Sanctum::actingAs($account->owner);

    $response = $this->getJson(route('mobile.v1.receipts.index'));

    $response->assertOk()->assertJsonCount(1, 'data');
});

it('never lists another business\'s receipts', function () {
    $mine = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    $stranger = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    mobileReceiptPayment($stranger);
    Sanctum::actingAs($mine->owner);

    $response = $this->getJson(route('mobile.v1.receipts.index'));

    $response->assertOk()->assertJsonCount(0, 'data');
});

it('shows one receipt in full, with what was paid for', function () {
    $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    $payment = mobileReceiptPayment($account);
    $invoice = app(IssueInvoice::class)->handle($payment);
    Sanctum::actingAs($account->owner);

    $response = $this->getJson(route('mobile.v1.receipts.show', $payment->public_id));

    $response->assertOk()
        ->assertJsonPath('data.id', $payment->public_id)
        ->assertJsonPath('data.receipt_number', 'RCP-'.$payment->reference)
        ->assertJsonPath('data.invoice.number', $invoice->number)
        ->assertJsonPath('data.paid_amount.amount', '6000.00')
        ->assertJsonPath('data.transaction_id', 'TRX-8841')
        ->assertJsonPath('data.purpose', 'activation')
        ->assertJsonPath('data.purpose_label', 'Account activation')
        ->assertJsonCount(1, 'data.lines')
        ->assertJsonPath('data.lines.0.label', 'Growth package')
        ->assertJsonPath('data.lines.0.amount.amount', '6000.00')
        ->assertJsonPath('data.lines.0.is_deduction', false)
        ->assertJsonPath('data.refunds', [])
        ->assertJsonPath('data.refunded_total', null)
        ->assertJsonPath('data.settled', null);
});

it('shows a payment recorded without components as its own single line', function () {
    $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    $payment = mobileReceiptPayment($account, itemised: false);
    Sanctum::actingAs($account->owner);

    $response = $this->getJson(route('mobile.v1.receipts.show', $payment->public_id));

    $response->assertJsonCount(1, 'data.lines')
        ->assertJsonPath('data.lines.0.label', 'Account activation')
        ->assertJsonPath('data.lines.0.amount.amount', '6000.00');
});

it('shows the refunds that actually went back', function () {
    $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    $payment = mobileReceiptPayment($account);
    RefundRequest::factory()->create([
        'payment_id' => $payment->id,
        'business_account_id' => $account->id,
        'status' => RefundStatus::Processed,
        'currency_code' => 'BDT',
        'amount' => Money::fromDecimal('1000.00', Currency::BDT),
        'processed_at' => now(),
    ]);
    Sanctum::actingAs($account->owner);

    $response = $this->getJson(route('mobile.v1.receipts.show', $payment->public_id));

    $response->assertJsonCount(1, 'data.refunds')
        ->assertJsonPath('data.refunds.0.amount.amount', '1000.00')
        ->assertJsonPath('data.refunded_total.amount', '1000.00');
});

it('never finds another business\'s receipt', function () {
    $mine = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    $stranger = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    $theirs = mobileReceiptPayment($stranger);
    Sanctum::actingAs($mine->owner);

    $response = $this->getJson(route('mobile.v1.receipts.show', $theirs->public_id));

    $response->assertNotFound();
});

it('has no receipt for a payment whose money never arrived', function () {
    $account = BusinessAccount::factory()->create(['status' => AccountStatus::Active]);
    $payment = mobileReceiptPayment($account, ['status' => PaymentStatus::Initiated, 'completed_at' => null]);
    Sanctum::actingAs($account->owner);

    $response = $this->getJson(route('mobile.v1.receipts.show', $payment->public_id));

    $response->assertNotFound();
});

it('is closed without a token', function (string $route, array $parameters) {
    $this->getJson(route($route, $parameters))->assertUnauthorized();
})->with([
    'the list' => ['mobile.v1.receipts.index', []],
    'one receipt' => ['mobile.v1.receipts.show', ['receipt' => '01JF0000000000000000000000']],
]);
