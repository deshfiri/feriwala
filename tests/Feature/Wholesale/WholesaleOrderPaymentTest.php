<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Account\Enums\AddressType;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Actions\ProcessRefund;
use App\Domain\Billing\Actions\SetDeliveryWeightSettings;
use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Billing\Enums\CouponScope;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\RedemptionStatus;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Exceptions\RefundRefused;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponRedemption;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\PaymentLog;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Catalog\Enums\PackageScope;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Actions\ReleaseExpiredReservations;
use App\Domain\Inventory\Actions\ReversePartnerPurchase;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\PartnerStockMovement;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\PartnerStock;
use App\Domain\Inventory\PartnerStockReservations;
use App\Domain\Inventory\ReservationWindows;
use App\Domain\Inventory\StockEnforcement;
use App\Domain\Inventory\StockLedger;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\AdvanceOrderFulfilmentStatus;
use App\Domain\Order\Actions\AdvanceOrderStep;
use App\Domain\Order\Actions\CancelPaidWholesaleOrder;
use App\Domain\Order\Actions\CancelUnpaidOrder;
use App\Domain\Order\Actions\ExpireUnpaidOrders;
use App\Domain\Order\Actions\HoldOrder;
use App\Domain\Order\Actions\PlaceWholesaleOrder;
use App\Domain\Order\Actions\ReleaseOrderHold;
use App\Domain\Order\Enums\IntendedResaleChannel;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\UnpaidOrderCancellation;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderHoldReservation;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Package\Enums\UserPackageStatus;
use App\Domain\Package\Models\Package;
use App\Domain\Package\Models\UserPackage;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Supplier\SupplierStockReservations;
use App\Domain\Wallet\Actions\OpenWallet;
use App\Domain\Wallet\Data\PostingContext;
use App\Domain\Wallet\Enums\LedgerTransactionType;
use App\Domain\Wallet\Models\LedgerEntry;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\WalletService;
use App\Domain\Wholesale\Actions\ConfirmCheckout;
use App\Domain\Wholesale\Actions\OpenCart;
use App\Domain\Wholesale\Actions\SaveCheckoutAddress;
use App\Domain\Wholesale\Exceptions\CheckoutRefused;
use App\Domain\Wholesale\Models\Cart;
use App\Domain\Wholesale\Queries\PriceCheckout;
use App\Models\User;
use App\Support\Concurrency\DistributedLock;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\Gateways\TestPayGateway;

/*
 * Paying for an ERP wholesale order (P4-9, P4-10, P4-11, P4-14, §14, §19.1, §26.4).
 *
 * A confirmed checkout becomes exactly one order waiting for its one payment, with
 * its stock reserved for the ordering account and every line snapshotted as the
 * server priced it. The payment's outcome decides the rest, once, however many
 * times the gateway says so:
 *
 *   - settled inside the window — the stock is committed, the same order moves to
 *     paid, and only then is the invoice issued;
 *   - failed, cancelled or out of time — the order is cancelled and its stock given
 *     back exactly once;
 *   - confirmed after the window — reconciliation, never a paid or held order;
 *   - settled but its stock is gone — held for review, with no invoice.
 */

beforeEach(function () {
    // Wholesale coupons need the profit rule for all products (D124).
    testWholesaleProfitRule();
    $this->seed(RolesAndPermissionsSeeder::class);

    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    // One closure for every gateway call, reading what the test says the gateway
    // answers now: a second Http::fake() would be merged and silently ignored. An
    // object, so a helper can change the answer through test().
    $this->validation = new ArrayObject(['status' => 'VALID', 'currency_amount' => '20000.00', 'currency_type' => 'BDT']);
    $this->gateway = new ArrayObject(['reachable' => true]);

    Http::fake(function (ClientRequest $request) {
        if (str_contains($request->url(), 'gwprocess')) {
            if (! $this->gateway['reachable']) {
                throw new ConnectionException('Connection refused');
            }

            return Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://pay.test/go', 'sessionkey' => 'session-1']);
        }

        return Http::response($this->validation->getArrayCopy());
    });

    $this->package = wholesaleOrderPackage();
    $this->karim = wholesaleOrderAccount($this->package);
    $this->rahim = wholesaleOrderAccount($this->package);

    $this->category = Category::create(['name' => 'Kitchen']);
    $this->warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);

    // Ten kettles at 2,000 taka: 20,000 taka.
    $this->kettle = wholesaleOrderProduct('Electric kettle', 'FW-KT', '2000.00');
    $this->stock = wholesaleOrderStock($this->kettle, 50);

    wholesaleOrderCart($this->karim, [[$this->kettle, 10]]);
});

function wholesaleOrderPackage(): Package
{
    return Package::create([
        'slug' => 'order-'.Str::lower(Str::random(8)),
        'name' => 'Order package',
        'fee' => Money::fromDecimal('5000.00', Currency::BDT),
        'currency_code' => 'BDT',
        'is_active' => true,
        'is_public' => true,
    ]);
}

function wholesaleOrderAccount(Package $package): BusinessAccount
{
    $account = testBusinessAccount(AccountStatus::Active);

    $subscription = UserPackage::create([
        'business_account_id' => $account->id,
        'package_id' => $package->id,
        'status' => UserPackageStatus::Active,
        'started_at' => now()->subDay(),
        'expires_at' => now()->addYear(),
        'paid_fee' => Money::fromDecimal('5000.00', Currency::BDT),
        'currency_code' => 'BDT',
    ]);

    $account->forceFill(['current_user_package_id' => $subscription->id])->save();

    return $account->refresh();
}

function wholesaleOrderProduct(string $name, string $sku, string $price): Product
{
    return Product::create([
        'name' => $name,
        'sku' => $sku,
        'category_id' => test()->category->id,
        'base_cost' => Money::fromDecimal('500.00', Currency::BDT),
        'wholesale_price' => Money::fromDecimal($price, Currency::BDT),
        'min_order_quantity' => 1,
        'status' => ProductStatus::Active,
        'wholesale_status' => ProductStatus::WholesaleEnabled,
        'package_scope' => PackageScope::AllPackages,
    ]);
}

function wholesaleOrderStock(Product $product, int $units): StockItem
{
    $item = StockItem::create(['warehouse_id' => test()->warehouse->id, 'product_id' => $product->id]);
    app(StockLedger::class)->move($item, null, StockBucket::Available, $units, StockMovementType::Adjustment);

    return $item;
}

/**
 * Fill an account owner's cart, give it both addresses and confirm the checkout.
 *
 * @param  array<int, array{0: Product, 1: int}>  $lines
 */
function wholesaleOrderCart(BusinessAccount $account, array $lines): void
{
    test()->actingAs($account->owner);

    foreach ($lines as [$product, $quantity]) {
        test()->post(route('wholesale.cart.items.store'), ['product' => $product->slug, 'quantity' => $quantity])
            ->assertSessionHasNoErrors();
    }

    $address = [
        'contact_name' => 'Karim Uddin',
        'contact_mobile' => '01712345678',
        'line_1' => 'House 12, Road 5',
        'area' => 'Mirpur',
        'city' => 'Dhaka',
        'postcode' => '1216',
    ];

    wholesaleTestDelivery();
    app(SaveCheckoutAddress::class)->handle($account->owner, AddressType::Billing, $address);
    app(SaveCheckoutAddress::class)->handle($account->owner, AddressType::Shipping, $address);

    wholesaleOrderConfirm($account);
}

function wholesaleOrderConfirm(BusinessAccount $account): void
{
    app(ConfirmCheckout::class)->handle($account->owner, $account, 'sslcommerz', wholesaleOrderFingerprint($account));
}

function wholesaleOrderFingerprint(?BusinessAccount $account = null): string
{
    $account ??= test()->karim;

    return app(PriceCheckout::class)->quote(app(OpenCart::class)->find($account->owner, $account), $account)->fingerprint();
}

function wholesaleOrderCartOf(?BusinessAccount $account = null): Cart
{
    return Cart::query()->where('business_account_id', ($account ?? test()->karim)->id)->sole();
}

/**
 * @param  array<string, mixed>  $payload
 */
function wholesaleOrderPlace(array $payload = []): TestResponse
{
    return test()->post(route('wholesale.orders.store'), [
        'fingerprint' => wholesaleOrderFingerprint(),
        ...$payload,
    ]);
}

/**
 * Place Karim's order, and have the gateway answer about its payment from now on.
 */
function wholesaleOrderPlaced(): Order
{
    wholesaleOrderPlace()->assertSessionHasNoErrors()->assertRedirect('https://pay.test/go');

    $order = Order::query()->where('business_account_id', test()->karim->id)->sole();
    test()->validation['tran_id'] = $order->payment?->reference;

    return $order;
}

/**
 * A notification signed the way SSLCommerz signs it, with the store password "pass".
 *
 * @return array<string, string>
 */
function wholesaleOrderIpn(string $reference, string $valId = 'val-1'): array
{
    $fields = ['tran_id' => $reference, 'val_id' => $valId, 'status' => 'VALID'];

    $signed = [...$fields, 'store_passwd' => md5('pass')];
    ksort($signed);

    return $fields + [
        'verify_key' => 'tran_id,val_id,status',
        'verify_sign' => md5(implode('&', array_map(fn (string $key, string $value) => $key.'='.$value, array_keys($signed), $signed))),
    ];
}

function wholesaleOrderNotify(Order $order): TestResponse
{
    return test()->post(route('webhooks.payment', 'sslcommerz'), wholesaleOrderIpn((string) $order->payment?->reference));
}

/** What the scheduler runs every minute over unpaid orders and over stock. */
function wholesaleOrderSweep(): void
{
    app(ExpireUnpaidOrders::class)->handle();
    app(ReleaseExpiredReservations::class)->handle();
}

function wholesaleOrderMovements(StockMovementType $type): int
{
    return DB::table('stock_movements')->where('stock_item_id', test()->stock->id)->where('type', $type->value)->count();
}

describe('placing the order (P4-9, P4-10)', function () {
    it('turns the confirmed checkout into one order waiting for its payment, with its stock reserved', function () {
        $order = wholesaleOrderPlaced();
        $payment = $order->payment;
        $line = $order->items()->sole();
        $reservation = $line->stockReservation;

        expect($order->source->value)->toBe('erp_wholesale')
            ->and($order->status)->toBe(OrderStatus::PaymentPending)
            ->and($order->placed_by)->toBe($this->karim->owner_id)
            ->and($order->cart_id)->toBe(wholesaleOrderCartOf()->id)
            ->and($order->total->toDecimal())->toBe('20000.00')
            ->and($order->subtotal->toDecimal())->toBe('20000.00')
            ->and($order->shipping_address['city'])->toBe('Dhaka')
            ->and($order->customer['business_name'])->toBe($this->karim->name);

        expect($line->sku)->toBe('FW-KT')
            ->and($line->product_name)->toBe('Electric kettle')
            ->and($line->quantity)->toBe(10)
            ->and($line->unit_price->toDecimal())->toBe('2000.00')
            ->and($line->line_total->toDecimal())->toBe('20000.00');

        // Reserved through the P3 service, for the ordering account, all from one warehouse.
        expect($reservation)->not->toBeNull()
            ->and($reservation->status)->toBe(StockReservationStatus::Active)
            ->and($reservation->business_account_id)->toBe($this->karim->id)
            ->and($reservation->reference)->toBe($order->reference.'-L1')
            ->and($this->stock->refresh()->reserved)->toBe(10)
            ->and($this->stock->available)->toBe(40);

        // One payment for it, opened at the gateway, closing a margin before the stock is released.
        expect($payment->purpose)->toBe(PaymentPurpose::WholesaleOrder)
            ->and($payment->status)->toBe(PaymentStatus::Initiated)
            ->and($payment->amount->toDecimal())->toBe('20000.00')
            ->and($payment->gateway)->toBe('sslcommerz')
            ->and($payment->gateway_mode)->toBe('sandbox')
            ->and($payment->payable_id)->toBe($order->id)
            ->and($payment->expires_at->equalTo($reservation->expires_at->subSeconds(PlaceWholesaleOrder::SETTLEMENT_MARGIN_SECONDS)))->toBeTrue()
            ->and($payment->allocations->pluck('type')->all())->toBe([AllocationType::WholesaleGoods]);

        // No invoice for an order nobody has paid for (P4-11).
        expect(Invoice::query()->count())->toBe(0);

        $history = $order->statusHistory()->sole();

        expect($history->previous_status)->toBeNull()
            ->and($history->new_status)->toBe(OrderStatus::PaymentPending)
            ->and($history->source)->toBe(OrderStatusChangeSource::Checkout)
            ->and($history->changed_by)->toBe($this->karim->owner_id);
    });

    it('keeps the wholesale minimum order rules it was placed under (D116)', function () {
        config()->set('wholesale.minimum_order_enabled_by_default', true);

        expect(wholesaleOrderPlaced()->wholesale_minimums)->toBe([
            'enabled' => true,
            'per_product' => 3,
            'order_amount' => '500.00',
            'order_quantity' => 6,
            'logic' => 'or',
        ]);
    });

    it('tells an Inertia visit to leave for the gateway with a full page load', function () {
        $this->withHeader('X-Inertia', 'true')
            ->post(route('wholesale.orders.store'), ['fingerprint' => wholesaleOrderFingerprint()])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', 'https://pay.test/go');
    });

    it('never charges a price, total, tax, discount or quantity sent by the browser', function () {
        wholesaleOrderPlace([
            'total' => 100,
            'total_minor' => 100,
            'unit_price_minor' => 1,
            'quantity' => 1,
            'discount_minor' => 1999900,
            'tax_minor' => 0,
            'status' => 'paid',
        ])->assertRedirect('https://pay.test/go');

        $order = Order::query()->sole();

        expect($order->total->toDecimal())->toBe('20000.00')
            ->and($order->status)->toBe(OrderStatus::PaymentPending)
            ->and($order->items()->sole()->quantity)->toBe(10)
            ->and($order->payment?->amount->toDecimal())->toBe('20000.00');

        Http::assertSent(fn (ClientRequest $request) => str_contains($request->url(), 'gwprocess')
            && $request['total_amount'] === '20000.00');
    });

    it('snapshots each line\'s discount and tax, and the order adds up', function () {
        $coupon = Coupon::create([
            'code' => 'BULK500',
            'name' => 'Bulk buyer',
            'discount_type' => DiscountType::Fixed,
            'value' => 0,
            'amount' => Money::fromDecimal('500.00'),
            'currency_code' => 'BDT',
            'applies_to' => CouponScope::WholesaleOrder,
            'effective_from' => now()->subDay(),
            'is_active' => true,
        ]);

        $this->put(route('wholesale.checkout.coupon.apply'), ['code' => $coupon->code])->assertSessionHasNoErrors();
        wholesaleOrderConfirm($this->karim);

        $order = wholesaleOrderPlaced();
        $line = $order->items()->sole();

        expect($order->discount->toDecimal())->toBe('500.00')
            ->and($order->coupon_code)->toBe('BULK500')
            ->and($order->total->toDecimal())->toBe('19500.00')
            ->and($line->discount->toDecimal())->toBe('500.00')
            ->and($line->line_total->toDecimal())->toBe('19500.00')
            ->and($order->payment?->amount->toDecimal())->toBe('19500.00')
            ->and($order->payment?->allocations->pluck('type')->all())->toBe([AllocationType::WholesaleGoods, AllocationType::Discount])
            ->and(CouponRedemption::query()->where('payment_id', $order->payment_id)->sole()->status)->toBe(RedemptionStatus::Reserved);
    });

    it('charges delivery by zone and weight, and keeps what it was priced by (D160)', function () {
        FeeRule::query()->update(['is_active' => false]);
        wholesaleTestDelivery('60.00');
        // Ten kettles at 1.2 kg: eleven kilograms over the first.
        $this->kettle->forceFill(['shipping_weight_grams' => 1200])->save();
        app(SetDeliveryWeightSettings::class)->handle(User::factory()->create(), 1000, 0, [
            'inside_dhaka' => Money::fromDecimal('15.00'),
            'sub_dhaka' => Money::fromDecimal('0.00'),
            'outside_dhaka' => Money::fromDecimal('0.00'),
        ]);
        wholesaleOrderConfirm($this->karim);

        $order = wholesaleOrderPlaced();
        $rule = FeeRule::query()->where('fee_type', FeeType::CustomerDeliveryInsideDhaka->value)->where('is_active', true)->sole();

        expect($order->delivery->toDecimal())->toBe('225.00')
            ->and($order->total->toDecimal())->toBe('20225.00')
            ->and($order->payment?->amount->toDecimal())->toBe('20225.00')
            ->and($order->delivery_area)->toBe(DeliveryArea::InsideDhaka)
            ->and($order->delivery_district_id)->not->toBeNull()
            ->and($order->delivery_fee_rule_id)->toBe($rule->id)
            ->and($order->delivery_breakdown)->not->toBeNull();

        $this->get(route('wholesale.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.totals.delivery.amount', '225.00')
                ->where('order.totals.delivery_area', DeliveryArea::InsideDhaka->label()));
    });

    it('places nothing once the zone\'s charge is gone, even where delivery was free (D160)', function () {
        FeeRule::query()->update(['is_active' => false]);

        wholesaleOrderPlace()->assertSessionHasErrors(['addresses' => __('wholesale.refused.delivery_not_configured')]);

        expect(Order::query()->count())->toBe(0)
            ->and(Payment::query()->count())->toBe(0);
    });

    it('refuses a checkout nobody confirmed, keeping nothing', function () {
        app(ConfirmCheckout::class)->withdraw($this->karim->owner, $this->karim);

        wholesaleOrderPlace()->assertSessionHasErrors(['confirmation' => __('orders.refused.checkout_not_confirmed')]);

        expect(Order::query()->count())->toBe(0)
            ->and(Payment::query()->count())->toBe(0)
            ->and(StockReservation::query()->count())->toBe(0);
    });

    it('refuses a checkout that changed after it was confirmed', function () {
        $seen = wholesaleOrderFingerprint();

        // Somebody changes the quantity after confirming: the confirmation no longer stands.
        $this->post(route('wholesale.cart.items.store'), ['product' => $this->kettle->slug, 'quantity' => 12]);

        $this->post(route('wholesale.orders.store'), ['fingerprint' => $seen])
            ->assertSessionHasErrors(['fingerprint' => __('wholesale.refused.checkout_changed')]);

        expect(Order::query()->count())->toBe(0)
            ->and(Payment::query()->count())->toBe(0)
            ->and(StockReservation::query()->count())->toBe(0);
    });

    it('refuses a summary other than the one on the page', function () {
        $this->post(route('wholesale.orders.store'), ['fingerprint' => str_repeat('a', 64)])
            ->assertSessionHasErrors('fingerprint');

        expect(Order::query()->count())->toBe(0);
    });

    it('answers a repeated submission of one confirmation with the same order', function () {
        wholesaleOrderPlace()->assertRedirect('https://pay.test/go');
        wholesaleOrderPlace();
        wholesaleOrderPlace();

        expect(Order::query()->count())->toBe(1)
            ->and(Payment::query()->count())->toBe(1)
            ->and(StockReservation::query()->count())->toBe(1)
            ->and($this->stock->refresh()->reserved)->toBe(10);
    });

    it('refuses another order from a cart whose order is still waiting for payment', function () {
        wholesaleOrderPlaced();

        // A fresh confirmation of the same cart is a new confirmation…
        app(ConfirmCheckout::class)->withdraw($this->karim->owner, $this->karim);
        $this->travel(1)->seconds();
        wholesaleOrderConfirm($this->karim);

        // …but the cart already has an order waiting.
        wholesaleOrderPlace()->assertSessionHasErrors(['order' => __('orders.refused.awaiting_payment')]);

        expect(Order::query()->count())->toBe(1)
            ->and(StockReservation::query()->count())->toBe(1);
    });

    it('rolls everything back when one line\'s stock goes between the checkout and the order', function () {
        $teaSet = wholesaleOrderProduct('Tea set', 'FW-TS', '1000.00');
        $teaStock = wholesaleOrderStock($teaSet, 20);

        $this->post(route('wholesale.cart.items.store'), ['product' => $teaSet->slug, 'quantity' => 5])->assertSessionHasNoErrors();
        wholesaleOrderConfirm($this->karim);

        // The first line reserves; the second finds its stock gone.
        app()->instance(StockReservations::class, new class(app(StockLedger::class), app(DistributedLock::class), app(ReservationWindows::class), app(DatabaseManager::class), app(SupplierStockReservations::class), app(PartnerStockReservations::class)) extends StockReservations
        {
            public int $calls = 0;

            public function reserve(Product $product, ?ProductVariant $variant, int $quantity, ReservationKind $kind, string $reference, ?BusinessAccount $account = null, ?int $warehouseId = null): StockReservation
            {
                if (++$this->calls === 2) {
                    throw InventoryRefused::outOfStock($product->sku, $quantity, 0);
                }

                return parent::reserve($product, $variant, $quantity, $kind, $reference, $account, $warehouseId);
            }
        });

        wholesaleOrderPlace()->assertSessionHasErrors(['stock' => __('orders.refused.stock_unavailable')]);

        expect(Order::query()->count())->toBe(0)
            ->and(DB::table('order_items')->count())->toBe(0)
            ->and(Payment::query()->count())->toBe(0)
            ->and(StockReservation::query()->count())->toBe(0)
            ->and($this->stock->refresh()->reserved)->toBe(0)
            ->and($this->stock->available)->toBe(50)
            ->and($teaStock->refresh()->reserved)->toBe(0);
    });

    it('still places the order when a line\'s stock is gone and stock does not block orders', function () {
        $teaSet = wholesaleOrderProduct('Tea set', 'FW-TS', '1000.00');
        wholesaleOrderStock($teaSet, 20);

        $this->post(route('wholesale.cart.items.store'), ['product' => $teaSet->slug, 'quantity' => 5])->assertSessionHasNoErrors();
        wholesaleOrderConfirm($this->karim);

        app(StockEnforcement::class)->switchTo(false, $this->karim->owner, 'Partners must always be able to order.');

        app()->instance(StockReservations::class, new class(app(StockLedger::class), app(DistributedLock::class), app(ReservationWindows::class), app(DatabaseManager::class), app(SupplierStockReservations::class), app(PartnerStockReservations::class)) extends StockReservations
        {
            public int $calls = 0;

            public function reserve(Product $product, ?ProductVariant $variant, int $quantity, ReservationKind $kind, string $reference, ?BusinessAccount $account = null, ?int $warehouseId = null): StockReservation
            {
                if (++$this->calls === 2) {
                    throw InventoryRefused::outOfStock($product->sku, $quantity, 0);
                }

                return parent::reserve($product, $variant, $quantity, $kind, $reference, $account, $warehouseId);
            }
        });

        wholesaleOrderPlace()->assertSessionHasNoErrors();

        expect(Order::query()->count())->toBe(1)
            ->and(DB::table('order_items')->whereNull('stock_reservation_id')->count())->toBe(1)
            ->and(DB::table('order_items')->whereNotNull('stock_reservation_id')->count())->toBe(1);
    });

    it('is only for an account whose package includes wholesale', function () {
        // A subscription keeps the terms it was taken on (§8.3), so the package is
        // without wholesale before this account subscribes, not switched off after.
        $package = wholesaleOrderPackage();
        $package->features()->create(['feature' => PackageFeature::WholesaleEnabled->value, 'value' => '0']);
        $account = wholesaleOrderAccount($package);

        // Such an account cannot even confirm a checkout, and the order route
        // refuses it before looking at one.
        $this->actingAs($account->owner)->post(route('wholesale.orders.store'), ['fingerprint' => str_repeat('f', 64)])->assertForbidden();

        expect(Order::query()->count())->toBe(0)
            ->and(StockReservation::query()->count())->toBe(0);
    });
});

describe('placing in one step from the checkout page (amended 2026-12-13)', function () {
    it('goes straight to the payment page when online payment is chosen, with no separate confirmation', function () {
        app(ConfirmCheckout::class)->withdraw($this->karim->owner, $this->karim);

        wholesaleOrderPlace(['payment_method' => 'sslcommerz'])
            ->assertSessionHasNoErrors()
            ->assertRedirect('https://pay.test/go');

        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        expect($order->status)->toBe(OrderStatus::PaymentPending)
            ->and($order->payment->gateway)->toBe('sslcommerz')
            ->and(wholesaleOrderCartOf()->payment_method)->toBe('sslcommerz');
    });

    it('takes the wallet balance and places the order at once when the wallet is chosen', function () {
        $wallet = wholesaleOrderWalletFunded('0.00', '25000.00');
        app(ConfirmCheckout::class)->withdraw($this->karim->owner, $this->karim);

        wholesaleOrderPlace(['payment_method' => 'wallet'])->assertSessionHasNoErrors()->assertRedirect();

        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        expect($order->status)->toBe(OrderStatus::Paid)
            ->and($order->payment->status)->toBe(PaymentStatus::Paid)
            ->and($wallet->refresh()->total->toDecimal())->toBe('5000.00');
    });

    it('places one order however many times the button is pressed', function () {
        app(ConfirmCheckout::class)->withdraw($this->karim->owner, $this->karim);

        wholesaleOrderPlace(['payment_method' => 'sslcommerz'])->assertSessionHasNoErrors();
        wholesaleOrderPlace(['payment_method' => 'sslcommerz']);

        expect(Order::query()->where('business_account_id', $this->karim->id)->count())->toBe(1);
    });

    it('refuses a wallet that cannot cover the order, placing nothing', function () {
        wholesaleOrderWalletFunded('0.00', '100.00');
        app(ConfirmCheckout::class)->withdraw($this->karim->owner, $this->karim);

        wholesaleOrderPlace(['payment_method' => 'wallet'])
            ->assertSessionHasErrors(['payment_method' => __('orders.refused.wallet_insufficient')]);

        expect(Order::query()->count())->toBe(0)
            ->and(StockReservation::query()->count())->toBe(0);
    });
});

describe('the intended resale channel (P4-14)', function () {
    it('records the channel for reporting and charges, reserves and allows exactly the same', function () {
        wholesaleOrderPlace(['intended_resale_channel' => 'marketplace'])->assertRedirect('https://pay.test/go');

        $order = Order::query()->sole();

        expect($order->intended_resale_channel)->toBe(IntendedResaleChannel::Marketplace)
            ->and($order->total->toDecimal())->toBe('20000.00')
            ->and($order->payment?->amount->toDecimal())->toBe('20000.00')
            ->and($this->stock->refresh()->reserved)->toBe(10);

        $this->get(route('wholesale.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.intended_resale_channel', 'marketplace'));
    });

    it('is optional', function () {
        wholesaleOrderPlace()->assertRedirect('https://pay.test/go');

        expect(Order::query()->sole()->intended_resale_channel)->toBeNull();
    });

    it('refuses a channel that is not one of the choices', function () {
        wholesaleOrderPlace(['intended_resale_channel' => 'black_market'])->assertSessionHasErrors('intended_resale_channel');

        expect(Order::query()->count())->toBe(0);
    });

    it('cannot be rewritten once the order is placed', function () {
        $order = wholesaleOrderPlaced();

        expect(fn () => DB::transaction(fn () => DB::table('orders')->whereKey($order->id)->update(['intended_resale_channel' => 'other'])))
            ->toThrow(QueryException::class);
    });
});

describe('paying (P4-9, P4-11)', function () {
    it('settles on the notification: commits the stock, pays the same order, issues its invoice and empties the cart', function () {
        $order = wholesaleOrderPlaced();

        wholesaleOrderNotify($order)->assertOk();

        $order->refresh();
        $payment = $order->payment;
        $invoice = Invoice::query()->where('payment_id', $payment?->id)->sole();

        expect($payment?->status)->toBe(PaymentStatus::Paid)
            ->and($order->status)->toBe(OrderStatus::Paid)
            ->and($order->paid_at)->not->toBeNull()
            ->and($order->items()->sole()->stockReservation?->status)->toBe(StockReservationStatus::Committed)
            ->and($this->stock->refresh()->processing)->toBe(10)
            ->and($this->stock->reserved)->toBe(0)
            ->and($invoice->total->toDecimal())->toBe('20000.00')
            ->and($invoice->purpose)->toBe(PaymentPurpose::WholesaleOrder)
            ->and($invoice->lines->pluck('type')->all())->toBe(['wholesale_goods'])
            ->and($order->statusHistory->pluck('new_status')->all())->toBe([OrderStatus::PaymentPending, OrderStatus::Paid])
            ->and($order->statusHistory->last()?->source)->toBe(OrderStatusChangeSource::PaymentGateway)
            ->and(wholesaleOrderCartOf()->items()->count())->toBe(0)
            ->and(wholesaleOrderCartOf()->confirmed_at)->toBeNull();
    });

    it('answers every repeated callback without committing, invoicing or moving anything again', function () {
        $order = wholesaleOrderPlaced();

        wholesaleOrderNotify($order);
        wholesaleOrderNotify($order);
        $this->get(route('wholesale.orders.payment.return', ['order' => $order->public_id, ...wholesaleOrderIpn((string) $order->payment?->reference)]));
        app(ExpireUnpaidOrders::class)->handle();

        expect(Order::query()->count())->toBe(1)
            ->and(Payment::query()->count())->toBe(1)
            ->and(Invoice::query()->count())->toBe(1)
            ->and(StockReservation::query()->count())->toBe(1)
            ->and(wholesaleOrderMovements(StockMovementType::ReservationCommitted))->toBe(1)
            ->and($order->refresh()->statusHistory()->count())->toBe(2)
            ->and($this->stock->refresh()->processing)->toBe(10);
    });

    it('settles on the way back from the gateway and shows the order paid, with its invoice', function () {
        $order = wholesaleOrderPlaced();

        $this->get(route('wholesale.orders.payment.return', ['order' => $order->public_id, ...wholesaleOrderIpn((string) $order->payment?->reference)]))
            ->assertRedirect(route('wholesale.orders.show', $order->public_id));

        $invoice = Invoice::query()->sole();

        $this->get(route('wholesale.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.status', 'paid')
                ->where('order.payment_state', 'paid')
                ->where('order.stock.state', 'committed')
                ->where('order.invoice.number', $invoice->number)
                ->where('order.timeline.1.note', __('orders.notes.paid'))
                ->where('can.pay', false)
                ->where('can.cancel', true)
                // Paid and not yet processed: Cancel order refunds it to the wallet.
                ->where('can.cancel_refunds', true));

        // And from the invoice back to the order.
        $this->get(route('subscription.invoices.show', $invoice->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('invoice.order.id', $order->public_id)
                ->where('invoice.order.reference', $order->reference));
    });

    it('does not settle on a return the gateway will not confirm', function () {
        $order = wholesaleOrderPlaced();
        $this->validation['status'] = 'INVALID_TRANSACTION';

        $this->get(route('wholesale.orders.payment.return', ['order' => $order->public_id, ...wholesaleOrderIpn((string) $order->payment?->reference)]))
            ->assertRedirect(route('wholesale.orders.show', $order->public_id));

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->payment?->status)->toBe(PaymentStatus::Failed)
            ->and(Invoice::query()->count())->toBe(0)
            ->and($this->stock->refresh()->available)->toBe(50);
    });

    it('never pays for an order when the gateway reports a different amount', function () {
        $order = wholesaleOrderPlaced();
        $this->validation['currency_amount'] = '1.00';

        wholesaleOrderNotify($order);

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->payment?->status)->toBe(PaymentStatus::Failed)
            ->and(Invoice::query()->count())->toBe(0);
    });

    it('keeps the order and offers payment again when the gateway cannot be reached', function () {
        $this->gateway['reachable'] = false;

        wholesaleOrderPlace()->assertSessionHasNoErrors();

        $order = Order::query()->sole();

        expect($order->status)->toBe(OrderStatus::PaymentPending)
            ->and($order->payment?->status)->toBe(PaymentStatus::Draft)
            ->and($this->stock->refresh()->reserved)->toBe(10)
            ->and(PaymentLog::query()->where('event', 'initiate')->where('outcome', 'unavailable')->count())->toBe(1);

        $this->get(route('wholesale.orders.show', $order->public_id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.pay', true)->where('order.payment.window_open', true));

        // Once it answers again, the same payment goes to the gateway.
        $this->gateway['reachable'] = true;

        $this->post(route('wholesale.orders.payment.store', $order->public_id))->assertRedirect('https://pay.test/go');

        expect(Payment::query()->count())->toBe(1)
            ->and($order->refresh()->payment?->status)->toBe(PaymentStatus::Initiated);
    });

    it('continues to payment for the same payment while the window is open', function () {
        $order = wholesaleOrderPlaced();

        $this->post(route('wholesale.orders.payment.store', $order->public_id))->assertRedirect('https://pay.test/go');

        expect(Payment::query()->count())->toBe(1);

        $this->travelTo($order->payment?->expires_at->addSecond());

        $this->post(route('wholesale.orders.payment.store', $order->public_id))
            ->assertSessionHasErrors(['order' => __('orders.refused.payment_window_closed')]);
    });
});

describe('failed, cancelled and expired payments (P4-10)', function () {
    it('keeps the order waiting and its stock held when the person comes back from a failed or cancelled payment', function () {
        // A failure or cancel address is only a claim, and one anybody can send a
        // signed-in buyer to. It cancels nothing; the buyer, the gateway's
        // confirmed answer or the payment window does.
        $order = wholesaleOrderPlaced();

        $this->get(route('wholesale.orders.payment.failed', $order->public_id))
            ->assertRedirect(route('wholesale.orders.show', $order->public_id));
        $this->get(route('wholesale.orders.payment.cancelled', $order->public_id))
            ->assertRedirect(route('wholesale.orders.show', $order->public_id));

        expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending)
            ->and($order->payment?->status)->toBe(PaymentStatus::Initiated)
            ->and($this->stock->refresh()->reserved)->toBe(10)
            ->and(Http::recorded(fn (ClientRequest $request) => str_contains($request->url(), 'validationserverAPI')))->toHaveCount(0);

        $this->get(route('wholesale.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.pay', true)->where('can.cancel', true));
    });

    it('cancels the order and gives its stock back when the buyer cancels it after backing out at the gateway', function () {
        $order = wholesaleOrderPlaced();

        $this->get(route('wholesale.orders.payment.cancelled', $order->public_id));
        $this->post(route('wholesale.orders.cancellation.store', $order->public_id))->assertSessionHasNoErrors();

        $order->refresh();

        expect($order->status)->toBe(OrderStatus::Cancelled)
            ->and($order->payment?->status)->toBe(PaymentStatus::Cancelled)
            ->and($order->items()->sole()->stockReservation?->status)->toBe(StockReservationStatus::Released)
            ->and($this->stock->refresh()->available)->toBe(50)
            // The lines stay for another try; the confirmation does not.
            ->and(wholesaleOrderCartOf()->items()->count())->toBe(1)
            ->and(wholesaleOrderCartOf()->confirmed_at)->toBeNull();
    });

    it('cancels the order when the gateway itself confirms a signed failure', function () {
        $order = wholesaleOrderPlaced();
        $this->validation['status'] = 'FAILED';

        $this->get(route('wholesale.orders.payment.failed', ['order' => $order->public_id, ...wholesaleOrderIpn((string) $order->payment?->reference)]));

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->payment?->status)->toBe(PaymentStatus::Failed)
            ->and($this->stock->refresh()->available)->toBe(50);
    });

    it('settles when the gateway posts the buyer back, with no session or form token, and writes no cookie', function () {
        $order = wholesaleOrderPlaced();
        $this->app['auth']->forgetGuards();

        $response = $this->post(route('wholesale.orders.payment.return', $order->public_id), wholesaleOrderIpn((string) $order->payment?->reference));

        $response->assertStatus(303)->assertRedirect(route('wholesale.orders.payment.return', $order->public_id));

        expect($response->headers->getCookies())->toBe([])
            ->and($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(Invoice::query()->count())->toBe(1);
    });

    it('ignores a posted return with a broken signature or naming another payment', function () {
        $order = wholesaleOrderPlaced();
        $this->app['auth']->forgetGuards();

        $forged = wholesaleOrderIpn((string) $order->payment?->reference);
        $forged['verify_sign'] = str_repeat('0', 32);

        $this->post(route('wholesale.orders.payment.return', $order->public_id), $forged)->assertStatus(303);

        // Somebody else's genuinely signed transaction, posted at this order's address.
        $theirs = Payment::create([
            'business_account_id' => $this->rahim->id,
            'purpose' => PaymentPurpose::WalletTopUp,
            'status' => PaymentStatus::Initiated,
            'amount' => Money::fromDecimal('20000.00', Currency::BDT),
            'currency_code' => 'BDT',
            'gateway' => 'sslcommerz',
        ]);

        $this->post(route('wholesale.orders.payment.return', $order->public_id), wholesaleOrderIpn($theirs->reference))->assertStatus(303);

        expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending)
            ->and($theirs->refresh()->status)->toBe(PaymentStatus::Initiated)
            ->and(Http::recorded(fn (ClientRequest $request) => str_contains($request->url(), 'validationserverAPI')))->toHaveCount(0)
            ->and(PaymentLog::query()->where('event', 'return')->where('outcome', 'refused_signature')->count())->toBe(1);
    });

    it('gives a coupon\'s held use back with the cancelled order', function () {
        $coupon = Coupon::create([
            'code' => 'BULK500',
            'name' => 'Bulk buyer',
            'discount_type' => DiscountType::Fixed,
            'value' => 0,
            'amount' => Money::fromDecimal('500.00'),
            'currency_code' => 'BDT',
            'applies_to' => CouponScope::WholesaleOrder,
            'effective_from' => now()->subDay(),
            'is_active' => true,
        ]);
        $this->put(route('wholesale.checkout.coupon.apply'), ['code' => $coupon->code]);
        wholesaleOrderConfirm($this->karim);
        $this->validation['currency_amount'] = '19500.00';

        $order = wholesaleOrderPlaced();
        $this->post(route('wholesale.orders.cancellation.store', $order->public_id))->assertSessionHasNoErrors();

        expect(CouponRedemption::query()->where('payment_id', $order->payment_id)->sole()->status)->toBe(RedemptionStatus::Released);
    });

    it('never cancels a paid order on a forged failure redirect', function () {
        $order = wholesaleOrderPlaced();
        wholesaleOrderNotify($order);

        $this->get(route('wholesale.orders.payment.failed', $order->public_id));

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and($order->payment?->status)->toBe(PaymentStatus::Paid)
            ->and($this->stock->refresh()->processing)->toBe(10);
    });

    it('expires the order when the window closes, giving the stock back exactly once', function () {
        $order = wholesaleOrderPlaced();

        $this->travelTo($order->payment?->expires_at->addSecond());

        $sweep = app(ExpireUnpaidOrders::class);

        expect($sweep->handle())->toBe(['confirmed' => 0, 'cancelled' => 0, 'expired' => 1])
            ->and($sweep->handle())->toBe(['confirmed' => 0, 'cancelled' => 0, 'expired' => 0]);

        // The reservation sweep afterwards finds nothing left to release.
        $this->travel(5)->minutes();
        app(ReleaseExpiredReservations::class)->handle();

        $order->refresh();

        expect($order->status)->toBe(OrderStatus::Cancelled)
            ->and($order->payment?->status)->toBe(PaymentStatus::Cancelled)
            ->and($order->statusHistory->last()?->source)->toBe(OrderStatusChangeSource::Scheduler)
            ->and(wholesaleOrderMovements(StockMovementType::ReservationReleased))->toBe(1)
            ->and(wholesaleOrderMovements(StockMovementType::ReservationExpired))->toBe(0)
            ->and($this->stock->refresh()->available)->toBe(50);
    });

    it('cancels without releasing twice when the reservation sweep got there first', function () {
        $order = wholesaleOrderPlaced();

        $this->travel(20)->minutes();
        app(ReleaseExpiredReservations::class)->handle();
        app(ExpireUnpaidOrders::class)->handle();

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and(wholesaleOrderMovements(StockMovementType::ReservationExpired))->toBe(1)
            ->and(wholesaleOrderMovements(StockMovementType::ReservationReleased))->toBe(0)
            ->and($this->stock->refresh()->available)->toBe(50)
            ->and($this->stock->reserved)->toBe(0);
    });

    // Late money waited for a person until D146: now it goes to the business's wallet by itself.
    it('gives back a success that arrives after the window, never to a paid or held order', function () {
        $order = wholesaleOrderPlaced();

        // Past the payment window, still inside the reservation's own.
        $this->travelTo($order->payment?->expires_at->addSeconds(10));

        wholesaleOrderNotify($order);

        $order->refresh();

        expect($order->payment?->status)->toBe(PaymentStatus::Refunded)
            ->and($order->status)->toBe(OrderStatus::Refunded)
            ->and($order->statusHistory->pluck('new_status')->all())->toBe([OrderStatus::PaymentPending, OrderStatus::Cancelled, OrderStatus::RefundPending, OrderStatus::Refunded])
            ->and(Wallet::query()->where('business_account_id', $this->karim->id)->sole()->withdrawableHolding()->toDecimal())->toBe('20000.00')
            ->and($order->items()->sole()->stockReservation?->status)->toBe(StockReservationStatus::Released)
            ->and($this->stock->refresh()->processing)->toBe(0)
            ->and($this->stock->available)->toBe(50)
            ->and(Invoice::query()->count())->toBe(0);

        $this->get(route('wholesale.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('order.payment_state', 'refunded')->where('order.paid_too_late', true));
    });

    it('gives back a success that arrives after the sweep cancelled the order', function () {
        $order = wholesaleOrderPlaced();

        $this->travel(20)->minutes();
        app(ExpireUnpaidOrders::class)->handle();

        wholesaleOrderNotify($order);

        expect($order->refresh()->payment?->status)->toBe(PaymentStatus::Refunded)
            ->and($order->status)->toBe(OrderStatus::Refunded)
            ->and(Wallet::query()->where('business_account_id', $this->karim->id)->sole()->withdrawableHolding()->toDecimal())->toBe('20000.00')
            ->and(Invoice::query()->count())->toBe(0)
            ->and($this->stock->refresh()->processing)->toBe(0);
    });
});

// Found 2026-12-27: held past its time to pay, a wholesale order was cancelled while still on hold.
describe('an order on hold that nobody has paid for', function () {
    beforeEach(function () {
        $this->staff = testPlatformStaff(PlatformRole::OrderManager);
        $this->order = wholesaleOrderPlaced();
        app(HoldOrder::class)->handle($this->order, $this->staff, 'The business asked us to wait.');
    });

    it('waits for staff, and gives its buyer a new hour to pay when it goes on', function () {
        $this->travel(3)->days();
        wholesaleOrderSweep();

        expect($this->order->refresh()->status)->toBe(OrderStatus::PaymentPending)
            ->and($this->order->stage)->toBe(OrderStage::OnHold)
            ->and($this->stock->refresh()->reserved)->toBe(10);

        // Its page says so, and paying waits too.
        $this->get(route('wholesale.orders.show', $this->order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.on_hold', true)
                ->where('order.payment.window_open', false)
                ->where('can.pay', false)
                ->where('can.cancel', true));
        $this->post(route('wholesale.orders.payment.store', $this->order->public_id))
            ->assertSessionHasErrors(['order' => __('orders.refused.on_hold')]);

        app(ReleaseOrderHold::class)->handle($this->order, $this->staff);
        $this->travel(58)->minutes();
        wholesaleOrderSweep();

        $this->get(route('wholesale.orders.show', $this->order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.on_hold', false)
                ->where('order.payment.window_open', true)
                ->where('order.stock.state', 'held')
                ->where('can.pay', true));
        $this->post(route('wholesale.orders.payment.store', $this->order->public_id))->assertRedirect('https://pay.test/go');
        wholesaleOrderNotify($this->order);

        expect($this->order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and($this->stock->refresh()->only(['available', 'reserved', 'processing']))->toBe(['available' => 40, 'reserved' => 0, 'processing' => 10]);
    });

    it('is cancelled when that hour passes unpaid, and its stock goes back on sale', function () {
        $this->travel(3)->days();
        app(ReleaseOrderHold::class)->handle($this->order, $this->staff);
        $this->travel(60)->minutes();
        wholesaleOrderSweep();

        expect($this->order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($this->stock->refresh()->only(['available', 'reserved']))->toBe(['available' => 50, 'reserved' => 0]);
    });

    it('is paid by money that arrives while it waits, however late, and goes on from its step', function () {
        $this->travel(2)->hours();
        wholesaleOrderNotify($this->order);

        expect($this->order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and($this->order->payment?->status)->toBe(PaymentStatus::Paid)
            ->and($this->order->stage)->toBe(OrderStage::OnHold)
            ->and($this->stock->refresh()->processing)->toBe(10);

        app(ReleaseOrderHold::class)->handle($this->order, $this->staff);

        expect($this->order->refresh()->stage)->toBe(OrderStage::Confirmed);
    });

    it('may be cancelled by its buyer however long it waits, and gives its stock back', function () {
        $this->travel(3)->days();
        $this->post(route('wholesale.orders.cancellation.store', $this->order->public_id))->assertSessionHasNoErrors();

        expect($this->order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($this->order->stage)->toBe(OrderStage::Cancelled)
            ->and($this->stock->refresh()->only(['available', 'reserved']))->toBe(['available' => 50, 'reserved' => 0]);
    });

    it('is not cancelled by a sweep that read it just before it was put on hold', function () {
        $this->travel(1)->hour();

        expect(app(CancelUnpaidOrder::class)->handle($this->order, UnpaidOrderCancellation::PaymentExpired))->toBeFalse()
            ->and($this->order->refresh()->status)->toBe(OrderStatus::PaymentPending);
    });
});

describe('a settled order whose stock is not there (P4-10)', function () {
    it('holds the order for review, records why for staff, and issues no invoice', function () {
        $order = wholesaleOrderPlaced();

        // Somebody released the stock while the payment was still open.
        app(StockReservations::class)->release($order->items()->sole()->stockReservation, 'Released by hand');

        wholesaleOrderNotify($order);

        $order->refresh();
        $hold = $order->statusHistory->last();

        expect($order->payment?->status)->toBe(PaymentStatus::Paid)
            ->and($order->status)->toBe(OrderStatus::OnHold)
            ->and($order->held_at)->not->toBeNull()
            ->and($order->hold_reason)->toContain('could not be committed')
            ->and($hold?->internal_note)->toContain('already released')
            ->and($hold?->public_note)->toBe('orders.notes.held')
            ->and(PaymentLog::query()->where('outcome', 'order_held')->count())->toBe(1)
            ->and(Invoice::query()->count())->toBe(0)
            ->and(wholesaleOrderCartOf()->items()->count())->toBe(0);

        // A repeated callback does not hold it twice.
        wholesaleOrderNotify($order);

        expect($order->refresh()->statusHistory()->count())->toBe(2)
            ->and(PaymentLog::query()->where('outcome', 'order_held')->count())->toBe(1);

        // The buyer reads the review state, never the staff reason.
        $page = $this->get(route('wholesale.orders.show', $order->public_id));

        $page->assertInertia(fn (Assert $page) => $page->where('order.status', 'on_hold'));
        // The staff note itself, not just a phrase every page's shared translations also hold.
        expect(json_encode($page->viewData('page')))->not->toContain((string) json_encode((string) $hold?->internal_note))
            ->and(json_encode($page->viewData('page')))->not->toContain((string) $order->hold_reason);
    });

    it('goes on as paid once staff let it, with its stock set aside again and its invoice issued', function () {
        $order = wholesaleOrderPlaced();
        app(StockReservations::class)->release($order->items()->sole()->stockReservation, 'Released by hand');
        wholesaleOrderNotify($order);
        expect($order->refresh()->status)->toBe(OrderStatus::OnHold);

        app(ReleaseOrderHold::class)->handle($order, testPlatformStaff(PlatformRole::OrderManager), 'Stock found on the shelf.');

        $order->refresh();
        $again = OrderHoldReservation::query()->where('order_item_id', $order->items()->sole()->id)->sole();

        // Not sent back to Confirmed, where a paid wholesale order has no next step (found 2026-12-15).
        expect($order->status)->toBe(OrderStatus::Paid)
            ->and($order->paid_at)->not->toBeNull()
            ->and($order->held_at)->toBeNull()
            ->and(Invoice::query()->count())->toBe(1)
            ->and($again->purpose)->toBe(OrderHoldReservation::PAYMENT_HELD)
            ->and($again->reservation->status)->toBe(StockReservationStatus::Committed)
            ->and($this->stock->refresh()->processing)->toBe(10)
            ->and($this->stock->available)->toBe(40);
    });

    it('puts a held purchase kept at Banij Warehouse in My Products once staff let it go on, and stores it', function () {
        wholesaleOrderStoreAtWarehouse();
        wholesaleOrderConfirm($this->karim);
        $order = wholesaleOrderPlaced();
        app(StockReservations::class)->release($order->items()->sole()->stockReservation, 'Released by hand');
        wholesaleOrderNotify($order);

        app(ReleaseOrderHold::class)->handle($order, testPlatformStaff(PlatformRole::OrderManager), 'Stock found on the shelf.');

        $row = PartnerStockItem::query()->where('business_account_id', $this->karim->id)->where('product_id', $this->kettle->id)->sole();
        $lot = PartnerStockCostLot::query()->where('partner_stock_item_id', $row->id)->sole();

        expect($order->refresh()->status)->toBe(OrderStatus::Stored)
            ->and($row->available)->toBe(10)
            // The lot knows the warehouse the units were set aside in again.
            ->and($lot->getAttribute('warehouse_id'))->toBe($this->warehouse->id)
            ->and($this->stock->refresh()->sold)->toBe(10)
            ->and($this->stock->processing)->toBe(0)
            ->and(Invoice::query()->count())->toBe(1);
    });

    it('stays held, with nothing changed, when its stock cannot be found again', function () {
        $order = wholesaleOrderPlaced();
        app(StockReservations::class)->release($order->items()->sole()->stockReservation, 'Released by hand');
        wholesaleOrderNotify($order);
        // Somebody else took the shelf meanwhile.
        app(StockLedger::class)->move($this->stock, StockBucket::Available, null, 45, StockMovementType::Adjustment);

        expect(fn () => app(ReleaseOrderHold::class)->handle($order, testPlatformStaff(PlatformRole::OrderManager), 'Trying.'))
            ->toThrow(StoreOrderRefused::class);

        expect($order->refresh()->status)->toBe(OrderStatus::OnHold)
            ->and($order->paid_at)->toBeNull()
            ->and(Invoice::query()->count())->toBe(0)
            ->and(OrderHoldReservation::query()->count())->toBe(0);
    });

    it('finishes an order whose settlement recorded the money and stopped', function () {
        $order = wholesaleOrderPlaced();
        $payment = $order->payment;

        $payment?->transitionTo(PaymentStatus::Paid);
        $payment?->forceFill(['completed_at' => now()])->save();

        expect(app(ExpireUnpaidOrders::class)->handle()['confirmed'])->toBe(1)
            ->and($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(Invoice::query()->where('payment_id', $payment?->id)->count())->toBe(1);
    });
});

describe('the account\'s own actions', function () {
    it('lets the account cancel an order before paying, giving its stock back', function () {
        $order = wholesaleOrderPlaced();

        $this->get(route('wholesale.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page->where('can.pay', true)->where('can.cancel', true));

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id))
            ->assertRedirect(route('wholesale.orders.show', $order->public_id));

        $order->refresh();
        $change = $order->statusHistory->last();

        expect($order->status)->toBe(OrderStatus::Cancelled)
            ->and($change?->source)->toBe(OrderStatusChangeSource::Account)
            ->and($change?->changed_by)->toBe($this->karim->owner_id)
            ->and($order->payment?->status)->toBe(PaymentStatus::Cancelled)
            ->and($this->stock->refresh()->available)->toBe(50);
    });

    it('refuses to cancel an order whose payment the gateway is still confirming', function () {
        $order = wholesaleOrderPlaced();
        $order->payment?->transitionTo(PaymentStatus::Pending)->save();

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id))
            ->assertSessionHasErrors(['order' => __('orders.refused.payment_in_flight')]);

        expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending)
            ->and($this->stock->refresh()->reserved)->toBe(10);
    });

    it('asks for a reason before cancelling an order that has been paid, which refunds it (D34, amended 2026-12-13)', function () {
        $order = wholesaleOrderPlaced();
        wholesaleOrderNotify($order);

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id))
            ->assertSessionHasErrors('reason');

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and(RefundRequest::query()->where('payment_id', $order->payment_id)->count())->toBe(0);
    });

    it('lets nobody else see, pay for, cancel or return to the order', function () {
        $order = wholesaleOrderPlaced();

        $this->actingAs($this->rahim->owner);

        $this->get(route('wholesale.orders.show', $order->public_id))->assertNotFound();
        $this->post(route('wholesale.orders.payment.store', $order->public_id))->assertNotFound();
        $this->post(route('wholesale.orders.cancellation.store', $order->public_id))->assertNotFound();
        $this->get(route('wholesale.orders.payment.failed', $order->public_id))->assertNotFound();
        $this->get(route('wholesale.orders.payment.cancelled', $order->public_id))->assertNotFound();
        $this->get(route('wholesale.orders.payment.return', ['order' => $order->public_id, ...wholesaleOrderIpn((string) $order->payment?->reference)]))->assertNotFound();

        expect($order->refresh()->status)->toBe(OrderStatus::PaymentPending)
            ->and($order->payment?->status)->toBe(PaymentStatus::Initiated)
            ->and($this->stock->refresh()->reserved)->toBe(10);
    });

    it('shows the checkout the order waiting for payment instead of a second way to pay', function () {
        $order = wholesaleOrderPlaced();

        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.pending_order.id', $order->public_id)
                ->where('checkout.pending_order.reference', $order->reference)
                ->where('checkout.resale_channels', IntendedResaleChannel::values()));
    });

    it('never lets the activation return close a wholesale order\'s payment', function () {
        $order = wholesaleOrderPlaced();

        $this->get(route('checkout.cancelled'));

        expect($order->refresh()->payment?->status)->toBe(PaymentStatus::Initiated)
            ->and($order->status)->toBe(OrderStatus::PaymentPending)
            ->and($this->stock->refresh()->reserved)->toBe(10);
    });
});

it('is swept by the scheduler every minute', function () {
    Artisan::call('schedule:list');

    expect(Artisan::output())->toContain('Confirm or cancel wholesale orders waiting for payment');
});

describe('changing the payment method (urgent: a failed gateway must not trap the order)', function () {
    beforeEach(function () {
        TestPayGateway::register();

        $settings = app(SettingsRepository::class);
        $settings->define('payment.testpay.enabled', 'payment', SettingType::Boolean, true);
        $settings->define('payment.testpay.mode', 'payment', SettingType::String, 'sandbox');
        $settings->define('payment.testpay.sandbox.store_id', 'payment', SettingType::String, 'testpay', isEncrypted: true);
        $settings->define('payment.testpay.sandbox.signature_key', 'payment', SettingType::String, 'sig', isEncrypted: true);

        // The first gateway has nothing paid to report.
        $this->validation['status'] = 'FAILED';
    });

    it('offers the other available methods while the order waits for payment', function () {
        $order = wholesaleOrderPlaced();

        $this->get(route('wholesale.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('can.pay', true)
                ->where('payment_methods', fn ($methods) => collect($methods)->pluck('name')->sort()->values()->all() === ['sslcommerz', 'testpay', 'wallet']));
    });

    it('moves the same payment to the chosen gateway, keeping its amount and reference', function () {
        $order = wholesaleOrderPlaced();
        $before = $order->payment;

        $this->post(route('wholesale.orders.payment.store', $order->public_id), ['payment_method' => 'testpay']);

        $after = $order->refresh()->payment;

        expect($after->gateway)->toBe('testpay')
            ->and($after->id)->toBe($before->id)
            ->and($after->reference)->toBe($before->reference)
            ->and($after->amount->toDecimal())->toBe($before->amount->toDecimal())
            ->and($after->gateway_reference)->toBeNull()
            ->and($order->status)->toBe(OrderStatus::PaymentPending)
            ->and(PaymentLog::query()->where('payment_id', $after->id)->where('event', 'method_changed')->exists())->toBeTrue();
    });

    it('refuses a gateway that is not available', function () {
        $order = wholesaleOrderPlaced();

        $this->post(route('wholesale.orders.payment.store', $order->public_id), ['payment_method' => 'nagad'])
            ->assertSessionHasErrors('payment_method');

        expect($order->refresh()->payment->gateway)->toBe('sslcommerz');
    });

    it('refuses to change the method while the gateway is still confirming the payment', function () {
        $order = wholesaleOrderPlaced();
        $order->payment?->transitionTo(PaymentStatus::Pending)->save();

        $this->post(route('wholesale.orders.payment.store', $order->public_id), ['payment_method' => 'testpay'])
            ->assertSessionHasErrors(['order' => __('orders.refused.payment_in_flight')]);

        expect($order->refresh()->payment->gateway)->toBe('sslcommerz');
    });

    it('will not switch away from a gateway that has in fact been paid, and settles it instead', function () {
        $order = wholesaleOrderPlaced();
        $this->validation['status'] = 'VALID';
        // What its transaction lookup says: the payer did pay there.
        $this->validation['APIConnect'] = 'DONE';
        $this->validation['element'] = [['status' => 'VALID', 'val_id' => 'val-1', 'currency_amount' => '20000.00', 'currency_type' => 'BDT', 'tran_id' => $order->payment?->reference]];

        $this->post(route('wholesale.orders.payment.store', $order->public_id), ['payment_method' => 'testpay'])
            ->assertSessionHasErrors('payment_method');

        expect($order->refresh()->payment->gateway)->toBe('sslcommerz')
            ->and($order->status)->toBe(OrderStatus::Paid);
    });

    it('cannot change another account\'s order', function () {
        $order = wholesaleOrderPlaced();

        $this->actingAs($this->rahim->owner)
            ->post(route('wholesale.orders.payment.store', $order->public_id), ['payment_method' => 'testpay'])
            ->assertNotFound();

        expect($order->refresh()->payment->gateway)->toBe('sslcommerz');
    });
});

/**
 * Money in Karim's wallet: platform credit and withdrawable, each as a kind.
 */
function wholesaleOrderWalletFunded(string $platform, string $withdrawable): Wallet
{
    $wallet = app(OpenWallet::class)->handle(test()->karim);
    $service = app(WalletService::class);

    foreach ([
        [LedgerTransactionType::TopUpCredit, $platform, 'platform'],
        [LedgerTransactionType::SalesCredit, $withdrawable, 'withdrawable'],
    ] as [$type, $amount, $key]) {
        if (bccomp($amount, '0', 2) > 0) {
            $service->credit($wallet, $type, Money::fromDecimal($amount, Currency::BDT), new PostingContext(source: 'test', description: 'Funding', idempotencyKey: 'fund:'.$key.':'.$wallet->id));
        }
    }

    return $wallet->refresh();
}

/**
 * Confirm Karim's checkout to be paid from the wallet, and place the order.
 */
/** Store at Banij Warehouse rather than deliver, as the Partner chooses at checkout. */
function wholesaleOrderStoreAtWarehouse(): void
{
    Cart::query()->where('business_account_id', test()->karim->id)->update(['destination' => WholesaleDestination::Warehouse->value]);
}

function wholesaleOrderPlaceFromWallet(): TestResponse
{
    app(ConfirmCheckout::class)->handle(test()->karim->owner, test()->karim, 'wallet', wholesaleOrderFingerprint());

    return wholesaleOrderPlace();
}

describe('paying from the wallet', function () {
    it('pays the order from platform credit first, then withdrawable money, and settles it like a gateway payment', function () {
        $wallet = wholesaleOrderWalletFunded('5000.00', '16000.00');

        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors()->assertRedirect();

        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();
        $payment = $order->payment;
        $wallet->refresh();

        expect($payment->gateway)->toBe('wallet')
            ->and($payment->gateway_mode)->toBeNull()
            ->and($payment->status)->toBe(PaymentStatus::Paid)
            ->and($payment->settled_amount?->toDecimal())->toBe('20000.00')
            ->and($order->status)->toBe(OrderStatus::Paid)
            ->and($order->items()->sole()->stockReservation?->status)->toBe(StockReservationStatus::Committed)
            ->and(Invoice::query()->where('payment_id', $payment->id)->exists())->toBeTrue()
            ->and($wallet->total->toDecimal())->toBe('1000.00')
            ->and($wallet->platform_credit->toDecimal())->toBe('0.00');

        // One debit per kind of money spent, each addressed to the payment.
        $entries = LedgerEntry::query()->where('payment_id', $payment->id)->get();

        expect($entries)->toHaveCount(2)
            ->and($entries->map(fn (LedgerEntry $entry) => $entry->balance_type->value.':'.$entry->amount()->toDecimal())->sort()->values()->all())
            ->toBe(['platform_credit:5000.00', 'withdrawable:15000.00']);
    });

    it('pays entirely from platform credit when that covers it, leaving withdrawable money alone', function () {
        $wallet = wholesaleOrderWalletFunded('25000.00', '3000.00');

        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();

        $wallet->refresh();

        expect($wallet->total->toDecimal())->toBe('8000.00')
            ->and($wallet->platform_credit->toDecimal())->toBe('5000.00');
    });

    it('refuses the order, places nothing and holds no stock when the wallet cannot cover it', function () {
        $wallet = wholesaleOrderWalletFunded('0.00', '19999.99');

        app(ConfirmCheckout::class)->handle($this->karim->owner, $this->karim, 'wallet', wholesaleOrderFingerprint());
    })->throws(CheckoutRefused::class);

    it('does not take a payment placed for the wallet when the money went elsewhere before it was paid', function () {
        $wallet = wholesaleOrderWalletFunded('20000.00', '0.00');
        app(ConfirmCheckout::class)->handle($this->karim->owner, $this->karim, 'wallet', wholesaleOrderFingerprint());

        // The balance is spent between confirming and placing.
        app(WalletService::class)->debit($wallet, LedgerTransactionType::ServiceFeeDebit, Money::fromDecimal('15000.00', Currency::BDT), new PostingContext(source: 'test', description: 'Spent elsewhere', idempotencyKey: 'elsewhere'));

        wholesaleOrderPlace()->assertSessionHasErrors('payment_method');

        expect(Order::query()->count())->toBe(0)
            ->and(StockReservation::query()->count())->toBe(0)
            ->and($wallet->refresh()->total->toDecimal())->toBe('5000.00');
    });

    it('charges the wallet once however many times the payment is asked for', function () {
        $wallet = wholesaleOrderWalletFunded('30000.00', '0.00');

        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();

        $order = Order::query()->sole();

        $this->post(route('wholesale.orders.payment.store', $order->public_id))->assertSessionHasNoErrors();
        $this->post(route('wholesale.orders.payment.store', $order->public_id))->assertSessionHasNoErrors();
        wholesaleOrderPlace();

        expect($wallet->refresh()->total->toDecimal())->toBe('10000.00')
            ->and(LedgerEntry::query()->where('payment_id', $order->payment_id)->count())->toBe(1)
            ->and(Order::query()->count())->toBe(1)
            ->and(Invoice::query()->count())->toBe(1);
    });

    it('never settles an order paid in full on a payment of nothing, and never touches the wallet (D34)', function () {
        $wallet = wholesaleOrderWalletFunded('500.00', '0.00');
        $order = wholesaleOrderPlaced();

        // Corrupted to owe nothing: a zero delivery charge is not a paid order, so
        // an order placed after D34 is refused rather than marked paid. The
        // delivery-only orders from before it still settle this way — see
        // NonConditionalOrderTest.
        $order->payment?->forceFill(['amount' => Money::zero(Currency::BDT)])->save();

        $this->post(route('wholesale.orders.payment.store', $order->public_id));

        $order->refresh();

        expect($order->usesFullPaymentModel())->toBeTrue()
            ->and($order->payment->status->isSettled())->toBeFalse()
            ->and($order->status)->toBe(OrderStatus::PaymentPending)
            ->and($wallet->refresh()->total->toDecimal())->toBe('500.00')
            ->and(LedgerEntry::query()->where('payment_id', $order->payment_id)->count())->toBe(0);
    });

    it('lets an order placed for a gateway be paid from the wallet instead', function () {
        $wallet = wholesaleOrderWalletFunded('20000.00', '0.00');
        $order = wholesaleOrderPlaced();

        $this->post(route('wholesale.orders.payment.store', $order->public_id), ['payment_method' => 'wallet'])
            ->assertSessionHasNoErrors();

        $order->refresh();

        expect($order->payment->gateway)->toBe('wallet')
            ->and($order->payment->status)->toBe(PaymentStatus::Paid)
            ->and($order->status)->toBe(OrderStatus::Paid)
            ->and($wallet->refresh()->total->toDecimal())->toBe('0.00');
    });

    it('refuses to switch to a wallet that cannot cover the order, leaving it payable by gateway', function () {
        wholesaleOrderWalletFunded('100.00', '0.00');
        $order = wholesaleOrderPlaced();

        $this->post(route('wholesale.orders.payment.store', $order->public_id), ['payment_method' => 'wallet'])
            ->assertSessionHasErrors('payment_method');

        expect($order->refresh()->payment->gateway)->toBe('sslcommerz')
            ->and($order->status)->toBe(OrderStatus::PaymentPending);
    });

    it('offers the wallet on checkout with its balance, greyed out when it falls short', function () {
        wholesaleOrderWalletFunded('150.00', '0.00');

        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.payment_methods', function ($methods) {
                    $wallet = collect($methods)->firstWhere('name', 'wallet');

                    return $wallet !== null
                        && $wallet['sufficient'] === false
                        && $wallet['balance']['amount'] === '150.00';
                }));
    });

    it('never reaches another account\'s wallet', function () {
        $karimWallet = wholesaleOrderWalletFunded('0.00', '0.00');
        $rahimWallet = app(OpenWallet::class)->handle($this->rahim);
        app(WalletService::class)->credit($rahimWallet, LedgerTransactionType::TopUpCredit, Money::fromDecimal('50000.00', Currency::BDT), new PostingContext(source: 'test', description: 'Rahim', idempotencyKey: 'rahim'));

        app(ConfirmCheckout::class)->handle($this->karim->owner, $this->karim, 'wallet', wholesaleOrderFingerprint());
    })->throws(CheckoutRefused::class);

    it('returns a refund to the wallet as the kind of money that was spent', function () {
        $wallet = wholesaleOrderWalletFunded('5000.00', '16000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();

        $payment = Order::query()->sole()->payment;
        $manager = testPlatformStaff(PlatformRole::PaymentManager);

        foreach (['6000.00', '14000.00'] as $index => $amount) {
            $refund = RefundRequest::factory()->status(RefundStatus::Approved)->create([
                'payment_id' => $payment->id,
                'business_account_id' => $this->karim->id,
                'allocation_type' => AllocationType::WholesaleGoods,
                'currency_code' => 'BDT',
                'amount' => Money::fromDecimal($amount, Currency::BDT),
            ]);

            $processed = app(ProcessRefund::class)->handle(request: $refund, actor: $manager, passwordConfirmed: true, twoFactorEnabled: true);

            expect($processed->status)->toBe(RefundStatus::Processed);

            // A request already processed is refused, and posts nothing more.
            expect(fn () => app(ProcessRefund::class)->handle(request: $processed, actor: $manager, passwordConfirmed: true, twoFactorEnabled: true))
                ->toThrow(RefundRefused::class);
        }

        $wallet->refresh();

        // 5,000 of platform credit was spent and 15,000 of withdrawable: all of it comes back as it left.
        expect($wallet->total->toDecimal())->toBe('21000.00')
            ->and($wallet->platform_credit->toDecimal())->toBe('5000.00')
            ->and(LedgerEntry::query()->where('payment_id', $payment->id)->where('type', LedgerTransactionType::OrderRefundCredit)->count())->toBe(3);
    });
});

describe('store at Banij Warehouse or deliver to my address (D34, amended 2026-12-14)', function () {
    it('delivers unless the Partner chooses to store, and prices the checkout for the choice', function () {
        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.destination', 'address')
                ->where('checkout.destinations.0.value', 'warehouse')
                ->where('checkout.destinations.1.value', 'address'));

        $delivered = $this->get(route('wholesale.checkout.show'))->viewData('page')['props']['checkout'];

        $this->put(route('wholesale.checkout.destination.update'), ['destination' => 'warehouse'])->assertSessionHasNoErrors();

        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.destination', 'warehouse')
                ->where('checkout.delivery.amount', '0.00')
                ->where('checkout.ready_to_confirm', true));

        // A summary confirmed for delivery no longer stands once storing is chosen.
        expect($delivered['fingerprint'])->not->toBe(wholesaleOrderFingerprint());

        $this->put(route('wholesale.checkout.destination.update'), ['destination' => 'somewhere'])
            ->assertSessionHasErrors('destination');
    });

    it('offers a wholesale-only package delivery only: storing is for selling from a website (D136)', function () {
        $buyer = testAccountWithPackageFeatures([
            PackageFeature::WholesaleEnabled->value => '1',
            PackageFeature::PartnerSellingEnabled->value => '0',
        ], AccountStatus::Active);
        wholesaleOrderCart($buyer, [[$this->kettle, 2]]);
        $this->actingAs($buyer->owner);

        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.destination', 'address')
                ->has('checkout.destinations', 1)
                ->where('checkout.destinations.0.value', 'address'));

        $this->put(route('wholesale.checkout.destination.update'), ['destination' => 'warehouse'])
            ->assertSessionHasErrors('destination');
        $this->post(route('wholesale.cart.items.store'), ['product' => $this->kettle->slug, 'quantity' => 1, 'destination' => 'warehouse'])
            ->assertSessionHasErrors('destination');

        // A choice saved before is not kept: the purchase is delivered.
        Cart::query()->where('business_account_id', $buyer->id)->update(['destination' => WholesaleDestination::Warehouse->value]);
        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page->where('checkout.destination', 'address'));
    });

    it('lets Buy more from My Products put the product in the cart kept at Banij Warehouse and go to checkout', function () {
        $this->post(route('wholesale.cart.items.store'), [
            'product' => $this->kettle->slug,
            'quantity' => 3,
            'destination' => 'warehouse',
            'order_now' => true,
        ])->assertSessionHasNoErrors()->assertRedirect(route('wholesale.checkout.show'));

        expect(wholesaleOrderCartOf()->destination)->toBe(WholesaleDestination::Warehouse)
            ->and(wholesaleOrderCartOf()->items()->sole()->quantity)->toBe(3);

        $this->post(route('wholesale.cart.items.store'), ['product' => $this->kettle->slug, 'quantity' => 1, 'destination' => 'moon'])
            ->assertSessionHasErrors('destination');
    });

    it('keeps a stored purchase at Banij Warehouse: no delivery charge or shipping address, the Partner\'s own stock, Stored', function () {
        // With no charge for the zone either: nothing is delivered (D160).
        FeeRule::query()->update(['is_active' => false]);
        wholesaleOrderStoreAtWarehouse();
        wholesaleOrderWalletFunded('0.00', '21000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();

        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();
        $row = PartnerStockItem::query()->where('business_account_id', $this->karim->id)->where('product_id', $this->kettle->id)->sole();

        expect($order->wholesale_destination)->toBe(WholesaleDestination::Warehouse)
            ->and($order->status)->toBe(OrderStatus::Stored)
            ->and($order->stage)->toBe(OrderStage::Stored)
            ->and($order->delivery->toDecimal())->toBe('0.00')
            ->and($order->delivery_area)->toBeNull()
            ->and($order->shipping_address)->toBeNull()
            ->and($order->billing_address)->not->toBeNull()
            ->and($row->available)->toBe(10)
            // Banij's own count: sold to the Partner, still on its shelves as theirs.
            ->and($this->stock->refresh()->processing)->toBe(0)
            ->and($this->stock->sold)->toBe(10)
            ->and($this->stock->available)->toBe(40);

        // Nothing to process or ship: no step is offered for it.
        expect(AdvanceOrderStep::nextFor($order))->toBeNull();

        // The choice is the order's for good.
        expect(fn () => DB::table('orders')->where('id', $order->id)->update(['wholesale_destination' => 'address']))
            ->toThrow(QueryException::class);
    });

    it('delivers a purchase as an ordinary one: nothing in the Partner\'s own stock', function () {
        wholesaleOrderWalletFunded('0.00', '21000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();

        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        expect($order->wholesale_destination)->toBe(WholesaleDestination::Address)
            ->and($order->status)->toBe(OrderStatus::Paid)
            ->and($order->shipping_address)->not->toBeNull()
            ->and(PartnerStockItem::query()->where('business_account_id', $this->karim->id)->exists())->toBeFalse()
            ->and($this->stock->refresh()->processing)->toBe(10);
    });

    it('cancels a stored purchase while its units are unused, giving them back to sale', function () {
        wholesaleOrderStoreAtWarehouse();
        $wallet = wholesaleOrderWalletFunded('0.00', '21000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Changed my plans.'])
            ->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($wallet->refresh()->total->toDecimal())->toBe('21000.00')
            ->and(PartnerStockItem::query()->where('business_account_id', $this->karim->id)->sole()->available)->toBe(0)
            ->and($this->stock->refresh()->available)->toBe(50)
            ->and($this->stock->sold)->toBe(0);
    });
});

describe('the business cancelling a paid order before processing (D34, amended 2026-12-13)', function () {
    it('gives the wallet back what it paid, as it was paid, and the statement shows it', function () {
        $wallet = wholesaleOrderWalletFunded('5000.00', '16000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        expect($wallet->refresh()->total->toDecimal())->toBe('1000.00');

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Ordered the wrong model.'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('wholesale.orders.show', $order->public_id));

        $order->refresh();
        $wallet->refresh();

        expect($order->status)->toBe(OrderStatus::Refunded)
            ->and($order->cancellation_reason)->toBe('Ordered the wrong model.')
            ->and($order->payment->status)->toBe(PaymentStatus::Refunded)
            // Platform credit back as platform credit, withdrawable as withdrawable.
            ->and($wallet->total->toDecimal())->toBe('21000.00')
            ->and($wallet->platform_credit->toDecimal())->toBe('5000.00');

        $credits = LedgerEntry::query()
            ->where('payment_id', $order->payment_id)
            ->where('type', LedgerTransactionType::OrderRefundCredit)
            ->get();

        expect($credits->map(fn (LedgerEntry $entry) => $entry->balance_type->value.':'.$entry->amount()->toDecimal())->sort()->values()->all())
            ->toBe(['platform_credit:5000.00', 'withdrawable:15000.00']);

        // The stock the paid order moved into processing is on sale again.
        expect($this->stock->refresh()->available)->toBe(50)
            ->and($this->stock->processing)->toBe(0);
    });

    it('takes back the units the purchase gave the Partner, from that purchase\'s own lot', function () {
        // Two kettles the Partner already owned before this purchase.
        app(PartnerStock::class)->receive($this->karim, $this->kettle->id, null, 2, new MovementContext(reason: 'Earlier stock', idempotencyKey: 'earlier-kettles'));

        wholesaleOrderStoreAtWarehouse();
        wholesaleOrderWalletFunded('0.00', '21000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();
        $line = $order->items()->sole();
        $row = PartnerStockItem::query()->where('business_account_id', $this->karim->id)->where('product_id', $this->kettle->id)->sole();

        expect($row->available)->toBe(12);

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Ordered the wrong model.'])
            ->assertSessionHasNoErrors();

        // Refunded, so the ten kettles are no longer the Partner's to sell; the two it owned stay.
        expect($row->refresh()->available)->toBe(2)
            ->and(PartnerStockMovement::query()->where('idempotency_key', ReversePartnerPurchase::reversalKey($line))->value('quantity'))->toBe(10)
            ->and(PartnerStockCostLot::query()->where('source_order_item_id', $line->id)->value('remaining_quantity'))->toBe(0)
            ->and((int) PartnerStockCostLot::query()->where('partner_stock_item_id', $row->id)->whereNull('source_order_item_id')->sum('remaining_quantity'))->toBe(2);

        // Asking again moves nothing more.
        expect(app(ReversePartnerPurchase::class)->handle($order->refresh(), null, 'again'))->toBe(0)
            ->and($row->refresh()->available)->toBe(2);
    });

    it('refuses to cancel once some of the units are held for an order on the Partner\'s website, and changes nothing', function () {
        wholesaleOrderStoreAtWarehouse();
        $wallet = wholesaleOrderWalletFunded('0.00', '21000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        app(StockReservations::class)->reserveFromPartner($this->karim, $this->kettle, null, 1, ReservationKind::CashOnDelivery, 'SF-TEST-1');

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Ordered the wrong model.'])
            ->assertSessionHasErrors(['reason' => __('orders.wholesale_cancel.stock_in_use')]);

        $row = PartnerStockItem::query()->where('business_account_id', $this->karim->id)->where('product_id', $this->kettle->id)->sole();

        expect($order->refresh()->status)->toBe(OrderStatus::Stored)
            ->and($order->payment->status)->toBe(PaymentStatus::Paid)
            ->and($wallet->refresh()->total->toDecimal())->toBe('1000.00')
            ->and($row->available)->toBe(9)
            ->and($row->reserved)->toBe(1)
            ->and($this->stock->refresh()->sold)->toBe(10);
    });

    it('lists, without changing anything, a cancelled purchase whose units were never taken back', function () {
        wholesaleOrderStoreAtWarehouse();
        wholesaleOrderWalletFunded('0.00', '21000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        // As the live code did before the fix: cancelled and refunded, the units left in place.
        DB::table('orders')->where('id', $order->id)->update(['cancelled_at' => now()]);

        $this->artisan('partner-stock:cancelled-purchases')
            ->expectsOutputToContain($order->reference)
            ->expectsOutputToContain('1 line(s) still in Partner stock. Nothing was changed.')
            ->assertSuccessful();

        expect(PartnerStockItem::query()->where('business_account_id', $this->karim->id)->sole()->available)->toBe(10);
    });

    it('takes back, with --apply, a cancelled purchase whose units are all unused, once', function () {
        wholesaleOrderStoreAtWarehouse();
        wholesaleOrderWalletFunded('0.00', '21000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();
        DB::table('orders')->where('id', $order->id)->update(['cancelled_at' => now()]);

        $this->artisan('partner-stock:cancelled-purchases', ['--apply' => true])
            ->expectsOutputToContain('Took back 10 unit(s) from 1 order(s).')
            ->assertSuccessful();

        expect(PartnerStockItem::query()->where('business_account_id', $this->karim->id)->sole()->available)->toBe(0);

        // Nothing is left to list, and a second run moves nothing.
        $this->artisan('partner-stock:cancelled-purchases', ['--apply' => true])
            ->expectsOutputToContain('No cancelled wholesale purchase still has units')
            ->assertSuccessful();

        expect(PartnerStockMovement::query()->where('type', 'purchase_reversed')->count())->toBe(1);
    });

    it('leaves, with --apply, a cancelled purchase whose units are partly used, and says so', function () {
        wholesaleOrderStoreAtWarehouse();
        wholesaleOrderWalletFunded('0.00', '21000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();
        DB::table('orders')->where('id', $order->id)->update(['cancelled_at' => now()]);
        app(StockReservations::class)->reserveFromPartner($this->karim, $this->kettle, null, 1, ReservationKind::CashOnDelivery, 'SF-TEST-2');

        $this->artisan('partner-stock:cancelled-purchases', ['--apply' => true])
            ->expectsOutputToContain('Left as they are, some units already used: '.$order->reference)
            ->assertSuccessful();

        $row = PartnerStockItem::query()->where('business_account_id', $this->karim->id)->sole();

        expect($row->available)->toBe(9)
            ->and($row->reserved)->toBe(1);
    });

    it('offers Cancel in the order sidebar while paid, never once Banij starts processing it', function () {
        $order = wholesaleOrderPlaced();
        wholesaleOrderNotify($order)->assertOk();

        $this->getJson(route('orders.quick-view', ['kind' => 'wholesale', 'order' => $order->public_id]))
            ->assertOk()
            ->assertJsonPath('data.cancel_url', route('wholesale.orders.cancellation.store', $order->public_id))
            ->assertJsonPath('data.cancel_help', __('orders.wholesale_cancel.help', ['amount' => $order->refresh()->total->format()]));

        $order->refresh()->forceFill(['status' => OrderStatus::Processing])->saveQuietly();

        $this->getJson(route('orders.quick-view', ['kind' => 'wholesale', 'order' => $order->public_id]))
            ->assertOk()
            ->assertJsonPath('data.cancel_url', null);
    });

    it('names who the parcel goes to as the customer, and offers Edit order in the sidebar', function () {
        $order = wholesaleOrderPlaced();
        wholesaleOrderNotify($order)->assertOk();
        $order->refresh();
        $recipient = $order->shipping_address['contact_name'] ?? null;

        expect($recipient)->not->toBeEmpty();

        $this->get(route('orders.wholesale'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.data.0.customer', $recipient)
                ->where('orders.data.0.customer_phone', $order->shipping_address['contact_mobile'] ?? null));

        $this->getJson(route('orders.quick-view', ['kind' => 'wholesale', 'order' => $order->public_id]))
            ->assertOk()
            ->assertJsonPath('data.customer.name', $recipient)
            ->assertJsonPath('data.editor.can_edit', true);
    });

    it('lets staff cancel a paid wholesale order from the admin page, refunding the wallet the same way', function () {
        $wallet = wholesaleOrderWalletFunded('0.00', '0.00');
        $order = wholesaleOrderPlaced();
        wholesaleOrderNotify($order)->assertOk();
        $staff = testPlatformStaff(PlatformRole::SuperAdmin);

        $this->actingAs($staff)->get(route('admin.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('can.cancel', true)
                ->where('can.cancel_refund.amount', '20000.00'));

        $this->actingAs($staff)
            ->post(route('admin.orders.cancellation.store', $order->public_id), ['reason' => 'Stock problem at the warehouse.'])
            ->assertSessionHasNoErrors();

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($order->payment->status)->toBe(PaymentStatus::Refunded)
            ->and($wallet->refresh()->total->toDecimal())->toBe('20000.00');

        // The business reads what happened in words, not as Banij's own keys.
        $this->actingAs($this->karim->owner)->get(route('wholesale.orders.show', $order->public_id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.timeline', fn ($timeline) => collect($timeline)->pluck('note')->contains(__('orders.wholesale_cancel.note_refunded'))
                    && ! collect($timeline)->pluck('note')->contains('orders.wholesale_cancel.note_refunded')));
    });

    it('credits an order paid online to the wallet as withdrawable money', function () {
        $wallet = wholesaleOrderWalletFunded('0.00', '0.00');
        $order = wholesaleOrderPlaced();
        wholesaleOrderNotify($order)->assertOk();

        expect($order->refresh()->status)->toBe(OrderStatus::Paid);

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'No longer needed.'])
            ->assertSessionHasNoErrors();

        $wallet->refresh();

        expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
            ->and($order->payment->status)->toBe(PaymentStatus::Refunded)
            ->and($wallet->total->toDecimal())->toBe('20000.00')
            ->and($wallet->withdrawableFree()->toDecimal())->toBe('20000.00')
            ->and(RefundRequest::query()->where('payment_id', $order->payment_id)->sole()->status)->toBe(RefundStatus::Processed);
    });

    it('refunds once however many times it is asked', function () {
        $wallet = wholesaleOrderWalletFunded('0.00', '25000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Changed our mind.']);
        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Changed our mind.']);

        expect($wallet->refresh()->total->toDecimal())->toBe('25000.00')
            ->and(RefundRequest::query()->where('payment_id', $order->payment_id)->count())->toBe(1);
    });

    it('needs a reason, and is closed once Banij starts processing the order', function () {
        $wallet = wholesaleOrderWalletFunded('0.00', '25000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => ' '])
            ->assertSessionHasErrors('reason');

        $order->refresh()->moveTo(OrderStatus::Processing, StatusChange::bySystem('Processing for the test.'), OrderStatusChangeSource::System);

        $this->get(route('wholesale.orders.show', $order->public_id))
            ->assertInertia(fn ($page) => $page->where('can.cancel', false)->where('can.cancel_refunds', false));

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Too late.'])
            ->assertSessionHasErrors(['reason' => __('orders.wholesale_cancel.too_late')]);

        expect($order->refresh()->status)->toBe(OrderStatus::Processing)
            ->and($wallet->refresh()->total->toDecimal())->toBe('5000.00');
    });

    it('is closed once Banij starts on the order, though the order\'s own status still reads Paid', function () {
        $wallet = wholesaleOrderWalletFunded('0.00', '25000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        // Staff start processing: the fulfilment track moves, the status does not (found 2026-12-15).
        $order->refresh();
        if (! in_array(OrderFulfillmentStatus::Processing, $order->fulfillment_status->transitionsTo(), true)) {
            app(AdvanceOrderFulfilmentStatus::class)->handle($order, OrderFulfillmentStatus::SourceAllocationPending, null, 'Test.');
        }
        app(AdvanceOrderFulfilmentStatus::class)->handle($order->refresh(), OrderFulfillmentStatus::Processing, null, 'Test.');

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and($order->stage)->toBe(OrderStage::Processing)
            ->and(CancelPaidWholesaleOrder::cancellable($order))->toBeFalse();

        $this->get(route('wholesale.orders.show', $order->public_id))
            ->assertInertia(fn ($page) => $page->where('can.cancel_refunds', false));

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Changed my mind after dispatch.'])
            ->assertSessionHasErrors(['reason' => __('orders.wholesale_cancel.too_late')]);

        expect($order->refresh()->status)->toBe(OrderStatus::Paid)
            ->and($order->payment->status)->toBe(PaymentStatus::Paid)
            ->and($wallet->refresh()->total->toDecimal())->toBe('5000.00');
    });

    it('lists, reading only, the orders cancelled after Banij had started on them, before the gap was closed', function () {
        wholesaleOrderWalletFunded('0.00', '25000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        // As the cancel did before 2026-12-14: processing had begun, and the business still cancelled it.
        $order->refresh();
        if (! in_array(OrderFulfillmentStatus::Processing, $order->fulfillment_status->transitionsTo(), true)) {
            app(AdvanceOrderFulfilmentStatus::class)->handle($order, OrderFulfillmentStatus::SourceAllocationPending, null, 'Test.');
        }
        app(AdvanceOrderFulfilmentStatus::class)->handle($order->refresh(), OrderFulfillmentStatus::Processing, null, 'Test.');
        $this->travel(1)->minutes();
        $order->refresh()->forceFill(['cancelled_at' => now(), 'cancellation_reason' => 'Changed my mind.']);
        $order->moveTo(OrderStatus::RefundPending, new StatusChange(reason: 'Changed my mind.'), OrderStatusChangeSource::Account);

        $this->artisan('orders:late-wholesale-cancellations')
            ->expectsOutputToContain($order->reference)
            ->expectsOutputToContain('1 order(s) were cancelled after Banij had started on them. Nothing was changed.')
            ->assertSuccessful();

        expect($order->refresh()->status)->toBe(OrderStatus::RefundPending);
    });

    it('lists nothing for an order cancelled before Banij started on it', function () {
        wholesaleOrderWalletFunded('0.00', '25000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Changed my mind.'])
            ->assertSessionHasNoErrors();

        $this->artisan('orders:late-wholesale-cancellations')
            ->expectsOutputToContain('No paid wholesale order was cancelled by its business after Banij had started on it.')
            ->assertSuccessful();
    });

    it('offers Cancel order with the refund on a paid order\'s page', function () {
        wholesaleOrderWalletFunded('0.00', '25000.00');
        wholesaleOrderPlaceFromWallet()->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        $this->get(route('wholesale.orders.show', $order->public_id))
            ->assertInertia(fn ($page) => $page->where('can.cancel', true)->where('can.cancel_refunds', true));
    });
});

/**
 * Confirm Karim's checkout to pay part from the wallet and the rest at
 * SSLCommerz, and place the order, sending the wallet's part as shown.
 */
function wholesaleOrderPlaceSplit(string $walletPartSeen): TestResponse
{
    return wholesaleOrderPlace([
        'payment_method' => 'sslcommerz',
        'pay_part_from_wallet' => '1',
        'wallet_part' => $walletPartSeen,
    ]);
}

describe('part from the wallet, the rest online (D138)', function () {
    beforeEach(function () {
        // 6,000 taka to spend, of which 2,000 is platform credit: short of the 20,000 order.
        $this->wallet = wholesaleOrderWalletFunded('2000.00', '4000.00');
    });

    it('shows what the wallet pays and what is left to pay online, worked out on the server', function () {
        $this->get(route('wholesale.checkout.show'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('checkout.wallet_part.balance.amount', '6000.00')
                ->where('checkout.wallet_part.wallet.amount', '6000.00')
                ->where('checkout.wallet_part.online.amount', '14000.00'));
    });

    it('sets the wallet\'s part aside and sends only the rest to the gateway', function () {
        wholesaleOrderPlaceSplit('6000.00')->assertSessionHasNoErrors()->assertRedirect('https://pay.test/go');

        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();
        $online = $order->payment;
        $part = $online->walletPart;
        $this->wallet->refresh();

        expect($order->total->toDecimal())->toBe('20000.00')
            ->and($online->amount->toDecimal())->toBe('14000.00')
            ->and($online->gateway)->toBe('sslcommerz')
            ->and($part->amount->toDecimal())->toBe('6000.00')
            ->and($part->gateway)->toBe('wallet')
            ->and($part->status)->toBe(PaymentStatus::Draft)
            ->and($part->payable_id)->toBe($order->id)
            // Set aside, not spent: nothing left to spend twice, nothing gone yet.
            ->and($this->wallet->total->toDecimal())->toBe('6000.00')
            ->and($this->wallet->reserved->toDecimal())->toBe('6000.00')
            ->and($this->wallet->usableBalance()->toDecimal())->toBe('0.00')
            ->and(LedgerEntry::query()->where('payment_id', $part->id)->count())->toBe(0);
    });

    it('spends what was set aside when the gateway confirms the rest, and the two invoices carry the order once', function () {
        wholesaleOrderPlaceSplit('6000.00')->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();
        $this->validation['tran_id'] = $order->payment?->reference;
        $this->validation['currency_amount'] = '14000.00';

        wholesaleOrderNotify($order)->assertOk();

        $order->refresh();
        $part = $order->payment->walletPart;
        $this->wallet->refresh();
        $invoices = Invoice::query()->whereIn('payment_id', [$order->payment_id, $part->id])->get();

        expect($order->status)->toBe(OrderStatus::Paid)
            ->and($order->payment->status)->toBe(PaymentStatus::Paid)
            ->and($part->status)->toBe(PaymentStatus::Paid)
            ->and($part->settled_amount?->toDecimal())->toBe('6000.00')
            ->and($this->wallet->total->toDecimal())->toBe('0.00')
            ->and($this->wallet->reserved->toDecimal())->toBe('0.00')
            ->and($this->wallet->platform_credit->toDecimal())->toBe('0.00')
            ->and($invoices)->toHaveCount(2)
            ->and($invoices->reduce(fn (Money $sum, Invoice $invoice) => $sum->plus($invoice->total), Money::zero(Currency::BDT))->toDecimal())->toBe('20000.00')
            ->and($order->paidWithOrder()?->toDecimal())->toBe('20000.00');

        // Platform credit first, then withdrawable money, each addressed to the wallet part.
        expect(LedgerEntry::query()->where('payment_id', $part->id)->get()->map(fn (LedgerEntry $entry) => $entry->balance_type->value.':'.$entry->amount()->toDecimal())->sort()->values()->all())
            ->toBe(['platform_credit:2000.00', 'withdrawable:4000.00']);

        // A repeated notification spends nothing again.
        wholesaleOrderNotify($order)->assertOk();

        expect($this->wallet->refresh()->total->toDecimal())->toBe('0.00')
            ->and(LedgerEntry::query()->where('payment_id', $part->id)->count())->toBe(2);
    });

    it('gives the wallet\'s part back at once when the gateway declines, and cancels the order like any declined payment', function () {
        wholesaleOrderPlaceSplit('6000.00')->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();
        $this->validation['status'] = 'FAILED';

        $this->get(route('wholesale.orders.payment.failed', ['order' => $order->public_id, ...wholesaleOrderIpn((string) $order->payment?->reference)]));

        $order->refresh();
        $this->wallet->refresh();

        expect($order->status)->toBe(OrderStatus::Cancelled)
            ->and($order->payment->status)->toBe(PaymentStatus::Failed)
            ->and($order->payment->walletPart->status)->toBe(PaymentStatus::Cancelled)
            ->and($this->wallet->reserved->toDecimal())->toBe('0.00')
            ->and($this->wallet->usableBalance()->toDecimal())->toBe('6000.00')
            ->and($this->wallet->total->toDecimal())->toBe('6000.00');
    });

    it('gives it back when the payment window closes', function () {
        wholesaleOrderPlaceSplit('6000.00')->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();

        $this->travelTo($order->payment->expires_at->addMinute());
        app(ExpireUnpaidOrders::class)->handle();

        expect($order->refresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($order->payment->walletPart->status)->toBe(PaymentStatus::Cancelled)
            ->and($this->wallet->refresh()->usableBalance()->toDecimal())->toBe('6000.00');
    });

    it('refuses, and keeps nothing, when the wallet can spend another amount than the page showed', function () {
        wholesaleOrderPlaceSplit('5000.00')->assertSessionHasErrors('payment_method');

        expect(Order::query()->count())->toBe(0)
            ->and(Payment::query()->count())->toBe(0)
            ->and($this->wallet->refresh()->reserved->toDecimal())->toBe('0.00');
    });

    it('refuses to split an order the wallet can pay alone', function () {
        wholesaleOrderWalletFunded('0.00', '0.00');
        app(WalletService::class)->credit($this->wallet, LedgerTransactionType::SalesCredit, Money::fromDecimal('14000.00', Currency::BDT), new PostingContext(source: 'test', description: 'More', idempotencyKey: 'fund:more'));

        wholesaleOrderPlaceSplit('20000.00')->assertSessionHasErrors('payment_method');

        expect(Order::query()->count())->toBe(0);
    });

    it('returns both parts to the wallet when the business cancels the paid order', function () {
        wholesaleOrderPlaceSplit('6000.00')->assertSessionHasNoErrors();
        $order = Order::query()->where('business_account_id', $this->karim->id)->sole();
        $this->validation['tran_id'] = $order->payment?->reference;
        $this->validation['currency_amount'] = '14000.00';
        wholesaleOrderNotify($order)->assertOk();

        $this->post(route('wholesale.orders.cancellation.store', $order->public_id), ['reason' => 'Ordered the wrong model.'])
            ->assertSessionHasNoErrors();

        $order->refresh();
        $this->wallet->refresh();

        // The wallet's part as it was spent; the online part as withdrawable money (D34).
        expect($order->status)->toBe(OrderStatus::Refunded)
            ->and($order->payment->status)->toBe(PaymentStatus::Refunded)
            ->and($order->payment->walletPart->status)->toBe(PaymentStatus::Refunded)
            ->and($this->wallet->total->toDecimal())->toBe('20000.00')
            ->and($this->wallet->platform_credit->toDecimal())->toBe('2000.00');
    });
});
