<?php

use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\AddressType;
use App\Domain\Account\Models\UserAddress;
use App\Domain\Billing\Models\Payment;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Actions\OpenWallet;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;

/*
 * Topping a wallet up through EPS, which will not open a session without the
 * payer's postal address. With none on file the top-up asks for it — on the
 * web screen and in the mobile API alike — keeps it as the owner's billing
 * address, and only then calls EPS; it never reaches EPS without one.
 */

beforeEach(function () {
    $settings = app(SettingsRepository::class);
    $settings->define('payment.eps.mode', 'payment', SettingType::String, 'live');
    $settings->define('payment.eps.enabled', 'payment', SettingType::Boolean, true);

    foreach (['base_url' => 'https://pgapi.eps.com.bd', 'merchant_id' => 'M', 'store_id' => 'S', 'username' => 'u', 'password' => 'p', 'hash_key' => 'k'] as $key => $value) {
        $settings->define("payment.eps.live.{$key}", 'payment', SettingType::String, $value, isEncrypted: true);
    }

    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->owner = $this->account->owner;
    $this->owner->forceFill(['mobile' => '+8801712345678'])->save();
    app(OpenWallet::class)->handle($this->account);

    Http::fake(function (ClientRequest $request) {
        if (str_contains($request->url(), '/Auth/GetToken')) {
            return Http::response(['token' => 'a.b.c']);
        }

        return Http::response(['TransactionId' => 'sess-1', 'RedirectURL' => 'https://pg.eps.com.bd/PG?data=sess-1']);
    });
});

/** @return array<string, string> */
function epsTopUpAddress(array $overrides = []): array
{
    return ['line_1' => 'House 4, Road 7', 'area_id' => testBillingArea()->area_key, ...$overrides];
}

describe('on the web', function () {
    it('asks for the address on the screen when EPS is offered and none is on file', function () {
        $this->actingAs($this->owner)
            ->get(route('wallet.top-up.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('wallet/top-up')
                ->where('payer_address.gateways', ['eps'])
                ->where('payer_address.current.line_1', null));
    });

    it('stops before contacting EPS without a complete address', function () {
        $this->actingAs($this->owner)
            ->post(route('wallet.top-up.store'), ['amount' => '5000.00', 'gateway' => 'eps'])
            ->assertSessionHasErrors(['address.line_1', 'address.area_id']);

        $this->actingAs($this->owner)
            ->post(route('wallet.top-up.store'), ['amount' => '5000.00', 'gateway' => 'eps', 'address' => epsTopUpAddress(['area_id' => 'area:26:nowhere'])])
            ->assertSessionHasErrors('address.area_id');

        Http::assertNothingSent();
        expect(Payment::query()->count())->toBe(0)
            ->and(UserAddress::query()->where('user_id', $this->owner->id)->exists())->toBeFalse();
    });

    it('pays through EPS with the address given, and keeps it for next time', function () {
        $this->actingAs($this->owner)
            ->post(route('wallet.top-up.store'), ['amount' => '5000.00', 'gateway' => 'eps', 'address' => epsTopUpAddress()])
            ->assertRedirect('https://pg.eps.com.bd/PG?data=sess-1');

        expect(Payment::query()->sole()->payer_address_snapshot)->toBe([
            'line' => 'House 4, Road 7',
            'city' => 'Dhaka',
            'state' => 'Dhaka',
            'postcode' => '1209',
            'country' => 'BD',
        ])->and(UserAddress::query()->currentFor($this->owner->id, AddressType::Billing)->exists())->toBeTrue();

        $this->actingAs($this->owner)
            ->get(route('wallet.top-up.create'))
            ->assertInertia(fn (Assert $page) => $page->where('payer_address', null));
    });
});

describe('in the mobile API', function () {
    it('answers 422 on the address fields without one, and contacts nobody', function () {
        Sanctum::actingAs($this->owner);

        $this->postJson(route('mobile.v1.wallet-topups.top-up.store'), ['amount' => '5000.00', 'gateway' => 'eps'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['address.line_1', 'address.area_id']);

        Http::assertNothingSent();
        expect(Payment::query()->count())->toBe(0);
    });

    it('takes the address with the top-up and hands back the EPS page', function () {
        Sanctum::actingAs($this->owner);

        $this->postJson(route('mobile.v1.wallet-topups.top-up.store'), ['amount' => '5000.00', 'gateway' => 'eps', 'address' => epsTopUpAddress()])
            ->assertOk()
            ->assertJsonPath('redirect_url', 'https://pg.eps.com.bd/PG?data=sess-1');

        expect(Payment::query()->sole()->payer_address_snapshot['postcode'])->toBe('1209')
            ->and(UserAddress::query()->currentFor($this->owner->id, AddressType::Billing)->exists())->toBeTrue();
    });
});
