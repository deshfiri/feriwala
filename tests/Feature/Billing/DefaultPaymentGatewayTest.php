<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Billing\Actions\ChooseDefaultGateway;
use App\Domain\Billing\StorefrontPaymentHub;
use App\Domain\Order\WebsiteCheckoutRules;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Integrations\Payment\PaymentGatewayManager;
use App\Support\Money\Currency;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;

/*
 * The default payment gateway (Settings → Payments): chosen like the default
 * courier, and every new payment is offered only that gateway.
 */

function defaultGatewayReady(string $gateway, array $keys): void
{
    $settings = app(SettingsRepository::class);
    $settings->define("payment.{$gateway}.mode", 'payment', SettingType::String, 'sandbox');
    $settings->define("payment.{$gateway}.enabled", 'payment', SettingType::Boolean, true);

    foreach ($keys as $key => $value) {
        $settings->define("payment.{$gateway}.sandbox.{$key}", 'payment', SettingType::String, $value, isEncrypted: true);
    }
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->gateways = app(PaymentGatewayManager::class);

    defaultGatewayReady('sslcommerz', ['store_id' => 'store', 'store_password' => 'pass']);
    defaultGatewayReady('eps', [
        'base_url' => 'https://sandboxpgapi.eps.com.bd', 'merchant_id' => 'm', 'store_id' => 's',
        'username' => 'u', 'password' => 'p', 'hash_key' => 'h',
    ]);
});

it('offers every gateway that is on until a default is chosen, then only the default', function () {
    expect($this->gateways->availableFor(Currency::BDT))->toBe(['sslcommerz', 'eps']);

    app(ChooseDefaultGateway::class)->handle($this->admin, 'eps');

    expect($this->gateways->availableFor(Currency::BDT))->toBe(['eps'])
        ->and($this->gateways->switchedOnFor(Currency::BDT))->toBe(['sslcommerz', 'eps'])
        ->and(app(WebsiteCheckoutRules::class)->gatewayChoices(Currency::BDT))->toBe([['name' => 'eps', 'label' => 'EPS']])
        ->and(app(WebsiteCheckoutRules::class)->gatewayFor(null, Currency::BDT))->toBe('eps');

    // "No default": the payer chooses again.
    app(ChooseDefaultGateway::class)->handle($this->admin, null);

    expect($this->gateways->availableFor(Currency::BDT))->toBe(['sslcommerz', 'eps']);
});

it('lets the payer choose again while the default cannot take payments', function () {
    app(ChooseDefaultGateway::class)->handle($this->admin, 'eps');
    app(SettingsRepository::class)->set('payment.eps.enabled', false);

    expect($this->gateways->availableFor(Currency::BDT))->toBe(['sslcommerz']);
});

it('will not choose a gateway that cannot take payments', function () {
    app(SettingsRepository::class)->set('payment.eps.enabled', false);

    $this->actingAs($this->admin)
        ->put(route('admin.gateways.default'), ['gateway' => 'eps'])
        ->assertSessionHasErrors('gateway');

    expect($this->gateways->chosenDefault())->toBeNull();
});

it('is chosen on Settings → Payments, and the choice is recorded', function () {
    $this->actingAs($this->admin)
        ->put(route('admin.gateways.default'), ['gateway' => 'sslcommerz'])
        ->assertSessionHasNoErrors();

    expect($this->gateways->chosenDefault())->toBe('sslcommerz')
        ->and(DB::table('audit_logs')->where('action', 'payment.default_gateway_changed')->exists())->toBeTrue();

    $this->get(route('admin.gateways.switches'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('default_gateway', 'sslcommerz'));

    $this->put(route('admin.gateways.default'), ['gateway' => ''])->assertSessionHasNoErrors();
    expect($this->gateways->chosenDefault())->toBeNull();
});

it('is the storefront payment hub\'s gateway when the hub has none of its own', function () {
    app(ChooseDefaultGateway::class)->handle($this->admin, 'eps');

    expect(app(StorefrontPaymentHub::class)->chosenDefault())->toBe('eps');
});

it('is only for those who manage gateways', function () {
    $this->actingAs(testPlatformStaff(PlatformRole::SmsManager))
        ->put(route('admin.gateways.default'), ['gateway' => 'eps'])
        ->assertForbidden();
});
