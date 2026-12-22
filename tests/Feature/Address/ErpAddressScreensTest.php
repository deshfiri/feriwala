<?php

use App\Domain\Account\Enums\AccountRole;
use App\Domain\Account\Enums\AccountStatus;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\AddressStatus;
use App\Domain\Address\Enums\ClientAddressType;
use App\Domain\Address\Models\SharedAddress;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function erpAddressTestPayload(array $chain, array $overrides = []): array
{
    return [
        'type' => ClientAddressType::Business->value,
        'contact_name' => 'Karim Traders',
        'contact_mobile' => '+8801711111111',
        'division_id' => $chain['division']->id,
        'district_id' => $chain['district']->id,
        'upazila_id' => $chain['upazila']->id,
        'union_id' => $chain['union']->id,
        'detailed_address' => 'House 1, Road 2',
        ...$overrides,
    ];
}

it('lists, creates, edits, sets default and archives an address end-to-end', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    $owner = $account->owner;
    $chain = addressTestLocationChain();

    $this->actingAs($owner)->get(route('addresses.index'))->assertOk();

    $this->actingAs($owner)
        ->post(route('addresses.store'), erpAddressTestPayload($chain, ['is_default' => true]))
        ->assertRedirect();

    $address = SharedAddress::query()->firstOrFail();
    expect($address->is_default)->toBeTrue()
        ->and($address->owner_id)->toBe($account->id);

    $this->actingAs($owner)
        ->put(route('addresses.update', $address->public_id), erpAddressTestPayload($chain, [
            'contact_name' => 'Karim Traders Ltd',
            'union_id' => null,
        ]))
        ->assertRedirect();

    expect($address->refresh()->contact_name)->toBe('Karim Traders Ltd')
        ->and($address->union_id)->toBeNull();

    $second = addressTestCreate(AddressOwnerType::BusinessAccount, $account->id, [
        'type' => ClientAddressType::Business->value,
    ]);

    $this->actingAs($owner)
        ->post(route('addresses.default', $second->public_id))
        ->assertRedirect();

    expect($second->refresh()->is_default)->toBeTrue()
        ->and($address->refresh()->is_default)->toBeFalse();

    $this->actingAs($owner)
        ->post(route('addresses.archive', $second->public_id))
        ->assertRedirect();

    expect($second->refresh()->status)->toBe(AddressStatus::Archived)
        ->and($second->is_default)->toBeFalse();
});

it('refuses to reach another account\'s address (§31.3)', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    $other = testBusinessAccount(AccountStatus::Active);
    $address = addressTestCreate(AddressOwnerType::BusinessAccount, $other->id);
    $chain = addressTestLocationChain();

    $this->actingAs($account->owner)
        ->put(route('addresses.update', $address->public_id), erpAddressTestPayload($chain))
        ->assertNotFound();

    $this->actingAs($account->owner)
        ->post(route('addresses.archive', $address->public_id))
        ->assertNotFound();
});

it('deletes an address nothing points at, and only the account\'s own', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    $address = addressTestCreate(AddressOwnerType::BusinessAccount, $account->id);
    $foreign = addressTestCreate(AddressOwnerType::BusinessAccount, testBusinessAccount(AccountStatus::Active)->id);

    $this->actingAs($account->owner)
        ->delete(route('addresses.destroy', $foreign->public_id))
        ->assertNotFound();

    $this->actingAs($account->owner)
        ->from(route('addresses.index'))
        ->delete(route('addresses.destroy', $address->public_id))
        ->assertRedirect(route('addresses.index'))
        ->assertSessionHas('success', __('address.flash.deleted'));

    expect(SharedAddress::query()->whereKey($address->id)->exists())->toBeFalse()
        ->and(SharedAddress::query()->whereKey($foreign->id)->exists())->toBeTrue();
});

it('takes an address a record still points at out of the book, keeping it for that record', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    $address = addressTestCreate(AddressOwnerType::BusinessAccount, $account->id);

    // A record holding on to the address, as a damage pickup does.
    Schema::create('address_delete_probe', function (Blueprint $table) {
        $table->id();
        $table->foreignId('shared_address_id')->constrained('shared_addresses')->restrictOnDelete();
    });
    DB::table('address_delete_probe')->insert(['shared_address_id' => $address->id]);

    $this->actingAs($account->owner)
        ->delete(route('addresses.destroy', $address->public_id))
        ->assertRedirect();

    expect($address->refresh()->status)->toBe(AddressStatus::Archived)
        ->and($address->is_default)->toBeFalse();

    $this->actingAs($account->owner)
        ->get(route('addresses.index'))
        ->assertInertia(fn ($page) => $page->where('addresses', fn ($rows) => collect($rows)->doesntContain('id', $address->public_id)));
});

it('narrows the address book by what was typed and by type, keeping the filters', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    $chain = addressTestLocationChain();

    $this->actingAs($account->owner)->post(route('addresses.store'), erpAddressTestPayload($chain, ['contact_name' => 'Rahim Store']))->assertRedirect();
    $this->actingAs($account->owner)->post(route('addresses.store'), erpAddressTestPayload($chain, ['contact_name' => 'Karim Depot']))->assertRedirect();

    $this->actingAs($account->owner)
        ->get(route('addresses.index', ['search' => 'rahim']))
        ->assertInertia(fn ($page) => $page
            ->has('addresses', 1)
            ->where('addresses.0.contact_name', 'Rahim Store')
            ->where('filters', ['search' => 'rahim', 'type' => null]));

    // Nothing matches: an empty list, the filters still there; an unknown type is ignored.
    $this->actingAs($account->owner)
        ->get(route('addresses.index', ['search' => 'nobody', 'type' => 'castle']))
        ->assertInertia(fn ($page) => $page
            ->has('addresses', 0)
            ->where('filters', ['search' => 'nobody', 'type' => null]));
});

it('finds an address by its mobile however it is typed, or the contact\'s name in any order', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    $chain = addressTestLocationChain();

    $this->actingAs($account->owner)->post(route('addresses.store'), erpAddressTestPayload($chain, ['contact_name' => 'Rahim Store', 'contact_mobile' => '01712345678']))->assertRedirect();
    $this->actingAs($account->owner)->post(route('addresses.store'), erpAddressTestPayload($chain, ['contact_name' => 'Karim Depot', 'contact_mobile' => '01898765432']))->assertRedirect();

    foreach (['+880 1712-345678' => 'Rahim Store', 'depot karim' => 'Karim Depot'] as $search => $name) {
        $this->actingAs($account->owner)
            ->get(route('addresses.index', ['search' => $search]))
            ->assertInertia(fn ($page) => $page->has('addresses', 1)->where('addresses.0.contact_name', $name));
    }
});

it('refuses a plain staff member the create ability', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    $staff = User::factory()->create();
    $account->memberships()->create(['user_id' => $staff->id, 'role' => AccountRole::Staff]);
    $chain = addressTestLocationChain();

    $this->actingAs($staff)
        ->post(route('addresses.store'), erpAddressTestPayload($chain))
        ->assertForbidden();
});

it('rejects a union that does not belong to the chosen upazila', function () {
    $account = testBusinessAccount(AccountStatus::Active);
    $chain = addressTestLocationChain();
    $otherChain = addressTestLocationChain();

    $this->actingAs($account->owner)
        ->post(route('addresses.store'), erpAddressTestPayload($chain, ['union_id' => $otherChain['union']->id]))
        ->assertInvalid(['union_id']);
});
