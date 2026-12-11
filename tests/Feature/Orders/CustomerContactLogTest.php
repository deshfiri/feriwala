<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderCustomerContact;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The customer contact log on an order (D59): staff record each call or
 * message with the customer, and everyone working the order sees the history.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->account = testBusinessAccount(AccountStatus::Active);
    $this->manager = testPlatformStaff(PlatformRole::OrderManager);
    $this->order = Order::factory()->create(['business_account_id' => $this->account->id]);
});

function customerContactPost(array $fields = []): TestResponse
{
    return test()->postJson(route('admin.orders.contacts.store', test()->order->public_id), [
        'channel' => 'call',
        'direction' => 'outbound',
        'outcome' => 'reached',
        'summary' => 'Customer will be home after 5pm.',
        'next_step' => 'Ask the courier to deliver in the evening.',
        ...$fields,
    ]);
}

it('logs a call with what the customer said and what happens next, and audits it', function () {
    $followUp = now()->addDay()->startOfMinute();

    $this->actingAs($this->manager);
    $answer = customerContactPost(['follow_up_at' => $followUp->format('Y-m-d\TH:i')])
        ->assertCreated()
        ->assertJsonPath('contact.channel', 'call')
        ->assertJsonPath('contact.outcome', 'reached')
        ->assertJsonPath('contact.outcome_tone', 'success')
        ->assertJsonPath('contact.author', $this->manager->name)
        ->json('contact');

    $contact = OrderCustomerContact::query()->sole();

    expect($contact->public_id)->toBe($answer['id'])
        ->and($contact->summary)->toBe('Customer will be home after 5pm.')
        ->and($contact->follow_up_at?->equalTo($followUp))->toBeTrue()
        ->and(AuditLog::query()->where('action', 'order.customer_contact_logged')->sole()->after['outcome'])->toBe('reached');
});

it('needs what was said only when the customer was reached', function () {
    $this->actingAs($this->manager);

    customerContactPost(['summary' => ''])->assertJsonValidationErrors('summary');
    customerContactPost(['outcome' => 'no_answer', 'summary' => '', 'next_step' => 'Try again tomorrow.'])->assertCreated();
    customerContactPost(['outcome' => 'teleported'])->assertJsonValidationErrors('outcome');
    customerContactPost(['follow_up_at' => now()->subHour()->format('Y-m-d\TH:i')])->assertJsonValidationErrors('follow_up_at');

    expect(OrderCustomerContact::query()->count())->toBe(1);
});

it('refuses staff who may not work the order', function () {
    $this->actingAs(testPlatformStaff(PlatformRole::KycManager));

    customerContactPost()->assertForbidden();

    expect(OrderCustomerContact::query()->count())->toBe(0);
});

it('keeps every entry as written', function () {
    $this->actingAs($this->manager);
    customerContactPost()->assertCreated();
    $contact = OrderCustomerContact::query()->sole();

    expect(fn () => $contact->update(['summary' => 'Changed.']))->toThrow(LogicException::class)
        ->and(fn () => DB::table('order_customer_contacts')->where('id', $contact->id)->update(['summary' => 'Changed.']))->toThrow(QueryException::class)
        ->and(fn () => DB::table('order_customer_contacts')->where('id', $contact->id)->delete())->toThrow(QueryException::class);
});

it('shows the history, newest first, on the order page and in the list drawer', function () {
    $this->actingAs($this->manager);
    customerContactPost(['outcome' => 'no_answer', 'summary' => null])->assertCreated();
    $this->travel(5)->minutes();
    customerContactPost()->assertCreated();

    $this->get(route('admin.orders.show', $this->order->public_id))
        ->assertInertia(fn (Assert $page) => $page
            ->has('customer_contacts.entries', 2)
            ->where('customer_contacts.entries.0.outcome', 'reached')
            ->where('customer_contacts.entries.1.outcome', 'no_answer')
            ->where('customer_contacts.can_add', true)
            ->where('customer_contacts.url', route('admin.orders.contacts.store', $this->order->public_id)));

    $this->getJson(route('admin.orders.quick-view', $this->order->public_id))
        ->assertOk()
        ->assertJsonCount(2, 'customer_contacts.entries')
        ->assertJsonPath('customer_contacts.entries.0.outcome', 'reached');
});
