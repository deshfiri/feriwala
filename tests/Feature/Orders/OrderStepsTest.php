<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Order\Actions\AdvanceOrderStep;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStepAction;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * D48: every order that is not a storefront order goes one named step at a
 * time, as a storefront order does, through the same track moves as before.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::Admin);
    $this->order = Order::factory()->create(['source' => OrderSource::ErpWholesale]);
});

function orderStep(mixed $test, OrderStepAction $action)
{
    return $test->actingAs($test->staff)->post(route('admin.orders.steps.advance', [$test->order->public_id, $action->value]));
}

it('takes an order from Pending to Delivered with one button at a time', function () {
    $this->actingAs($this->staff)->get(route('admin.orders.show', $this->order->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('store_order', null)
            ->where('order_steps.timeline.next_action.key', 'confirm')
            ->where('order_steps.timeline.steps.0.state', 'current')
            ->where('order_steps.can.advance', true));

    foreach (OrderStepAction::cases() as $action) {
        // Processing waits for the booked, labelled parcel (D50): "Move to Processing" books it.
        if ($action === OrderStepAction::StartProcessing) {
            testLabelledParcel($this->order);
        }

        orderStep($this, $action)->assertSessionHasNoErrors();
        expect(AdvanceOrderStep::reached($this->order->refresh(), $action))->toBeTrue();
    }

    expect($this->order->fulfillment_status)->toBe(OrderFulfillmentStatus::Fulfilled)
        ->and($this->order->delivery_status)->toBe(OrderDeliveryStatus::Delivered)
        // Each move made on its track, as staff would have made it one by one.
        ->and($this->order->fulfillmentStatusHistory()->pluck('new_status')->map->value->all())
        ->toBe(['source_allocation_pending', 'processing', 'picking', 'packing', 'ready_for_dispatch', 'fulfilled'])
        ->and($this->order->deliveryStatusHistory()->pluck('new_status')->map->value->all())
        ->toBe(['courier_assigned', 'shipped', 'out_for_delivery', 'delivered']);

    $this->get(route('admin.orders.show', $this->order->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('order_steps.timeline.next_action', null)
            // Seven steps: no separate Packing step (D50).
            ->where('order_steps.timeline.steps.6.key', 'delivered')
            ->where('order_steps.timeline.steps.6.state', 'current')
            ->where('order_steps.timeline.steps.3.state', 'done')
            ->where('order_steps.timeline.steps', fn ($steps) => ! collect($steps)->pluck('key')->contains('packing'))
            ->where('order_steps.timeline.booking', ['may_book' => true, 'has_label' => true]));
});

it('refuses to move the order to Processing until its parcel is booked and labelled', function () {
    orderStep($this, OrderStepAction::Confirm)->assertSessionHasNoErrors();

    orderStep($this, OrderStepAction::StartProcessing)->assertSessionHasErrors();
    expect($this->order->refresh()->fulfillment_status)->toBe(OrderFulfillmentStatus::SourceAllocationPending);

    testLabelledParcel($this->order);

    orderStep($this, OrderStepAction::StartProcessing)->assertSessionHasNoErrors();
    orderStep($this, OrderStepAction::MarkPacked)->assertSessionHasNoErrors();
    expect($this->order->refresh()->fulfillment_status)->toBe(OrderFulfillmentStatus::ReadyForDispatch);
});

it('takes only the next step, and answers the same step twice without moving again', function () {
    orderStep($this, OrderStepAction::StartPacking)->assertSessionHasErrors('action');
    orderStep($this, OrderStepAction::Dispatch)->assertSessionHasErrors('action');

    orderStep($this, OrderStepAction::Confirm)->assertSessionHasNoErrors();
    orderStep($this, OrderStepAction::Confirm)->assertSessionHasNoErrors();

    expect($this->order->fulfillmentStatusHistory()->count())->toBe(1);
});

it('offers no step while the order is held or cancelled, and keeps the other changes', function () {
    $this->order->forceFill(['fulfillment_status' => OrderFulfillmentStatus::OnHold])->save();

    $this->actingAs($this->staff)->get(route('admin.orders.show', $this->order->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->where('order_steps.timeline.next_action', null)
            ->where('order_steps.timeline.exception', 'on_hold')
            ->where('order_steps.can.advance', false)
            ->has('order.lifecycle.fulfillment.available_actions'));

    orderStep($this, OrderStepAction::StartProcessing)->assertSessionHasErrors('action');
});

it('leaves a storefront order to its own steps', function () {
    $website = (new Order)->forceFill(['source' => OrderSource::Website, 'fulfillment_status' => OrderFulfillmentStatus::PendingReview, 'delivery_status' => OrderDeliveryStatus::NotShipped]);

    expect(AdvanceOrderStep::nextFor($website))->toBeNull()
        ->and(fn () => app(AdvanceOrderStep::class)->handle($website, OrderStepAction::Confirm, $this->staff))->toThrow(StoreOrderRefused::class);
});

it('is refused to someone who may not move orders', function () {
    $viewer = testPlatformStaff(PlatformRole::ReportViewer);

    $this->actingAs($viewer)->post(route('admin.orders.steps.advance', [$this->order->public_id, 'confirm']))->assertForbidden();
    expect($this->order->refresh()->fulfillment_status)->toBe(OrderFulfillmentStatus::PendingReview);
});

it('never offers a step whose stage the order already stands at (2026-12-14)', function () {
    // Paid, so Confirmed, though the fulfilment track has not moved yet.
    $paid = (new Order)->forceFill([
        'source' => OrderSource::ErpWholesale,
        'stage' => OrderStage::Confirmed,
        'fulfillment_status' => OrderFulfillmentStatus::PendingReview,
        'delivery_status' => OrderDeliveryStatus::NotShipped,
    ]);

    expect(AdvanceOrderStep::nextFor($paid))->not->toBe(OrderStepAction::Confirm);

    // In Processing while its sources are being allocated: the next stage is Packed.
    $processing = (new Order)->forceFill([
        'source' => OrderSource::ErpWholesale,
        'stage' => OrderStage::Processing,
        'fulfillment_status' => OrderFulfillmentStatus::SourceAllocationPending,
        'delivery_status' => OrderDeliveryStatus::NotShipped,
    ]);

    expect(AdvanceOrderStep::nextFor($processing))->not->toBe(OrderStepAction::StartProcessing)
        ->and(AdvanceOrderStep::nextFor($processing))->not->toBe(OrderStepAction::Confirm);
});
