<?php

use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnCaseType;
use App\Domain\Order\Enums\ReturnStatus;
use App\Domain\Order\Models\Order;
use App\Support\StatusHistory\StatusChange;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * One stage per order that everybody sees (D50): worked out from the order's
 * own status, its fulfilment, delivery and courier tracks and its return or
 * exchange case — never set by hand, and always in step with them.
 */

/**
 * An unsaved order standing where the given tracks say.
 *
 * @param  array<string, mixed>  $tracks
 */
function orderStageOrder(array $tracks = []): Order
{
    return (new Order)->forceFill([
        'status' => OrderStatus::New,
        'fulfillment_status' => OrderFulfillmentStatus::PendingReview,
        'delivery_status' => OrderDeliveryStatus::NotShipped,
        'courier_status' => OrderCourierStatus::Unassigned,
        ...$tracks,
    ]);
}

describe('what the tracks add up to', function () {
    it('names each step from the order\'s own status', function (OrderStatus $status, OrderStage $stage) {
        expect(OrderStage::of(orderStageOrder(['status' => $status])))->toBe($stage);
    })->with([
        [OrderStatus::New, OrderStage::Pending],
        [OrderStatus::PaymentPending, OrderStage::Pending],
        [OrderStatus::Confirmed, OrderStage::Confirmed],
        [OrderStatus::Paid, OrderStage::Confirmed],
        [OrderStatus::Processing, OrderStage::Processing],
        [OrderStatus::Packing, OrderStage::Processing],
        [OrderStatus::ReadyForPickup, OrderStage::Packed],
        [OrderStatus::Shipped, OrderStage::Shipped],
        [OrderStatus::InTransit, OrderStage::Shipped],
        [OrderStatus::Delivered, OrderStage::Delivered],
        [OrderStatus::Completed, OrderStage::Delivered],
        [OrderStatus::OnHold, OrderStage::OnHold],
        [OrderStatus::Cancelled, OrderStage::Cancelled],
        [OrderStatus::DeliveryFailed, OrderStage::DeliveryFailed],
        [OrderStatus::Returned, OrderStage::Returned],
    ]);

    it('follows a paid wholesale order along its fulfilment and delivery tracks', function () {
        $paid = ['status' => OrderStatus::Paid];

        expect(OrderStage::of(orderStageOrder([...$paid, 'fulfillment_status' => OrderFulfillmentStatus::Processing])))->toBe(OrderStage::Processing)
            ->and(OrderStage::of(orderStageOrder([...$paid, 'fulfillment_status' => OrderFulfillmentStatus::ReadyForDispatch])))->toBe(OrderStage::Packed)
            ->and(OrderStage::of(orderStageOrder([...$paid, 'fulfillment_status' => OrderFulfillmentStatus::Fulfilled, 'delivery_status' => OrderDeliveryStatus::Shipped])))->toBe(OrderStage::Shipped)
            ->and(OrderStage::of(orderStageOrder([...$paid, 'delivery_status' => OrderDeliveryStatus::OutForDelivery])))->toBe(OrderStage::OutForDelivery)
            ->and(OrderStage::of(orderStageOrder([...$paid, 'delivery_status' => OrderDeliveryStatus::Delivered])))->toBe(OrderStage::Delivered);
    });

    it('does not call a parcel shipped when the courier is only booked', function () {
        $booked = orderStageOrder([
            'status' => OrderStatus::Processing,
            'fulfillment_status' => OrderFulfillmentStatus::Processing,
            'courier_status' => OrderCourierStatus::Assigned,
        ]);

        expect(OrderStage::of($booked))->toBe(OrderStage::Processing);
    });

    it('reads the courier\'s own last word: out for delivery, partly delivered, failed, back at origin', function () {
        $shipped = ['status' => OrderStatus::Shipped];

        expect(OrderStage::of(orderStageOrder([...$shipped, 'courier_status' => OrderCourierStatus::OutForDelivery])))->toBe(OrderStage::OutForDelivery)
            ->and(OrderStage::of(orderStageOrder([...$shipped, 'courier_status' => OrderCourierStatus::PartiallyDelivered])))->toBe(OrderStage::PartiallyDelivered)
            ->and(OrderStage::of(orderStageOrder([...$shipped, 'courier_status' => OrderCourierStatus::FailedDelivery])))->toBe(OrderStage::DeliveryFailed)
            ->and(OrderStage::of(orderStageOrder([...$shipped, 'courier_status' => OrderCourierStatus::ReturnedToOrigin])))->toBe(OrderStage::Returned);
    });

    it('calls a refund before dispatch a cancellation, and one after a return', function () {
        expect(OrderStage::of(orderStageOrder(['status' => OrderStatus::RefundPending])))->toBe(OrderStage::Cancelled)
            ->and(OrderStage::of(orderStageOrder(['status' => OrderStatus::Refunded, 'delivery_status' => OrderDeliveryStatus::Returned])))->toBe(OrderStage::Returned);
    });

    it('marks an exchange asked for until it is complete, and Exchanged only once it is', function () {
        $delivered = orderStageOrder(['status' => OrderStatus::Delivered]);

        expect(OrderStage::of($delivered, ReturnCaseType::Exchange, ReturnStatus::Requested))->toBe(OrderStage::ExchangeRequested)
            ->and(OrderStage::of($delivered, ReturnCaseType::Exchange, ReturnStatus::SettlementPending))->toBe(OrderStage::ExchangeRequested)
            // Settled, but the replacement is still on its way: not exchanged yet.
            ->and(OrderStage::of($delivered, ReturnCaseType::Exchange, ReturnStatus::Completed))->toBe(OrderStage::ExchangeRequested)
            ->and(OrderStage::of($delivered, ReturnCaseType::Exchange, ReturnStatus::Completed, replacementDelivered: true))->toBe(OrderStage::Exchanged)
            // A refused exchange leaves the order as it was.
            ->and(OrderStage::of($delivered, ReturnCaseType::Exchange, ReturnStatus::Rejected))->toBe(OrderStage::Delivered);
    });

    it('keeps an order Delivered while a return is only asked for, and Returned once the goods are back', function () {
        $delivered = orderStageOrder(['status' => OrderStatus::Delivered]);

        expect(OrderStage::of($delivered, ReturnCaseType::Return, ReturnStatus::Requested))->toBe(OrderStage::Delivered)
            ->and(OrderStage::of($delivered, ReturnCaseType::Return, ReturnStatus::WaitingForParcel))->toBe(OrderStage::Delivered)
            // Back with Banij, whatever the refund still owes.
            ->and(OrderStage::of($delivered, ReturnCaseType::Return, ReturnStatus::ParcelReceived))->toBe(OrderStage::Returned)
            ->and(OrderStage::of($delivered, ReturnCaseType::Return, ReturnStatus::SettlementPending))->toBe(OrderStage::Returned)
            ->and(OrderStage::of($delivered, ReturnCaseType::Return, ReturnStatus::Completed))->toBe(OrderStage::Returned);
    });
});

describe('the tracking a customer sees', function () {
    it('marks the steps before the stage done, the stage itself current and the rest to come', function () {
        $states = collect(OrderStage::Packed->tracking()['steps'])->pluck('state', 'key')->all();

        expect($states)->toBe([
            'pending' => 'done', 'confirmed' => 'done', 'processing' => 'done', 'packed' => 'current',
            'shipped' => 'upcoming', 'out_for_delivery' => 'upcoming', 'delivered' => 'upcoming',
        ])->and(OrderStage::Packed->tracking()['exception'])->toBeNull();
    });

    it('keeps every step done after delivery, with the exchange shown beside them', function () {
        $tracking = OrderStage::ExchangeRequested->tracking();

        expect(collect($tracking['steps'])->pluck('state')->unique()->all())->toBe(['done'])
            ->and($tracking['exception']['key'])->toBe('exchange_requested');
    });

    it('stops the steps at Shipped for a failed delivery, and shows none done for a bare cancellation', function () {
        expect(collect(OrderStage::DeliveryFailed->tracking()['steps'])->where('state', 'done')->pluck('key')->last())->toBe('shipped')
            ->and(collect(OrderStage::Cancelled->tracking()['steps'])->pluck('state')->unique()->all())->toBe(['upcoming']);
    });
});

describe('kept in step', function () {
    beforeEach(function () {
        caseTestSetUp();
    });

    it('moves the stage in the same write as the order\'s own status', function () {
        $order = caseTestDeliveredOrder();

        expect($order->refresh()->stage)->toBe(OrderStage::Delivered)
            ->and(DB::table('orders')->where('id', $order->id)->value('stage'))->toBe('delivered');
    });

    it('marks the order Exchange requested as soon as an exchange is asked for', function () {
        $order = caseTestDeliveredOrder();

        caseTestOpenReturn($order, 1, ReturnCaseType::Exchange);

        expect($order->refresh()->stage)->toBe(OrderStage::ExchangeRequested);
    });

    it('follows a status move made through the order\'s own history', function () {
        $order = caseTestDeliveredOrder();
        $order->moveTo(OrderStatus::Completed, new StatusChange(reason: 'Closed by the test.'), OrderStatusChangeSource::System);

        expect($order->refresh()->stage)->toBe(OrderStage::Delivered);
    });

    it('refuses a stage the list does not have', function () {
        $order = caseTestDeliveredOrder();

        expect(fn () => DB::table('orders')->where('id', $order->id)->update(['stage' => 'teleported']))
            ->toThrow(QueryException::class);
    });
});
