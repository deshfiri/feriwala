<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Queries\PartnerSearch;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * One partner search for every staff list (Project Owner, 2026-12-22): by the
 * Partner ID or its last six digits, the names, the emails and the mobiles,
 * however they are written.
 */

beforeEach(function () {
    $this->karim = partnerSearchAccount('Karim Textiles', 'BNJ-P-1226-000123', 'Karim Uddin', 'karim@example.com', '+8801712345678');
    $this->salma = partnerSearchAccount('Salma Fashion House', 'BNJ-P-0127-000124', 'Salma Akter', 'salma@shop.test', '+8801898765432');
    $this->other = partnerSearchAccount('Dhaka Gadgets', 'BNJ-P-0127-001230', 'Rahim Mia', 'rahim@gadgets.test', '+8801511122233');
});

function partnerSearchAccount(string $business, string $id, string $owner, string $email, string $mobile): BusinessAccount
{
    $account = BusinessAccount::factory()->create();
    DB::table('business_accounts')->where('id', $account->id)->update(['name' => $business, 'partner_number' => $id]);
    DB::table('users')->where('id', $account->owner_id)->update(['name' => $owner, 'email' => $email, 'mobile' => $mobile]);

    return $account->refresh();
}

/** @return list<string> the business names found */
function partnerSearchFinds(string $typed): array
{
    return DB::table('business_accounts')->whereIn('id', app(PartnerSearch::class)->ids($typed))->orderBy('name')->pluck('name')->all();
}

it('finds a partner by anything a staff member has to hand', function (string $typed, array $found) {
    expect(partnerSearchFinds($typed))->toBe($found);
})->with([
    'the whole Partner ID' => ['BNJ-P-1226-000123', ['Karim Textiles']],
    'written without dashes, in small letters' => ['bnjp1226000123', ['Karim Textiles']],
    'its month and serial' => ['1226-000123', ['Karim Textiles']],
    'the last six digits' => ['000123', ['Karim Textiles']],
    'the serial without its zeros' => ['123', ['Karim Textiles']],
    'the last six digits in Bangla' => ['০০০১২৪', ['Salma Fashion House']],
    'the mobile as people write it' => ['01712-345678', ['Karim Textiles']],
    'the mobile with the country code' => ['+880 1712 345678', ['Karim Textiles']],
    'part of the mobile' => ['98765432', ['Salma Fashion House']],
    'the email' => ['salma@shop.test', ['Salma Fashion House']],
    'part of the email' => ['@gadgets', ['Dhaka Gadgets']],
    'the business name, any case' => ['karim textiles', ['Karim Textiles']],
    'part of the business name' => ['fashion', ['Salma Fashion House']],
    'the owner\'s name' => ['Rahim', ['Dhaka Gadgets']],
    'two things at once' => ['karim 01712', ['Karim Textiles']],
    'words in another order' => ['house salma', ['Salma Fashion House']],
]);

it('takes a short number alone as the end of a Partner ID, not as any email or name with it in', function () {
    DB::table('users')->where('id', $this->salma->owner_id)->update(['email' => 'salma123@shop.test']);
    // An old ID with the same digits inside it is not the partner asked for.
    DB::table('business_id_history')->insert(['kind' => 'partner', 'owner_id' => $this->other->id, 'old_id' => 'BJ11231231231', 'new_id' => 'BNJ-P-0127-001230', 'replaced_at' => now()]);

    expect(partnerSearchFinds('123'))->toBe(['Karim Textiles'])
        ->and(partnerSearchFinds('salma123'))->toBe(['Salma Fashion House']);
});

it('finds nobody rather than everybody', function (string $typed) {
    expect(partnerSearchFinds($typed))->toBe([]);
})->with(['999999', 'BNJ-P-1226-999999', 'karim 01898', 'nobody@nowhere.test', 'zzzz']);

it('also finds the business\'s own email and mobile', function () {
    DB::table('business_accounts')->where('id', $this->karim->id)->update(['business_email' => 'orders@karimtextiles.com', 'business_mobile' => '+8801999888777']);

    expect(partnerSearchFinds('orders@karimtextiles'))->toBe(['Karim Textiles'])
        ->and(partnerSearchFinds('01999-888777'))->toBe(['Karim Textiles']);
});

it('lists the partner it plainly is first', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    // Registered last, so listed first when nothing is searched for.
    partnerSearchAccount('Zeta Store', 'BNJ-P-0227-000125', 'Abdul Karim', 'abdul@zeta.test', '+8801311122233');

    $this->actingAs(testPlatformStaff(PlatformRole::Admin))
        ->get(route('admin.accounts.index', ['search' => 'karim']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('accounts.data', 2)
            ->where('accounts.data.0.name', 'Karim Textiles')
            ->where('accounts.data.1.name', 'Zeta Store'));

    $this->actingAs(testPlatformStaff(PlatformRole::Admin))
        ->get(route('admin.accounts.index', ['search' => '000123']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('accounts.data', 1)
            ->where('accounts.data.0.partner_number', 'BNJ-P-1226-000123'));
});

it('is the search of the partner lists staff use', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = testPlatformStaff(PlatformRole::SuperAdmin);

    $this->actingAs($admin)
        ->get(route('admin.accounts.index', ['search' => '01712 345678']))
        ->assertInertia(fn (Assert $page) => $page->has('accounts.data', 1)->where('accounts.data.0.name', 'Karim Textiles'));

    websiteTestWallet($this->salma, '100.00');
    websiteTestWallet($this->karim, '100.00');

    $this->actingAs($admin)
        ->get(route('admin.wallets.index', ['search' => '000124']))
        ->assertInertia(fn (Assert $page) => $page->has('wallets.data', 1)->where('wallets.data.0.account', 'Salma Fashion House'));
});
