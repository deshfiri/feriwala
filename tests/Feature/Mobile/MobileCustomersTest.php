<?php

use App\Domain\Account\Enums\AccountRole;
use App\Domain\ExternalStore\Models\ExternalCustomer;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/*
 * The business's customers over the mobile API (D29): the web's Customers
 * screen, store by store, self-scoped and behind order access.
 */

beforeEach(function () {
    $this->account = externalStoreAccount(limit: 2);
    $this->owner = $this->account->owner;
    $this->store = externalStoreConnected($this->account, 'one.example.com');
});

test('lists the account\'s own customers with their totals', function () {
    externalStoreRecordOrder($this->store, ['customer_id' => null, 'customer' => ['name' => 'Khalid Hasan', 'phone' => '01700000000']]);
    externalStoreRecordOrder(externalStoreConnected(externalStoreAccount(), 'other.example.com'));

    Sanctum::actingAs($this->owner);

    $this->getJson(route('mobile.v1.customers.index', ['audience' => 'all']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Khalid Hasan')
        ->assertJsonPath('data.0.kind', 'external')
        ->assertJsonPath('data.0.orders_count', 1)
        ->assertJsonMissingPath('data.0.href')
        ->assertJsonPath('filters.audience', 'all')
        ->assertJsonStructure(['meta' => ['current_page', 'total'], 'stores']);
});

test('shows one customer with their orders, and not another business\'s', function () {
    externalStoreRecordOrder($this->store, ['status' => 'delivered']);
    $mine = ExternalCustomer::query()->sole();
    externalStoreRecordOrder(externalStoreConnected(externalStoreAccount(), 'other.example.com'));
    $theirs = ExternalCustomer::query()->whereKeyNot($mine->id)->sole();

    Sanctum::actingAs($this->owner);

    $this->getJson(route('mobile.v1.customers.show', ['external', $mine->public_id]))
        ->assertOk()
        ->assertJsonPath('data.stats.total', 1)
        ->assertJsonCount(1, 'data.orders');

    $this->getJson(route('mobile.v1.customers.show', ['external', $theirs->public_id]))->assertNotFound();
});

test('is closed to a member without order access', function () {
    Sanctum::actingAs(User::factory()->staffOf($this->account, AccountRole::Staff)->create());

    $this->getJson(route('mobile.v1.customers.index'))->assertForbidden();
});
