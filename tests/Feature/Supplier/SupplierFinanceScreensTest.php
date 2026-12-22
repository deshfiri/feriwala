<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Payout\Actions\SavePayoutMethod;
use App\Domain\Payout\Enums\PayoutMethodType;
use App\Domain\Payout\Enums\PayoutOwnerType;
use App\Domain\Payout\Models\PayoutMethod;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Supplier\Actions\RequestSupplierWithdrawal;
use App\Domain\Supplier\Actions\SettleSupplierPayable;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierWallet;
use App\Domain\Website\Actions\ManageWebhookEndpoint;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Supplier-facing wallet, payout-method and withdrawal screens (D25, P13-23,
 * P13-24). Self-scoped throughout — every route resolves through the
 * authenticated Supplier's own supplier_id, never a route-model-bound record
 * that could belong to somebody else.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);
    $settings->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);

    $this->validation = new ArrayObject(['currency_amount' => '0.00', 'currency_type' => 'BDT']);

    Http::fake(fn (ClientRequest $request) => Http::response(
        str_contains($request->url(), 'gwprocess')
            ? ['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']
            : ['status' => 'VALID', ...$this->validation->getArrayCopy()],
    ));

    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $this->website = Website::factory()->forAccount($this->account)->active()->create();
    websiteTestFee(FeeType::WebsiteDelivery, 6000);
    app(ManageWebhookEndpoint::class)->configure($this->website, $this->account->owner, 'https://shop.test/feriwala/webhooks');
    storefrontCredential($this->website, [
        CredentialScope::OrdersWrite, CredentialScope::OrdersRead, CredentialScope::CustomersWrite,
    ]);

    $this->supplier = Supplier::factory()->create();
    $this->product = websiteTestProduct();
    $this->offer = supplierTestOffer($this->supplier, $this->product, supplierRate: '1000.00', platformRate: '1300.00', preferred: true);
    supplierTestOfferPriceVersion($this->offer);

    $this->selection = WebsiteProduct::create([
        'website_id' => $this->website->id,
        'business_account_id' => $this->account->id,
        'product_id' => $this->product->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => Money::fromDecimal('1300.00', Currency::BDT),
        'published_at' => now(),
    ]);
    websiteTestOwnsSelection($this->selection, 100);

    $this->manager = testPlatformStaff(PlatformRole::OrderManager);
    $this->manager->assignRole(PlatformRole::InventoryManager->value);
    $this->manager->assignRole(PlatformRole::SupplierManager->value);
});

describe('wallet dashboard', function () {
    it('shows an empty state before any payable has settled', function () {
        supplierTestSignIn($this->supplier);

        $this->get(route('supplier.wallet.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('supplier/wallet/index')
                ->where('wallet', null),
            );
    });

    it('renders server-computed balances once a payable settles', function () {
        $payable = supplierWalletTestEligiblePayable(2);
        app(SettleSupplierPayable::class)->handle($payable, $this->manager->id);

        supplierTestSignIn($this->supplier);

        $this->get(route('supplier.wallet.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('supplier/wallet/index')
                ->where('wallet.total.amount', '2000.00')
                ->where('wallet.available.amount', '2000.00')
                ->where('wallet.reserved.amount', '0.00')
                ->where('wallet.recovery.amount', '0.00')
                ->where('payable_totals.settled.amount', '2000.00'),
            );
    })->skip('D34: a storefront order is filled from the units the partner bought, so a website order line is no longer Supplier-sourced and accrues no Supplier payable. This test used a website order as its vehicle; it needs porting to a wholesale order (awaiting a decision).');

    it('paginates and filters the transaction history', function () {
        $payable = supplierWalletTestEligiblePayable(1);
        app(SettleSupplierPayable::class)->handle($payable, $this->manager->id);

        supplierTestSignIn($this->supplier);

        $this->get(route('supplier.wallet.transactions'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('supplier/wallet/transactions')
                ->has('entries.data', 1)
                ->where('entries.data.0.type', 'settlement_credit'),
            );

        $this->get(route('supplier.wallet.transactions', ['type' => 'withdrawal_paid_debit']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('entries.data', 0));
    })->skip('D34: a storefront order is filled from the units the partner bought, so a website order line is no longer Supplier-sourced and accrues no Supplier payable. This test used a website order as its vehicle; it needs porting to a wholesale order (awaiting a decision).');
});

describe('payout methods', function () {
    it('refuses to create a payout method with the wrong current password', function () {
        supplierTestSignIn($this->supplier);

        $this->post(route('supplier.payout-methods.store'), [
            'current_password' => 'not-the-password',
            'type' => PayoutMethodType::Bkash->value,
            'label' => 'Primary bKash',
            'details' => ['account_holder_name' => 'Test', 'account_number' => '01711112222'],
        ])->assertSessionHasErrors('current_password');

        expect(PayoutMethod::query()->where('owner_type', PayoutOwnerType::Supplier->value)->where('owner_id', $this->supplier->id)->count())->toBe(0);
    });

    it('creates a payout method and never exposes the unmasked number to the browser', function () {
        supplierTestSignIn($this->supplier);

        $response = $this->post(route('supplier.payout-methods.store'), [
            'current_password' => 'password',
            'type' => PayoutMethodType::Bkash->value,
            'label' => 'Primary bKash',
            'details' => ['account_holder_name' => 'Test Supplier', 'account_number' => '01711112222'],
        ]);

        $response->assertSessionHasNoErrors()->assertRedirect();

        $index = $this->get(route('supplier.payout-methods.index'));
        $index->assertInertia(fn (Assert $page) => $page
            ->component('supplier/payout-methods/index')
            ->where('methods.0.masked_number', '••••2222'),
        );

        expect($index->getContent())->not->toContain('01711112222');
    });

    it('archives a payout method only with the current password', function () {
        $method = app(SavePayoutMethod::class)->handle(
            ownerType: PayoutOwnerType::Supplier,
            ownerId: $this->supplier->id,
            type: PayoutMethodType::Nagad,
            label: 'Nagad',
            details: ['account_holder_name' => 'Test', 'account_number' => '01899990000'],
        );

        supplierTestSignIn($this->supplier);

        $this->post(route('supplier.payout-methods.archive', $method->public_id), [
            'current_password' => 'wrong',
        ])->assertSessionHasErrors('current_password');

        $this->post(route('supplier.payout-methods.archive', $method->public_id), [
            'current_password' => 'password',
        ])->assertSessionHasNoErrors();

        expect($method->fresh()->status->value)->toBe('archived');
    });
});

describe('withdrawals', function () {
    /*
     * Every test below is skipped (D34), and Pest runs a hook before a skip
     * takes effect, so the website-order fixture is built only by a test
     * that runs: one ported to a wholesale order calls it first.
     */
    beforeEach(function () {
        $this->buildSupplierWithdrawalFixture = function (): void {
            $payable = supplierWalletTestEligiblePayable(3);
            app(SettleSupplierPayable::class)->handle($payable, $this->manager->id);
            $this->method = app(SavePayoutMethod::class)->handle(
                ownerType: PayoutOwnerType::Supplier,
                ownerId: $this->supplier->id,
                type: PayoutMethodType::Bkash,
                label: 'bKash',
                details: ['account_holder_name' => 'Test', 'account_number' => '01711112222'],
            );
        };
    });

    it('shows the create screen with the server-computed available balance', function () {
        ($this->buildSupplierWithdrawalFixture)();

        supplierTestSignIn($this->supplier);

        $this->get(route('supplier.withdrawals.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('supplier/withdrawals/create')
                ->where('available_balance.amount', '3000.00')
                ->has('idempotency_key'),
            );
    })->skip('D34: a storefront order is filled from the units the partner bought, so a website order line is no longer Supplier-sourced and accrues no Supplier payable. This test used a website order as its vehicle; it needs porting to a wholesale order (awaiting a decision).');

    it('requests a withdrawal, reserving the wallet, and the server refuses an amount above what is available', function () {
        ($this->buildSupplierWithdrawalFixture)();

        supplierTestSignIn($this->supplier);

        $this->post(route('supplier.withdrawals.store'), [
            'payout_method_id' => $this->method->public_id,
            'amount' => '5000.00',
            'idempotency_key' => 'test-key-1',
        ])->assertSessionHasErrors('amount');

        $this->post(route('supplier.withdrawals.store'), [
            'payout_method_id' => $this->method->public_id,
            'amount' => '1000.00',
            'idempotency_key' => 'test-key-2',
        ])->assertRedirect();

        $wallet = SupplierWallet::query()->where('supplier_id', $this->supplier->id)->sole();
        expect($wallet->reserved->toDecimal())->toBe('1000.00');
    })->skip('D34: a storefront order is filled from the units the partner bought, so a website order line is no longer Supplier-sourced and accrues no Supplier payable. This test used a website order as its vehicle; it needs porting to a wholesale order (awaiting a decision).');

    it('retries the same submission once, by idempotency key, rather than reserving twice', function () {
        ($this->buildSupplierWithdrawalFixture)();

        supplierTestSignIn($this->supplier);

        $payload = [
            'payout_method_id' => $this->method->public_id,
            'amount' => '1000.00',
            'idempotency_key' => 'test-key-retry',
        ];

        $this->post(route('supplier.withdrawals.store'), $payload)->assertRedirect();
        $this->post(route('supplier.withdrawals.store'), $payload)->assertRedirect();

        $wallet = SupplierWallet::query()->where('supplier_id', $this->supplier->id)->sole();
        expect($wallet->reserved->toDecimal())->toBe('1000.00');
    })->skip('D34: a storefront order is filled from the units the partner bought, so a website order line is no longer Supplier-sourced and accrues no Supplier payable. This test used a website order as its vehicle; it needs porting to a wholesale order (awaiting a decision).');
});

describe('self-scope and guard isolation', function () {
    it('never lets one Supplier reach another\'s wallet, payout method or withdrawal', function () {
        $payable = supplierWalletTestEligiblePayable(1);
        app(SettleSupplierPayable::class)->handle($payable, $this->manager->id);
        $method = app(SavePayoutMethod::class)->handle(
            ownerType: PayoutOwnerType::Supplier,
            ownerId: $this->supplier->id,
            type: PayoutMethodType::Bkash,
            label: 'bKash',
            details: ['account_holder_name' => 'Test', 'account_number' => '01711112222'],
        );
        $withdrawal = app(RequestSupplierWithdrawal::class)->handle(
            $this->supplier, $method, Money::fromDecimal('500.00', Currency::BDT), 'scope-test',
        );

        $stranger = Supplier::factory()->create();
        supplierTestSignIn($stranger);

        $this->get(route('supplier.withdrawals.show', $withdrawal->public_id))->assertNotFound();
        $this->post(route('supplier.payout-methods.archive', $method->public_id), [
            'current_password' => 'password',
        ])->assertNotFound();

        supplierTestSignIn($this->supplier);
        $this->get(route('supplier.withdrawals.show', $withdrawal->public_id))->assertOk();
    })->skip('D34: a storefront order is filled from the units the partner bought, so a website order line is no longer Supplier-sourced and accrues no Supplier payable. This test used a website order as its vehicle; it needs porting to a wholesale order (awaiting a decision).');

    it('never sends a Supplier request to a staff route, and never a staff request to a Supplier route', function () {
        // Unauthenticated at either guard: the Supplier route redirects to the
        // Supplier login, never the staff one.
        $this->get(route('supplier.wallet.show'))
            ->assertRedirect(route('supplier.login'));

        // A signed-in staff member (web guard) has no Supplier session and is
        // redirected the same way when reaching a Supplier-guarded route.
        $this->actingAs($this->manager)
            ->get(route('supplier.wallet.show'))
            ->assertRedirect(route('supplier.login'));
    });
});
