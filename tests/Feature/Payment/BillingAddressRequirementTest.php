<?php

use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\AddressType;
use App\Domain\Account\Models\AccountMembership;
use App\Domain\Account\Models\UserAddress;
use App\Domain\Billing\Models\Payment;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * A complete billing address before any online payment, on any gateway.
 *
 * Banij's usual address — the street, then District → Area — with the
 * division, postcode and country taken from the area, never asked for.
 * Asked for once — on the payment screen, or under Settings → Billing address —
 * kept as the account owner's, and reused for every payment after that without
 * being asked again. SSLCOMMERZ is used here on purpose: it is not a gateway
 * that refuses a session without an address, and the rule holds for it anyway.
 */

beforeEach(function () {
    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->owner = $this->account->owner;
    app(OpenWallet::class)->handle($this->account);

    Http::fake(['*' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://sandbox.example/redirect'])]);
});

describe('paying online', function () {
    it('stops a top-up on any gateway until the billing address is complete', function () {
        // Add money sends them to Settings to add it, and back (owner, 2026-12-18).
        $this->actingAs($this->owner)
            ->get(route('wallet.top-up.create'))
            ->assertRedirect(route('subscription.billing-address.edit', ['then' => 'add_money']));

        $this->actingAs($this->owner)
            ->post(route('wallet.top-up.store'), ['amount' => '5000.00', 'gateway' => 'sslcommerz'])
            ->assertSessionHasErrors(['address.line_1', 'address.area_id']);

        Http::assertNothingSent();
        expect(Payment::query()->count())->toBe(0);
    });

    it('keeps the address given with the first payment and never asks again', function () {
        $area = testBillingArea();

        $this->actingAs($this->owner)
            ->post(route('wallet.top-up.store'), [
                'amount' => '5000.00',
                'gateway' => 'sslcommerz',
                // Only the street and the area; a postcode sent anyway is not used.
                'address' => ['line_1' => 'House 4, Road 7', 'area_id' => $area->area_key, 'postcode' => '9999'],
            ])
            ->assertRedirect('https://sandbox.example/redirect');

        $billing = UserAddress::query()->currentFor($this->owner->id, AddressType::Billing)->sole();

        expect($billing->only(['line_1', 'area_id', 'area', 'district', 'division', 'postcode', 'country', 'country_code']))->toBe([
            'line_1' => 'House 4, Road 7',
            'area_id' => $area->area_key,
            'area' => 'Dhanmondi',
            'district' => 'Dhaka',
            'division' => 'Dhaka',
            'postcode' => '1209',
            'country' => 'BD',
            'country_code' => 'BD',
        ]);

        $this->actingAs($this->owner)
            ->get(route('wallet.top-up.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('wallet/top-up'));

        // The second payment carries no address at all.
        $this->actingAs($this->owner)
            ->post(route('wallet.top-up.store'), ['amount' => '2000.00', 'gateway' => 'sslcommerz'])
            ->assertRedirect('https://sandbox.example/redirect');

        expect(Payment::query()->count())->toBe(2)
            ->and(UserAddress::query()->where('user_id', $this->owner->id)->count())->toBe(1);
    });

    it('asks again when the address on file is incomplete', function () {
        UserAddress::query()->create([
            'user_id' => $this->owner->id, 'type' => AddressType::Billing, 'is_default' => true,
            'line_1' => 'House 4, Road 7', 'city' => 'Dhaka', 'district' => 'Dhaka', 'country' => 'BD',
        ]);

        $this->actingAs($this->owner)
            ->post(route('wallet.top-up.store'), ['amount' => '5000.00', 'gateway' => 'sslcommerz'])
            ->assertSessionHasErrors('address.area_id');

        Http::assertNothingSent();
    });

    it('refuses an area that is not in the address list', function () {
        $this->actingAs($this->owner)
            ->post(route('wallet.top-up.store'), [
                'amount' => '5000.00',
                'gateway' => 'sslcommerz',
                'address' => ['line_1' => 'House 4, Road 7', 'area_id' => 'area:26:nowhere'],
            ])
            ->assertSessionHasErrors('address.area_id');

        Http::assertNothingSent();
        expect(UserAddress::query()->where('user_id', $this->owner->id)->exists())->toBeFalse();
    });

    it('tells the mobile app what is missing before a top-up', function () {
        Sanctum::actingAs($this->owner);

        $this->getJson(route('mobile.v1.wallet-topups.top-up.options'))
            ->assertOk()
            ->assertJsonPath('payer_address.gateways', ['sslcommerz']);

        testBillingAddress($this->account);

        $this->getJson(route('mobile.v1.wallet-topups.top-up.options'))
            ->assertOk()
            ->assertJsonPath('payer_address', null);
    });
});

describe('settings → billing address', function () {
    it('shows the owner an incomplete address, and saves a complete one', function () {
        $this->actingAs($this->owner)
            ->get(route('subscription.billing-address.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/billing-address')
                ->where('complete', false)
                ->where('can_edit', true));

        $this->actingAs($this->owner)
            ->put(route('subscription.billing-address.update'), ['address' => ['line_1' => 'Road 2']])
            ->assertSessionHasErrors('address.area_id');

        $area = testBillingArea('Gulshan', '1212');

        $this->actingAs($this->owner)
            ->put(route('subscription.billing-address.update'), ['address' => ['line_1' => 'Road 2', 'area_id' => $area->area_key]])
            ->assertRedirect(route('subscription.billing-address.edit'));

        $this->actingAs($this->owner)
            ->get(route('subscription.billing-address.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('complete', true)
                ->where('address', ['line_1' => 'Road 2', 'area_id' => $area->area_key, 'area' => 'Gulshan', 'district' => 'Dhaka'])
                ->where('place.area.id', $area->area_key)
                ->where('place.district.source_id', 'billing-test-district'));

        expect(UserAddress::query()->currentFor($this->owner->id, AddressType::Billing)->sole()->postcode)->toBe('1212');
    });

    it('replaces the address every later payment uses', function () {
        testBillingAddress($this->account);

        $this->actingAs($this->owner)
            ->put(route('subscription.billing-address.update'), ['address' => ['line_1' => 'Road 2', 'area_id' => testBillingArea('Gulshan', '1212')->area_key]])
            ->assertRedirect();

        $this->actingAs($this->owner)
            ->post(route('wallet.top-up.store'), ['amount' => '5000.00', 'gateway' => 'sslcommerz'])
            ->assertRedirect('https://sandbox.example/redirect');

        expect(UserAddress::query()->currentFor($this->owner->id, AddressType::Billing)->sole()->only(['area', 'postcode']))->toBe(['area' => 'Gulshan', 'postcode' => '1212']);
    });

    it('lets only the owner change it', function () {
        $member = User::factory()->create();
        AccountMembership::query()->create(['business_account_id' => $this->account->id, 'user_id' => $member->id, 'role' => AccountRole::Manager]);

        $this->actingAs($member)
            ->get(route('subscription.billing-address.edit'))
            ->assertInertia(fn (Assert $page) => $page->where('can_edit', false));

        $this->actingAs($member)
            ->put(route('subscription.billing-address.update'), ['address' => ['line_1' => 'Road 2', 'area_id' => testBillingArea()->area_key]])
            ->assertForbidden();

        expect(UserAddress::query()->where('user_id', $this->owner->id)->exists())->toBeFalse();
    });
});
