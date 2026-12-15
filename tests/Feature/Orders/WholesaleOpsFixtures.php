<?php

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Inventory\Enums\ReservationKind;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockLedger;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Actions\ConfirmOrderPayment;
use App\Domain\Order\Actions\PayOrderFromWallet;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Enums\WholesalePaymentModel;
use App\Domain\Order\Models\Order;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Support\Str;

/*
 * A wholesale purchase as the checkout leaves it, for the tests of what happens
 * to it afterwards: central stock in one Banij warehouse, one line holding some
 * of it, and its payment settled through the application's own actions. Not a
 * test file: Pest only runs *Test.php. Names are prefixed because Pest's
 * helpers share one global namespace.
 */

/** A Banij warehouse approved for courier labels. */
function wholesaleOpsWarehouse(): Warehouse
{
    return Warehouse::create([
        'code' => 'WO-'.Str::upper(Str::random(5)),
        'name' => 'Banij Tejgaon Hub',
        'is_active' => true,
        'courier_contact_name' => 'Karim Dispatch',
        'courier_phone' => '01800000001',
        'return_address_line' => '12 Tejgaon Industrial Area',
        'return_area' => 'Tejgaon',
        'return_district' => 'Dhaka',
        'return_postcode' => '1208',
        'usable_for_courier_labels' => true,
    ]);
}

/** Central stock of a new product: fifty units, in `$warehouse` or one of its own. */
function wholesaleOpsStock(?Warehouse $warehouse = null, int $units = 50): StockItem
{
    $item = StockItem::create([
        'warehouse_id' => ($warehouse ?? wholesaleOpsWarehouse())->id,
        'product_id' => websiteTestProduct()->id,
    ]);
    app(StockLedger::class)->move($item, null, StockBucket::Available, $units, StockMovementType::Adjustment);

    return $item->refresh();
}

/**
 * A wholesale order waiting for its payment: `$quantity` units at ৳500 plus
 * ৳100 delivery, its stock held.
 *
 * @param  array<string, mixed>  $overrides
 */
function wholesaleOpsOrder(BusinessAccount $account, StockItem $stock, int $quantity = 2, array $overrides = []): Order
{
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $unit = $money('500.00');
    $subtotal = $unit->multipliedBy($quantity);
    $total = $subtotal->plus($money('100.00'));

    $order = Order::factory()->create([
        'business_account_id' => $account->id,
        'source' => OrderSource::ErpWholesale,
        'wholesale_destination' => WholesaleDestination::Address,
        'wholesale_payment_model' => WholesalePaymentModel::Full,
        'customer' => ['business_name' => $account->name, 'contact_name' => 'Rahim Uddin', 'email' => 'rahim@example.test', 'mobile' => '+8801712345678'],
        'shipping_address' => [
            'contact_name' => 'Karim Receiver', 'contact_mobile' => '+8801911111111',
            'line_1' => 'House 12, Road 5', 'line_2' => null, 'area' => 'Mirpur', 'city' => 'Dhaka', 'district' => 'Dhaka', 'postcode' => '1216', 'country' => 'BD',
        ],
        'subtotal' => $subtotal,
        'delivery' => $money('100.00'),
        'total' => $total,
        ...$overrides,
    ]);

    $product = $stock->product()->firstOrFail();
    $reservation = app(StockReservations::class)->reserve($product, null, $quantity, ReservationKind::OnlinePayment, $order->reference.'-L1', $account);

    $order->items()->create([
        'line_number' => 1, 'product_id' => $product->id, 'sku' => $product->sku,
        'product_name' => $product->name, 'quantity' => $quantity, 'currency_code' => 'BDT',
        'unit_price' => $unit, 'line_subtotal' => $subtotal, 'line_total' => $subtotal,
        'stock_reservation_id' => $reservation->id,
    ]);

    $order->payment->forceFill(['amount' => $total, 'expires_at' => now()->addMinutes(20)])->save();

    return $order->refresh();
}

/** The gateway settles it, and the order's own confirmation runs. */
function wholesaleOpsPayOnline(Order $order): Order
{
    $payment = $order->payment;
    $payment->forceFill(['gateway' => 'sslcommerz'])->save();
    $payment->transitionTo(PaymentStatus::Initiated)->save();
    $payment->transitionTo(PaymentStatus::Paid);
    $payment->forceFill(['completed_at' => now(), 'settled_amount' => $payment->amount, 'gateway_reference' => 'ops-'.Str::random(8)])->save();

    app(ConfirmOrderPayment::class)->handle($payment->refresh());

    return $order->refresh();
}

/** Paid from the business's own wallet, which must already hold enough. */
function wholesaleOpsPayFromWallet(Order $order): Order
{
    $order->payment->forceFill(['gateway' => WalletPaymentMethod::NAME])->save();

    app(PayOrderFromWallet::class)->handle($order->refresh(), $order->businessAccount->owner);

    return $order->refresh();
}
