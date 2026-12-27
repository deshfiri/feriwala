<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFeeRate;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The Platform fee's rates (D140), on Admin → Settings → Payments: one for each
 * kind of sale and one for vendors, each switched on and set on its own, every
 * change kept.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
});

/** What the card sends: every rate as it starts, with `$changes` over them. */
function platformFeeSettingsPayload(array $changes = []): array
{
    return ['rates' => array_replace_recursive([
        'partner_cod' => ['enabled' => '1', 'percent' => '1'],
        'partner_online' => ['enabled' => '0', 'percent' => '0'],
        'wholesale' => ['enabled' => '0', 'percent' => '0'],
        'vendor' => ['enabled' => '0', 'percent' => '0'],
    ], $changes)];
}

function platformFeeSettingsSave(array $payload, bool $confirmed = true): TestResponse
{
    return test()
        ->withSession($confirmed ? ['auth.password_confirmed_at' => now()->getTimestamp()] : [])
        ->put(route('admin.gateways.platform-fee.update'), $payload);
}

describe('what it starts at', function () {
    it('charges cash on delivery 1%, and orders paid online, wholesale buying and vendors nothing, with an example of each', function () {
        $this->actingAs($this->admin)->get(route('admin.gateways.switches'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('can.manage_platform_fee', true)
                ->where('platform_fee.max', '20')
                ->has('platform_fee.rates', 4)
                ->where('platform_fee.rates.0.category', 'partner_cod')
                ->where('platform_fee.rates.0.enabled', true)
                ->where('platform_fee.rates.0.percent', '1')
                ->where('platform_fee.rates.0.example.products.amount', '1000.00')
                ->where('platform_fee.rates.0.example.fee.amount', '10.00')
                ->where('platform_fee.rates.1.category', 'partner_online')
                ->where('platform_fee.rates.1.enabled', false)
                ->where('platform_fee.rates.1.percent', '0')
                ->where('platform_fee.rates.1.example.fee.amount', '0.00')
                ->where('platform_fee.rates.2.category', 'wholesale')
                ->where('platform_fee.rates.2.label', 'Wholesale buying')
                ->where('platform_fee.rates.2.enabled', false)
                ->where('platform_fee.rates.2.percent', '0')
                ->where('platform_fee.rates.2.example.fee.amount', '0.00')
                ->where('platform_fee.rates.3.category', 'vendor')
                ->where('platform_fee.rates.3.label', 'Vendors')
                ->where('platform_fee.rates.3.enabled', false)
                ->where('platform_fee.rates.3.percent', '0')
                ->where('platform_fee.rates.3.example.fee.amount', '0.00')
                ->has('platform_fee.history', 4)
                ->where('platform_fee.history.0.before', null)
                ->where('platform_fee.history.0.by', null));
    });

    it('takes over the COD fee as it was set on the day it replaces it', function (?string $codFee, string $percent) {
        if ($codFee !== null) {
            $settings = app(SettingsRepository::class);
            $settings->define('delivery.success_fee_percent', 'delivery', SettingType::Decimal, label: 'COD fee (%)');
            $settings->set('delivery.success_fee_percent', $codFee);
        }

        platformFeeMigrateAgain('2027_03_25_100000_create_platform_fee_tables');

        $rates = app(PlatformFeeRates::class)->all();

        expect($rates['partner_cod']->percent)->toBe($percent)
            ->and($rates['partner_cod']->is_enabled)->toBeTrue()
            ->and($rates['partner_online']->charged())->toBe('0.00')
            ->and($rates['wholesale']->charged())->toBe('0.00')
            ->and($rates['vendor']->charged())->toBe('0.00');
    })->with([
        'set to 2.5%' => ['2.5', '2.50'],
        'set to nothing' => ['0', '0.00'],
        'never set: 1%' => [null, '1.00'],
    ]);

    it('leaves the COD fee no setting of its own, and gives it back, at the rate it was, only on a rollback', function () {
        $setting = fn (): ?stdClass => DB::table('settings')->where('key', 'delivery.success_fee_percent')->first();
        platformFeeRate(PlatformFeeCategory::PartnerCod, '4');
        expect($setting())->toBeNull();

        platformFeeMigrateAgain('2027_03_28_100000_remove_the_cod_fee_setting', function () use ($setting) {
            // As every deployment and rollback does.
            $settings = app(SettingsRepository::class);
            $settings->flush();

            expect($setting()->value)->toBe('1.00')
                ->and($setting()->type)->toBe('decimal')
                ->and($settings->get('delivery.success_fee_percent'))->toBe('1.00');
        });

        expect($setting())->toBeNull();
    });
});

describe('changing a rate', function () {
    it('saves a new version of each rate that changed, keeps the one before, and records who did', function () {
        $this->actingAs($this->admin);

        platformFeeSettingsSave(platformFeeSettingsPayload(['partner_cod' => ['percent' => '1.5'], 'partner_online' => ['enabled' => '1', 'percent' => '2']]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $rates = app(PlatformFeeRates::class);
        $audit = AuditLog::query()->where('action', 'platform_fee.rates_changed')->sole();

        expect($rates->current(PlatformFeeCategory::PartnerCod)->charged())->toBe('1.50')
            ->and($rates->current(PlatformFeeCategory::PartnerCod)->version)->toBe(2)
            ->and($rates->current(PlatformFeeCategory::PartnerCod)->changed_by)->toBe($this->admin->id)
            ->and($rates->current(PlatformFeeCategory::PartnerOnline)->charged())->toBe('2.00')
            ->and(PlatformFeeRate::query()->where('category', 'partner_cod')->where('version', 1)->sole()->percent)->toBe('1.00')
            ->and($audit->actor_id)->toBe($this->admin->id)
            ->and($audit->before['partner_cod'])->toBe(['enabled' => true, 'percent' => '1.00', 'version' => 1])
            ->and($audit->after['partner_cod'])->toBe(['enabled' => true, 'percent' => '1.50', 'version' => 2])
            ->and($audit->before['partner_online'])->toBe(['enabled' => false, 'percent' => '0.00', 'version' => 1])
            ->and($audit->after['partner_online'])->toBe(['enabled' => true, 'percent' => '2.00', 'version' => 2]);

        $this->get(route('admin.gateways.switches'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('platform_fee.rates.0.percent', '1.5')
                ->where('platform_fee.rates.0.example.fee.amount', '15.00')
                ->has('platform_fee.history', 6)
                ->where('platform_fee.history.0.label', 'Partner Selling, paid online')
                ->where('platform_fee.history.0.before', ['enabled' => false, 'percent' => '0'])
                ->where('platform_fee.history.0.after', ['enabled' => true, 'percent' => '2'])
                ->where('platform_fee.history.0.by', $this->admin->name)
                ->where('platform_fee.history.1.before', ['enabled' => true, 'percent' => '1'])
                ->where('platform_fee.history.1.after', ['enabled' => true, 'percent' => '1.5']));
    });

    it('changes one rate and leaves the others as they are', function () {
        $this->actingAs($this->admin);

        platformFeeSettingsSave(platformFeeSettingsPayload(['partner_online' => ['enabled' => '1', 'percent' => '0.75']]))->assertSessionHasNoErrors();

        $rates = app(PlatformFeeRates::class);

        expect($rates->current(PlatformFeeCategory::PartnerOnline)->charged())->toBe('0.75')
            ->and($rates->current(PlatformFeeCategory::PartnerCod)->version)->toBe(1)
            ->and($rates->current(PlatformFeeCategory::Wholesale)->version)->toBe(1)
            ->and($rates->current(PlatformFeeCategory::Vendor)->version)->toBe(1);

        platformFeeSettingsSave(platformFeeSettingsPayload(['partner_online' => ['enabled' => '1', 'percent' => '0.75'], 'vendor' => ['enabled' => '1', 'percent' => '1.5']]))->assertSessionHasNoErrors();

        expect($rates->current(PlatformFeeCategory::Vendor)->charged())->toBe('1.50')
            ->and($rates->current(PlatformFeeCategory::Vendor)->version)->toBe(2)
            ->and($rates->current(PlatformFeeCategory::PartnerOnline)->version)->toBe(2);

        platformFeeSettingsSave(platformFeeSettingsPayload(['partner_online' => ['enabled' => '1', 'percent' => '0.75'], 'wholesale' => ['enabled' => '1', 'percent' => '3'], 'vendor' => ['enabled' => '1', 'percent' => '1.5']]))->assertSessionHasNoErrors();

        expect($rates->current(PlatformFeeCategory::Wholesale)->charged())->toBe('3.00')
            ->and($rates->current(PlatformFeeCategory::Wholesale)->version)->toBe(2)
            ->and($rates->current(PlatformFeeCategory::Vendor)->version)->toBe(2);
    });

    it('charges nothing while a fee is off, and keeps its rate for when it is on again', function () {
        $this->actingAs($this->admin);

        platformFeeSettingsSave(platformFeeSettingsPayload(['partner_cod' => ['enabled' => '0', 'percent' => '3']]))->assertSessionHasNoErrors();
        $off = app(PlatformFeeRates::class)->current(PlatformFeeCategory::PartnerCod);

        expect($off->percent)->toBe('3.00')
            ->and($off->charged())->toBe('0.00')
            ->and(app(PlatformFeeRates::class)->on(Money::fromDecimal('1000.00'), PlatformFeeCategory::PartnerCod)->toDecimal())->toBe('0.00');
    });

    it('writes nothing when nothing changed', function () {
        $this->actingAs($this->admin);

        platformFeeSettingsSave(platformFeeSettingsPayload(['partner_cod' => ['percent' => '1.00']]))->assertSessionHasNoErrors();

        expect(PlatformFeeRate::query()->count())->toBe(4)
            ->and(AuditLog::query()->where('action', 'platform_fee.rates_changed')->exists())->toBeFalse();
    });

    it('refuses anything that is not a rate from 0 to 20', function (mixed $percent) {
        $this->actingAs($this->admin);

        platformFeeSettingsSave(platformFeeSettingsPayload(['partner_cod' => ['percent' => $percent]]))
            ->assertSessionHasErrors(['rates.partner_cod.percent' => __('platform_fee.settings.percent_invalid', ['max' => '20'])]);

        expect(PlatformFeeRate::query()->count())->toBe(4);
    })->with([
        'below zero' => '-1',
        'over the highest rate' => '20.01',
        'three decimals' => '1.005',
        'words' => 'one',
        'an exponent' => '1e1',
        'spaces inside' => '1 0',
        'a list' => [['1']],
    ]);

    it('asks for every rate and switch', function () {
        $this->actingAs($this->admin);

        platformFeeSettingsSave([])->assertSessionHasErrors([
            'rates.partner_cod.enabled', 'rates.partner_cod.percent',
            'rates.partner_online.enabled', 'rates.partner_online.percent',
            'rates.wholesale.enabled', 'rates.wholesale.percent',
            'rates.vendor.enabled', 'rates.vendor.percent',
        ]);
    });

    it('takes the highest rate and nothing at all', function (string $percent, string $saved) {
        $this->actingAs($this->admin);

        platformFeeSettingsSave(platformFeeSettingsPayload(['partner_cod' => ['percent' => $percent]]))->assertSessionHasNoErrors();

        expect(app(PlatformFeeRates::class)->current(PlatformFeeCategory::PartnerCod)->charged())->toBe($saved);
    })->with(['20%' => ['20', '20.00'], '0%' => ['0', '0.00']]);
});

describe('who may change it', function () {
    it('asks for the password first, and changes nothing until it is given', function () {
        $this->actingAs($this->admin);

        platformFeeSettingsSave(platformFeeSettingsPayload(['partner_cod' => ['percent' => '5']]), confirmed: false)
            ->assertRedirect(route('password.confirm'));

        expect(PlatformFeeRate::query()->count())->toBe(4);
    });

    it('refuses staff who may not price Banij\'s fees with a 403, and shows them no form', function () {
        $this->actingAs(testPlatformStaff(PlatformRole::OrderManager));

        platformFeeSettingsSave(platformFeeSettingsPayload(['partner_cod' => ['percent' => '5']]))->assertForbidden();

        expect(PlatformFeeRate::query()->count())->toBe(4);
    });

    it('refuses a Partner', function () {
        $this->actingAs(testBusinessAccount()->owner);

        expect(platformFeeSettingsSave(platformFeeSettingsPayload(['partner_cod' => ['percent' => '0']]))->status())->toBeIn([302, 403, 404])
            ->and(PlatformFeeRate::query()->count())->toBe(4);
    });
});

it('keeps every rate it has ever had, whatever the application does', function (Closure $change) {
    expect(fn () => DB::transaction($change))->toThrow(QueryException::class);
})->with([
    'an edit' => fn () => DB::table('platform_fee_rates')->update(['percent' => '9.00']),
    'a delete' => fn () => DB::table('platform_fee_rates')->delete(),
    'a rate over 100%' => fn () => DB::table('platform_fee_rates')->insert(['category' => 'partner_cod', 'version' => 9, 'is_enabled' => true, 'percent' => '101.00', 'created_at' => now()]),
    'the same version twice' => fn () => DB::table('platform_fee_rates')->insert(['category' => 'partner_cod', 'version' => 1, 'is_enabled' => true, 'percent' => '1.00', 'created_at' => now()]),
    'a kind of sale nobody knows' => fn () => DB::table('platform_fee_rates')->insert(['category' => 'something_else', 'version' => 1, 'is_enabled' => true, 'percent' => '1.00', 'created_at' => now()]),
]);

it('works while a newer version of Banij, going live, has already added a fee of its own', function () {
    DB::statement('ALTER TABLE platform_fee_rates DROP CONSTRAINT platform_fee_rates_category_known');
    DB::table('platform_fee_rates')->insert(['category' => 'a_later_kind', 'version' => 1, 'is_enabled' => true, 'percent' => '7.00', 'created_at' => now()]);

    expect(array_keys(app(PlatformFeeRates::class)->all()))->toBe(['partner_cod', 'partner_online', 'wholesale', 'vendor'])
        ->and(app(PlatformFeeRates::class)->on(Money::fromDecimal('1000.00'), PlatformFeeCategory::PartnerCod)->toDecimal())->toBe('10.00');

    $this->actingAs($this->admin)->get(route('admin.gateways.switches'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('platform_fee.rates', 4)
            ->has('platform_fee.history', 4));

    platformFeeSettingsSave(platformFeeSettingsPayload(['partner_cod' => ['percent' => '2']]))->assertSessionHasNoErrors();

    expect(app(PlatformFeeRates::class)->current(PlatformFeeCategory::PartnerCod)->percent)->toBe('2.00');
});
