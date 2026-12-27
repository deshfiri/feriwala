<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AddressType;
use App\Domain\Billing\Actions\DecideRefund;
use App\Domain\Billing\Actions\ProcessRefund;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Catalog\Enums\PackageScope;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockLedger;
use App\Domain\Order\Actions\AmendWholesaleOrder;
use App\Domain\Order\Data\OrderAmendment;
use App\Domain\Order\Data\OrderDetailsRevision;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderRevision;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFeeEntry;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\Actions\VerifyLedgerIntegrity;
use App\Domain\Wallet\Models\Wallet;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Wholesale\Actions\ConfirmCheckout;
use App\Domain\Wholesale\Actions\OpenCart;
use App\Domain\Wholesale\Actions\SaveCheckoutAddress;
use App\Domain\Wholesale\Data\CheckoutQuote;
use App\Domain\Wholesale\Models\Cart;
use App\Domain\Wholesale\Queries\PriceCheckout;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * Fixtures for the Platform fee on wholesale buying (D140). Orders are placed the way a
 * Partner places one: a cart, a confirmed checkout and a payment.
 *
 * The vehicle is ten panjabis at ৳500, ৳5,000 of products, with a ৳100 delivery. At the
 * 3% these tests charge the fee is ৳150 and the order comes to ৳5,250.
 */

/** A Partner who may buy wholesale, two products in Banij's stock, its payment gateway, staff, and the fee's rate. */
function wholesaleFeeWorld(string $percent = '3', string $wallet = '0.00'): void
{
    test()->travelTo(CarbonImmutable::parse('2026-11-01 08:00:00'));
    test()->seed(RolesAndPermissionsSeeder::class);

    $settings = app(SettingsRepository::class);
    $settings->define('payment.sslcommerz.mode', 'payment', SettingType::String, 'sandbox');
    $settings->define('payment.sslcommerz.sandbox.store_id', 'payment', SettingType::String, 'store', isEncrypted: true);
    $settings->define('payment.sslcommerz.sandbox.store_password', 'payment', SettingType::String, 'pass', isEncrypted: true);

    // What the gateway says of a payment, changed by a test through this object. Asked by
    // Banij itself, it answers, and has nothing of the payment yet: nobody has paid.
    test()->gateway = new ArrayObject(['status' => 'VALID', 'currency_type' => 'BDT', 'APIConnect' => 'DONE', 'element' => []]);
    Http::fake(fn (ClientRequest $request) => str_contains($request->url(), 'gwprocess')
        ? Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => test()->gateway['page'] ?? 'https://pay.test/go', 'sessionkey' => 'session-1'])
        : Http::response(test()->gateway->getArrayCopy()));

    websiteTestFee(FeeType::WholesaleDelivery, 10000);

    test()->admin = test()->staff = testPlatformStaff(PlatformRole::SuperAdmin);
    test()->account = websiteTestAccount(extra: [PackageFeature::WholesaleEnabled->value => '1']);
    test()->warehouse = Warehouse::create(['code' => 'DHK', 'name' => 'Dhaka', 'is_default' => true]);
    test()->category = Category::create(['name' => 'Clothing']);
    test()->panjabi = wholesaleFeeProduct('Cotton panjabi', '500.00');
    test()->scarf = wholesaleFeeProduct('Silk scarf', '300.00');

    websiteTestWallet(test()->account, $wallet);

    if (bccomp($percent, '0', 2) > 0) {
        platformFeeRate(PlatformFeeCategory::Wholesale, $percent);
    }
}

function wholesaleFeeProduct(string $name, string $price): Product
{
    $product = Product::create([
        'name' => $name,
        'sku' => 'WF-'.Str::upper(Str::random(6)),
        'category_id' => test()->category->id,
        'base_cost' => platformFeeTaka('100.00'),
        'wholesale_price' => platformFeeTaka($price),
        'min_order_quantity' => 1,
        'status' => ProductStatus::Active,
        'wholesale_status' => ProductStatus::WholesaleEnabled,
        'package_scope' => PackageScope::AllPackages,
    ]);
    $item = StockItem::create(['warehouse_id' => test()->warehouse->id, 'product_id' => $product->id]);
    app(StockLedger::class)->move($item, null, StockBucket::Available, 100, StockMovementType::Adjustment);

    return $product;
}

/**
 * Put these in the cart and give it both addresses.
 *
 * @param  list<array{0: Product, 1: int}>|null  $lines  ten panjabis when null
 */
function wholesaleFeeCart(?array $lines = null): Cart
{
    $owner = test()->account->owner;
    test()->actingAs($owner);

    foreach ($lines ?? [[test()->panjabi, 10]] as [$product, $quantity]) {
        test()->post(route('wholesale.cart.items.store'), ['product' => $product->slug, 'quantity' => $quantity])->assertSessionHasNoErrors();
    }

    foreach ([AddressType::Billing, AddressType::Shipping] as $type) {
        app(SaveCheckoutAddress::class)->handle($owner, $type, [
            'contact_name' => 'Karim Uddin', 'contact_mobile' => '01712345678',
            'line_1' => 'House 12, Road 5', 'area' => 'Mirpur', 'city' => 'Dhaka', 'postcode' => '1216',
        ]);
    }

    return app(OpenCart::class)->find($owner, test()->account) ?? throw new LogicException('The cart was just filled.');
}

/** The checkout as Banij prices it now. */
function wholesaleFeeQuote(): CheckoutQuote
{
    $account = test()->account->refresh();

    return app(PriceCheckout::class)->quote(app(OpenCart::class)->find($account->owner, $account), $account);
}

/** Confirm the checkout as it stands and place the order: the wallet pays at once, a gateway opens its page. */
function wholesaleFeePlace(string $method = 'sslcommerz', ?string $fromWallet = null): TestResponse
{
    $account = test()->account->refresh();
    $fingerprint = wholesaleFeeQuote()->fingerprint();
    app(ConfirmCheckout::class)->handle($account->owner, $account, $method, $fingerprint, $fromWallet !== null, $fromWallet);

    return test()->actingAs($account->owner)->post(route('wholesale.orders.store'), [
        'fingerprint' => $fingerprint,
        ...($fromWallet === null ? [] : ['wallet_part' => $fromWallet]),
    ]);
}

/** The account's newest order. */
function wholesaleFeeOrder(): Order
{
    return Order::query()->where('business_account_id', test()->account->id)->latest('id')->firstOrFail();
}

/** The gateway tells Banij the payment arrived, as SSLCommerz signs it. */
function wholesaleFeeNotify(Payment $payment, string $valId = 'val-1'): TestResponse
{
    test()->gateway['tran_id'] = $payment->reference;
    test()->gateway['currency_amount'] = $payment->amount->toDecimal();

    $fields = ['tran_id' => $payment->reference, 'val_id' => $valId, 'status' => 'VALID'];
    $signed = [...$fields, 'store_passwd' => md5('pass')];
    ksort($signed);

    return test()->post(route('webhooks.payment', 'sslcommerz'), $fields + [
        'verify_key' => 'tran_id,val_id,status',
        'verify_sign' => md5(implode('&', array_map(fn (string $key, string $value): string => $key.'='.$value, array_keys($signed), $signed))),
    ]);
}

/**
 * An order placed and paid.
 *
 * @param  list<array{0: Product, 1: int}>|null  $lines
 */
function wholesaleFeePaid(string $method = WalletPaymentMethod::NAME, ?array $lines = null): Order
{
    wholesaleFeeCart($lines);
    wholesaleFeePlace($method)->assertSessionHasNoErrors();
    $order = wholesaleFeeOrder();

    if ($method !== WalletPaymentMethod::NAME) {
        wholesaleFeeNotify($order->payment);
    }

    return $order->refresh();
}

/**
 * What staff save on the order: each line's new quantity, and a price where one is given.
 *
 * @param  list<array{0: OrderItem|Product, 1: int, 2?: string|null}>|null  $lines
 * @param  array{discount?: string, delivery?: string, extra?: string, extra_label?: string, key?: string}  $money
 */
function wholesaleFeeAmendment(Order $order, ?array $lines, array $money = []): OrderAmendment
{
    return new OrderAmendment(
        details: new OrderDetailsRevision(
            customer: [], shippingAddress: [], billingAddress: [], customerNote: null, noteGiven: false,
            reason: 'The business asked for this change.', internalNote: null,
            baseRevision: $order->refresh()->revision_number,
            idempotencyKey: $money['key'] ?? (string) Str::uuid(),
        ),
        lines: $lines === null ? null : array_map(fn (array $line): array => [
            'id' => $line[0] instanceof OrderItem ? $line[0]->public_id : null,
            'sku' => $line[0] instanceof OrderItem ? null : $line[0]->sku,
            'quantity' => $line[1],
            'unit_price' => $line[2] ?? null,
        ], $lines),
        discount: $money['discount'] ?? null,
        delivery: $money['delivery'] ?? null,
        passwordConfirmed: true,
        twoFactorEnabled: true,
        extraCharge: $money['extra'] ?? null,
        extraChargeLabel: $money['extra_label'] ?? null,
    );
}

/**
 * @param  list<array{0: OrderItem|Product, 1: int, 2?: string|null}>|null  $lines
 * @param  array{discount?: string, delivery?: string, extra?: string, extra_label?: string, key?: string}  $money
 */
function wholesaleFeeChange(Order $order, ?array $lines, array $money = []): OrderRevision
{
    return app(AmendWholesaleOrder::class)->handle(test()->admin, $order->refresh(), wholesaleFeeAmendment($order, $lines, $money));
}

/** Staff agree to a refund and send it: from the wallet it was paid with, it is back at once. */
function wholesaleFeeRefund(RefundRequest $refund): RefundRequest
{
    app(DecideRefund::class)->approve($refund->refresh(), test()->admin, 'Agreed with the business.');

    return app(ProcessRefund::class)->handle($refund->refresh(), test()->admin, passwordConfirmed: true, twoFactorEnabled: true)->refresh();
}

/**
 * Every figure of the order's money tells one story: what was paid less what went back
 * is what the order comes to, what is left of the fee is what the order says, and the
 * wallet's own entries add up.
 */
function wholesaleFeeAddsUp(Order $order): void
{
    $order->refresh();
    $of = fn (?string $purpose) => Payment::query()->where('payable_id', $order->id)->whereIn('status', ['paid', 'partially_refunded', 'refunded']);
    $paid = (string) $of(null)->sum('amount');
    $back = (string) RefundRequest::query()->where('status', RefundStatus::Processed->value)->whereIn('payment_id', $of(null)->pluck('id'))->sum('amount');
    $fee = PlatformFeeEntry::query()->whereHas('platformFee', fn ($record) => $record->where('order_id', $order->id))->get()
        ->reduce(fn (Money $sum, PlatformFeeEntry $entry): Money => $sum->plus($entry->signedAmount()), platformFeeTaka('0.00'));
    $wallet = Wallet::query()->where('business_account_id', test()->account->id)->first();

    expect(bcsub($paid, $back, 2))->toBe($order->total->toDecimal())
        ->and($fee->toDecimal())->toBe($order->platform_fee->toDecimal())
        ->and($wallet === null ? [] : app(VerifyLedgerIntegrity::class)->problemsFor($wallet))->toBe([]);
}

/** Everything in the Partner's wallet. */
function wholesaleFeeWallet(): string
{
    return Wallet::query()->where('business_account_id', test()->account->id)->first()?->total->toDecimal() ?? '0.00';
}

/** The order's figures, as "products 5000.00, discount 0.00, delivery 100.00, fee 150.00, total 5250.00". */
function wholesaleFeeTotals(Order $order): string
{
    $order->refresh();

    return "products {$order->subtotal->toDecimal()}, discount {$order->discount->toDecimal()}, delivery {$order->delivery->toDecimal()}, fee {$order->platform_fee->toDecimal()}, total {$order->total->toDecimal()}";
}
