<?php

use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Models\CourierProvider;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\Actions\AdvanceOrderDeliveryStatus;
use App\Domain\Order\Actions\ReceiveCourierReturn;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\CourierReturnItem;
use App\Domain\Order\Models\Order;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use App\Support\StatusHistory\StatusChange;

/*
 * A courier brings back a parcel with goods Banij bought from a vendor (D131): Banij's
 * check approved them, so the vendor is paid for them. They are Banij's, and go into its
 * own warehouse. The vendor keeps its pay, and gets nothing back into its stock.
 *
 * The order is ten panjabis from Banij's own stock and four scarves checkout gave a vendor
 * at ৳200, so ৳800 to the vendor.
 */
beforeEach(fn () => heldVendorWorld());

/** The order's parcel leaves with a courier. */
function boughtGoodsSent(Order $order): Order
{
    Shipment::create([
        'order_id' => $order->id,
        'courier_provider_id' => CourierProvider::query()->where('code', CourierProviderCode::Manual->value)->firstOrFail()->id,
        'warehouse_id' => test()->warehouse->id,
        'status' => OrderCourierStatus::Assigned,
        'tracking_number' => 'RTO-BOUGHT',
        'currency_code' => 'BDT',
        'delivery_charge' => Money::fromDecimal('80.00', Currency::BDT),
        'cod_amount' => Money::zero(Currency::BDT),
    ]);

    foreach ([OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped] as $step) {
        $order->refresh()->moveDeliveryTo($step, new StatusChange(reason: 'Handed to the courier by the test.'), OrderStatusChangeSource::Staff);
    }

    return $order->refresh();
}

/** Nobody took it, the courier brings it back, and staff count every unit in as good. */
function boughtGoodsComeBack(Order $order): CourierReturn
{
    app(AdvanceOrderDeliveryStatus::class)->handle($order->refresh(), OrderDeliveryStatus::FailedDelivery, test()->staff, 'Customer was not at home.');
    $return = CourierReturn::query()->where('order_id', $order->id)->latest('id')->firstOrFail();

    return app(ReceiveCourierReturn::class)->handle(test()->staff, $return, $return->items()->get()
        ->mapWithKeys(fn (CourierReturnItem $line): array => [$line->public_id => ['restock' => $line->quantity_sent, 'damaged' => 0]])
        ->all());
}

it('puts what checkout\'s vendor supplied into Banij\'s warehouse, never into the vendor\'s stock', function () {
    $order = vendorOrderPaid();
    heldVendorCheck(heldVendorCollected());
    $vendorHas = heldVendorStock();
    $shelf = heldVendorShelf($this->scarf)['available'] ?? 0;

    boughtGoodsComeBack(boughtGoodsSent($order));

    expect(heldVendorStock())->toBe($vendorHas)
        ->and(heldVendorShelf($this->scarf)['available'] ?? 0)->toBe($shelf + 4)
        ->and(SupplierPayable::query()->sole()->netAmount()->toDecimal())->toBe('800.00');
});

it('counts what a vendor staff chose supplied, beside Banij\'s own units the line never took', function () {
    wholesaleFeePlace()->assertSessionHasNoErrors();
    $order = wholesaleFeeOrder();
    $shelf = array_sum(heldVendorShelf($this->panjabi));
    wholesaleFeeNotify($order->payment);
    $offer = heldVendorOffer($this->supplier, $this->panjabi);
    heldVendorPick($this->panjabi, $offer);
    heldVendorCheck(heldVendorCollected(SupplierFulfilmentCommitment::query()->where('order_item_id', heldVendorLine($this->panjabi)->id)->sole()));
    $vendorHas = heldVendorStock($offer);

    boughtGoodsComeBack(boughtGoodsSent($order));

    expect(heldVendorStock($offer))->toBe($vendorHas)
        ->and(heldVendorShelf($this->panjabi)['available'] ?? 0)->toBe($shelf + 10);
});

it('expects the parcel back where a vendor has the whole line and nothing of Banij\'s was held for it')->todo();
it('counts damaged units as Banij\'s damaged stock, and charges them as any other')->todo();
it('splits a line that came partly from a vendor and partly from a warehouse')->todo();
it('sends them again from Banij\'s warehouse, and takes them back there once more')->todo();
it('takes them in once when the order was cancelled while the courier had them')->todo();
it('gives units back to the vendor as before where delivery pays it (the rule before D131)')->todo();
