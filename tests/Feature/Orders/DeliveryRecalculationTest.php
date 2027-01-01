<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Billing\Actions\ManageDeliveryCharges;
use App\Domain\Billing\Actions\SetDeliveryWeightSettings;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Actions\AmendOrder;
use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Actions\FinishWholesaleChange;
use App\Domain\Order\Actions\OpenWholesaleChange;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Data\OrderDetailsRevision;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\RevisionPaymentConsequence;
use App\Domain\Order\Enums\WholesaleChangeMethod;
use App\Domain\Order\Exceptions\OrderRevisionRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * The delivery charge worked out again when an order's quantities or its
 * address change (D161).
 *
 * The world: every piece weighs 500 g and ৳500. Inside Dhaka costs ৳80 and ৳20
 * for each kilogram past the first; Sub-Dhaka ৳130 and ৳30. Four pieces to
 * Mirpur are 2 kg: ৳100. The same to Savar: ৳160.
 */

require_once __DIR__.'/WholesaleOpsFixtures.php';

const DELIVERY_AGAIN_REASON = 'The buyer asked for this change.';

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    Http::preventStrayRequests();
    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);

    $this->mirpur = testBillingArea('Mirpur', '1216');
    $this->uttara = testBillingArea('Uttara', '1230');
    $this->savar = testBillingArea('Savar', '1340');
    $this->savar->forceFill(['zone' => DeliveryArea::SubDhaka])->save();
    $this->far = testBillingArea('Faraway', '9999');
    $this->far->forceFill(['zone' => DeliveryArea::OutsideDhaka])->save();

    deliveryTestRate(FeeType::CustomerDeliveryInsideDhaka, '80.00');
    deliveryTestRate(FeeType::CustomerDeliverySubDhaka, '130.00');
    app(SetDeliveryWeightSettings::class)->handle(User::factory()->create(), 1000, 0, [
        'inside_dhaka' => Money::fromDecimal('20.00'),
        'sub_dhaka' => Money::fromDecimal('30.00'),
        'outside_dhaka' => Money::zero(Currency::BDT),
    ]);

    $this->staff = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->account = websiteTestAccount(extra: [
        PackageFeature::WholesaleEnabled->value => '1',
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);
    $this->account->forceFill(['account_type' => AccountType::NonConditional])->save();
    $this->stock = wholesaleOpsStock();
    $this->stock->product->forceFill(['wholesale_price' => Money::fromDecimal('500.00'), 'shipping_weight_grams' => 500])->save();
});

/**
 * Four pieces to Mirpur, charged as the checkout does.
 *
 * @param  array<string, mixed>  $overrides
 */
function deliveryAgainWholesale(array $overrides = [], bool $paid = true): Order
{
    $order = wholesaleOpsOrder(test()->account, test()->stock, 4, [
        'delivery_area' => DeliveryArea::InsideDhaka,
        'delivery_district_id' => test()->mirpur->district_id,
        'delivery_fee_rule_id' => FeeRule::query()->where('fee_type', FeeType::CustomerDeliveryInsideDhaka->value)->sole()->id,
        'delivery_breakdown' => [
            'zone' => 'inside_dhaka', 'district' => 'Dhaka', 'area' => ['id' => test()->mirpur->area_key, 'name' => 'Mirpur'],
            'base' => '80.00', 'weight_grams' => 2000, 'included_grams' => 1000, 'extra_kg' => 1, 'per_kg' => '20.00', 'weight_charge' => '20.00',
        ],
        ...$overrides,
    ]);

    return $paid ? wholesaleOpsPayOnline($order) : $order;
}

/** Four pieces of a shop's order to an area, paid for on delivery or online. */
function deliveryAgainStorefront(string $method = 'cod', string $shipping = '100.00', ?string $area = null): Order
{
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $area ??= 'mirpur';
    $website = Website::query()->first() ?? Website::factory()->forAccount(test()->account)->active()->create(['sms_verification_enabled' => false]);
    WebsiteProduct::query()->firstOrCreate(['website_id' => $website->id, 'product_id' => test()->stock->product_id], [
        'business_account_id' => test()->account->id, 'status' => WebsiteProductStatus::Published, 'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT', 'price' => $money('2000.00'), 'published_at' => now(),
    ]);
    $address = ['line1' => 'House 12', 'city' => test()->{$area}->name_en, 'district' => 'Dhaka', 'country' => 'BD', 'area_id' => test()->{$area}->area_key];

    [$order] = app(PlaceWebsiteOrder::class)->handle($website, new WebsiteOrderSubmission(
        deliveryLocation: test()->{$area}, reference: 'SF-DA-'.Str::upper(Str::random(6)), idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address, billingAddress: $address,
        items: [['sku' => test()->stock->product->sku, 'quantity' => 4]], claimedUnitPrices: [$money('2000.00')],
        claimedTotals: ['subtotal' => $money('8000.00'), 'discount' => $money('0.00'), 'shipping' => $money($shipping), 'tax' => $money('0.00'), 'grand_total' => $money('8000.00')->plus($money($shipping))],
        paymentMethod: $method,
    ));

    return $order->refresh();
}

/** @param  array<string, string|null>  $address */
function deliveryAgainRequest(Order $order, ?int $quantity = null, array $address = [], ?string $delivery = null, ?string $seen = null): OrderAmendment
{
    $order->refresh();

    return new OrderAmendment(
        details: new OrderDetailsRevision(
            customer: [], shippingAddress: $address, billingAddress: [], customerNote: null, noteGiven: false,
            reason: DELIVERY_AGAIN_REASON, internalNote: null,
            baseRevision: $order->revision_number, idempotencyKey: (string) Str::uuid(),
        ),
        lines: $quantity === null ? null : [['id' => $order->items()->sole()->public_id, 'sku' => null, 'quantity' => $quantity, 'unit_price' => null]],
        discount: null,
        delivery: $delivery,
        passwordConfirmed: $delivery !== null,
        twoFactorEnabled: $delivery !== null,
        expectedTotal: $seen,
    );
}

function deliveryAgainWallet(string $credit = '5000.00'): Wallet
{
    return websiteTestWallet(test()->account, $credit);
}

/** What a storefront order's address is posted as from the two panels. */
function deliveryAgainPost(Order $order, string $area): array
{
    return [
        'shipping_address' => ['area_id' => $area], 'reason' => DELIVERY_AGAIN_REASON,
        'base_revision' => $order->refresh()->revision_number, 'idempotency_key' => (string) Str::uuid(),
    ];
}

describe('a wholesale order', function () {
    it('pays for the weight it has after its quantity changed, at the rates it was placed at', function () {
        $order = deliveryAgainWholesale();
        $wallet = deliveryAgainWallet();
        // Raised since: not for an order that stays in the zone.
        app(ManageDeliveryCharges::class)->set($this->staff, FeeType::CustomerDeliveryInsideDhaka, Money::fromDecimal('300.00'));

        // 4 kg: three kilograms past the first.
        $more = app(AmendWholesaleOrder::class)->handleForAccount($this->account->owner, $order, deliveryAgainRequest($order, 8));

        expect($order->refresh()->delivery->toDecimal())->toBe('140.00')
            ->and($order->total->toDecimal())->toBe('4140.00')
            ->and($more->payment_consequence)->toBe(RevisionPaymentConsequence::WalletCharged)
            ->and($more->final_snapshot['delivery_charge'])->toMatchArray(['zone' => 'inside_dhaka', 'base' => '80.00', 'weight_grams' => 4000, 'extra_kg' => 3, 'weight_charge' => '60.00'])
            ->and($wallet->refresh()->total->toDecimal())->toBe('2960.00');

        // 1 kg: nothing past the first. Worked out from the last change, not from placing it.
        app(AmendWholesaleOrder::class)->handleForAccount($this->account->owner, $order, deliveryAgainRequest($order, 2));

        expect($order->refresh()->delivery->toDecimal())->toBe('80.00')
            ->and($order->total->toDecimal())->toBe('1080.00')
            ->and($wallet->refresh()->total->toDecimal())->toBe('6020.00');
    });

    it('keeps its charge while the weight stays in the same kilogram', function () {
        $order = deliveryAgainWholesale();

        app(AmendWholesaleOrder::class)->handle($this->staff, $order, deliveryAgainRequest($order, 3));

        expect($order->refresh()->delivery->toDecimal())->toBe('100.00')
            ->and($order->total->toDecimal())->toBe('1600.00');
    });

    it('pays the new zone\'s charge when its address moves there, and gets it back when it moves again', function () {
        $order = deliveryAgainWholesale();
        $wallet = deliveryAgainWallet();
        $amend = app(AmendWholesaleOrder::class);

        $preview = $amend->previewForAccount($this->account->owner, $order, deliveryAgainRequest($order, null, ['area_id' => $this->savar->area_key]));

        expect($preview['ok'])->toBeTrue()
            ->and($preview['totals']['delivery']['amount'])->toBe('160.00')
            ->and($preview['totals']['delivery_before']['amount'])->toBe('100.00')
            ->and($preview['settlement']['additional']['amount'])->toBe('60.00')
            ->and($order->refresh()->total->toDecimal())->toBe('2100.00');

        $amend->handleForAccount($this->account->owner, $order, deliveryAgainRequest($order, null, ['area_id' => $this->savar->area_key], seen: '2160.00'));

        expect($order->refresh()->delivery->toDecimal())->toBe('160.00')
            ->and($order->total->toDecimal())->toBe('2160.00')
            ->and($order->delivery_area)->toBe(DeliveryArea::SubDhaka)
            ->and($order->shipping_address['city'])->toBe('Savar')
            ->and($wallet->refresh()->total->toDecimal())->toBe('4940.00');

        $amend->handleForAccount($this->account->owner, $order, deliveryAgainRequest($order, null, ['area_id' => $this->uttara->area_key], seen: '2100.00'));

        expect($order->refresh()->delivery->toDecimal())->toBe('100.00')
            ->and($order->delivery_area)->toBe(DeliveryArea::InsideDhaka)
            ->and($wallet->refresh()->total->toDecimal())->toBe('5000.00');
    });

    it('pays wholesale\'s own charge in the new zone, which a customer\'s order does not (D166)', function () {
        app(ManageDeliveryCharges::class)->setZone($this->staff, DeliveryArea::SubDhaka, Money::fromDecimal('130.00'), Money::fromDecimal('90.00'));
        $order = deliveryAgainWholesale();
        $sale = deliveryAgainStorefront();
        deliveryAgainWallet();
        $toSavar = ['area_id' => $this->savar->area_key];

        app(AmendWholesaleOrder::class)->handle($this->staff, $order, deliveryAgainRequest($order, null, $toSavar, seen: '2120.00'));
        app(AmendOrder::class)->handleForAccount($this->account->owner, $sale, deliveryAgainRequest($sale, null, $toSavar));

        // ৳90 and a kilogram at ৳30, beside ৳130 and the same kilogram.
        expect($order->refresh()->delivery->toDecimal())->toBe('120.00')
            ->and($sale->refresh()->delivery->toDecimal())->toBe('160.00');

        // Raised since: the order keeps the rate it moved at.
        app(ManageDeliveryCharges::class)->setZone($this->staff, DeliveryArea::SubDhaka, Money::fromDecimal('130.00'), Money::fromDecimal('500.00'));
        app(AmendWholesaleOrder::class)->handle($this->staff, $order, deliveryAgainRequest($order, 8));

        expect($order->refresh()->delivery->toDecimal())->toBe('180.00');
    });

    it('counts a quantity and an address changed together once', function () {
        $order = deliveryAgainWholesale();
        deliveryAgainWallet();

        app(AmendWholesaleOrder::class)->handle($this->staff, $order, deliveryAgainRequest($order, 8, ['area_id' => $this->savar->area_key]));

        // 4 kg to Savar: 130 and three times 30.
        expect($order->refresh()->delivery->toDecimal())->toBe('220.00')
            ->and($order->total->toDecimal())->toBe('4220.00')
            ->and(OrderRevision::query()->count())->toBe(1);
    });

    it('never moves money for an address on a total nobody was shown, or one the wallet cannot cover', function (?string $seen, string $credit, string $refusal) {
        $order = deliveryAgainWholesale();
        $wallet = deliveryAgainWallet($credit);

        expect(fn () => app(AmendWholesaleOrder::class)->handleForAccount($this->account->owner, $order, deliveryAgainRequest($order, null, ['area_id' => $this->savar->area_key], seen: $seen)))
            ->toThrow(fn (OrderRevisionRefused $refused) => expect($refused->refusal)->toBe($refusal));

        expect($order->refresh()->total->toDecimal())->toBe('2100.00')
            ->and($order->shipping_address['area'])->toBe('Mirpur')
            ->and($wallet->refresh()->total->toDecimal())->toBe($credit);
    })->with([
        'not shown' => [null, '5000.00', 'change_unseen'],
        'another total' => ['2100.00', '5000.00', 'change_repriced'],
        'an empty wallet' => ['2160.00', '10.00', 'wallet_short'],
    ]);

    it('lets a business whose wallet is short add money for its new address, and then moves it', function () {
        $order = deliveryAgainWholesale();
        $wallet = deliveryAgainWallet('10.00');
        $owner = $this->account->owner;

        $change = app(OpenWholesaleChange::class)
            ->handle($owner, $order, deliveryAgainRequest($order, null, ['area_id' => $this->savar->area_key], seen: '2160.00'), WholesaleChangeMethod::TopUp)['change'];

        expect($change->amount_due->toDecimal())->toBe('60.00')
            ->and($order->refresh()->total->toDecimal())->toBe('2100.00');

        websiteTestWallet($this->account, '100.00');
        app(FinishWholesaleChange::class)->fromWallet($owner, $change, Money::fromDecimal('2160.00'));

        expect($order->refresh()->total->toDecimal())->toBe('2160.00')
            ->and($order->shipping_address['city'])->toBe('Savar')
            ->and($wallet->refresh()->total->toDecimal())->toBe('50.00');
    });

    it('costs nothing to correct an address in the same zone', function (array $address) {
        $order = deliveryAgainWholesale();
        $address = array_map(fn (string $value) => $value === 'uttara' ? $this->uttara->area_key : $value, $address);

        $revision = app(AmendWholesaleOrder::class)->handleForAccount($this->account->owner, $order, deliveryAgainRequest($order, null, $address));

        expect($revision->total_difference->isZero())->toBeTrue()
            ->and($order->refresh()->delivery->toDecimal())->toBe('100.00');
    })->with(['the house' => [['line_1' => 'House 14, Road 5']], 'another area' => [['area_id' => 'uttara']]]);

    it('refuses a zone with no charge, and a place nobody knows', function (array $address, string $refusal) {
        $order = deliveryAgainWholesale();
        deliveryAgainWallet();
        $address = array_map(fn (string $value) => $value === 'far' ? $this->far->area_key : $value, $address);

        expect(app(AmendWholesaleOrder::class)->previewForAccount($this->account->owner, $order, deliveryAgainRequest($order, null, $address)))
            ->toMatchArray(['ok' => false, 'refusal' => $refusal]);
    })->with([
        'no charge' => [['area_id' => 'far'], 'delivery_not_configured'],
        'unknown' => [['district' => 'Nowhere', 'city' => 'Nowhere', 'area' => 'Nowhere'], 'delivery_place_unknown'],
    ]);

    it('keeps a charge staff typed, whatever changes after', function () {
        $order = deliveryAgainWholesale();
        deliveryAgainWallet();
        $amend = app(AmendWholesaleOrder::class);

        $amend->handle($this->staff, $order, deliveryAgainRequest($order, null, [], delivery: '50.00'));
        $amend->handle($this->staff, $order, deliveryAgainRequest($order, 8, ['area_id' => $this->savar->area_key]));

        expect($order->refresh()->delivery->toDecimal())->toBe('50.00')
            ->and($order->total->toDecimal())->toBe('4050.00');
    });

    it('keeps the charge of an order placed before delivery went by zone', function () {
        $order = deliveryAgainWholesale(['delivery_area' => null, 'delivery_district_id' => null, 'delivery_fee_rule_id' => null, 'delivery_breakdown' => null]);

        app(AmendWholesaleOrder::class)->handleForAccount($this->account->owner, $order, deliveryAgainRequest($order, null, ['area_id' => $this->savar->area_key]));

        expect($order->refresh()->delivery->toDecimal())->toBe('100.00')
            ->and($order->shipping_address['city'])->toBe('Savar');
    });

    it('leaves a delivery coupon worth what it was', function () {
        // ৳100 less ৳40.
        $order = deliveryAgainWholesale(['delivery' => Money::fromDecimal('60.00'), 'delivery_discount' => Money::fromDecimal('40.00'), 'total' => Money::fromDecimal('2060.00')], paid: false);
        $order->payment->forceFill(['amount' => Money::fromDecimal('2060.00')])->save();
        $order = wholesaleOpsPayOnline($order);
        deliveryAgainWallet();

        app(AmendWholesaleOrder::class)->handle($this->staff, $order, deliveryAgainRequest($order, 8));

        expect($order->refresh()->delivery->toDecimal())->toBe('100.00')
            ->and($order->total->toDecimal())->toBe('4100.00');
    });

    it('is paid for before its address may change what it costs', function () {
        $order = deliveryAgainWholesale(paid: false);
        $url = route('wholesale.orders.details', $order->public_id);

        $this->actingAs($this->account->owner)->post($url, deliveryAgainPost($order, $this->savar->area_key))
            ->assertSessionHasErrors(['revision' => __('orders.revision.refused.delivery_unpaid')]);
        $this->actingAs($this->account->owner)->post($url, deliveryAgainPost($order, $this->uttara->area_key))->assertSessionHasNoErrors();

        expect($order->refresh()->total->toDecimal())->toBe('2100.00')
            ->and($order->shipping_address['city'])->toBe('Uttara');
    });
});

describe('a storefront order', function () {
    it('asks its customer for the new charge on delivery', function () {
        $order = deliveryAgainStorefront();

        app(AmendOrder::class)->handleForAccount($this->account->owner, $order, deliveryAgainRequest($order, 8));

        expect($order->refresh()->delivery->toDecimal())->toBe('140.00')
            ->and($order->total->toDecimal())->toBe('16140.00')
            ->and($order->payment->amount->toDecimal())->toBe('16140.00');

        $revision = app(AmendOrder::class)->handleForAccount($this->account->owner, $order, deliveryAgainRequest($order, null, ['area_id' => $this->savar->area_key]));

        // 4 kg to Savar.
        expect($revision->payment_consequence)->toBe(RevisionPaymentConsequence::CodAmountUpdated)
            ->and($order->refresh()->delivery->toDecimal())->toBe('220.00')
            ->and($order->delivery_area)->toBe(DeliveryArea::SubDhaka)
            ->and($order->payment->amount->toDecimal())->toBe('16220.00')
            ->and($order->items()->sole()->quantity)->toBe(8);
    });

    it('never asks a customer who paid online again, and gives back what it costs less', function () {
        $paid = function (string $shipping, string $area): Order {
            $order = deliveryAgainStorefront('online', $shipping, $area);
            $order->payment->transitionTo(PaymentStatus::Initiated)->save();
            $order->payment->transitionTo(PaymentStatus::Paid);
            $order->payment->forceFill(['completed_at' => now(), 'gateway_reference' => 'da-'.Str::random(6)])->save();

            return $order->refresh();
        };
        $settings = app(SettingsRepository::class);
        $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
        $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
        $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);
        $amend = app(AmendOrder::class);

        $dearer = $paid('100.00', 'mirpur');
        $amend->handleForAccount($this->account->owner, $dearer, deliveryAgainRequest($dearer, null, ['area_id' => $this->savar->area_key]));

        expect($dearer->refresh()->total->toDecimal())->toBe('8100.00')
            ->and($dearer->delivery->toDecimal())->toBe('100.00')
            ->and($dearer->shipping_address['city'])->toBe('Savar')
            ->and(RefundRequest::query()->count())->toBe(0);

        $cheaper = $paid('160.00', 'savar');
        $revision = $amend->handleForAccount($this->account->owner, $cheaper, deliveryAgainRequest($cheaper, null, ['area_id' => $this->mirpur->area_key]));

        expect($revision->payment_consequence)->toBe(RevisionPaymentConsequence::RefundDue)
            ->and($cheaper->refresh()->delivery->toDecimal())->toBe('100.00')
            ->and(RefundRequest::query()->sole()->amount->toDecimal())->toBe('60.00');
    });

    it('changes with its address from the partner\'s window, which shows the total first', function () {
        $order = deliveryAgainStorefront();

        $this->actingAs($this->account->owner)
            ->postJson(route('store-orders.lines.preview', $order->public_id), deliveryAgainPost($order, $this->savar->area_key))
            ->assertOk()
            ->assertJsonPath('data.totals.delivery.amount', '160.00')
            ->assertJsonPath('data.totals.total.amount', '8160.00');

        $this->actingAs($this->account->owner)
            ->post(route('store-orders.details', $order->public_id), deliveryAgainPost($order, $this->savar->area_key))
            ->assertSessionHasNoErrors();

        expect($order->refresh()->total->toDecimal())->toBe('8160.00');
    });

    it('is not changed in place on staff\'s page, where no new total is shown', function () {
        $order = deliveryAgainStorefront();

        $this->actingAs($this->staff)
            ->post(route('admin.orders.revisions.details', $order->public_id), deliveryAgainPost($order, $this->savar->area_key))
            ->assertSessionHasErrors(['revision' => __('orders.revision.refused.delivery_changes')]);

        expect($order->refresh()->total->toDecimal())->toBe('8100.00');
    });

    it('follows the address for staff who may not change prices', function () {
        $order = deliveryAgainStorefront();
        $clerk = User::factory()->staff()->withTwoFactor()->create();
        $clerk->givePermissionTo('order.edit_address');

        app(AmendOrder::class)->handle($clerk, $order, deliveryAgainRequest($order, null, ['area_id' => $this->savar->area_key]));

        expect($order->refresh()->delivery->toDecimal())->toBe('160.00');
    });
});
