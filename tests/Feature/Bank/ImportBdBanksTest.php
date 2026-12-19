<?php

use App\Domain\Bank\Actions\ImportBdBanks;
use App\Domain\Bank\Models\BdBank;
use App\Domain\Bank\Models\BdBankBranch;
use App\Domain\Bank\Models\BdBankImport;
use App\Domain\Location\Actions\ImportBdLocations;
use App\Domain\Location\Models\BdLocation;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Event;

/**
 * A minimal, valid `bdbanks.json`-shaped fixture — one bank, one branch —
 * small enough to assert exact counts against, unlike the real bundled file
 * (11,426 branches).
 *
 * @return array<string, mixed>
 */
function bdBankTestFixture(string $bankCode = '001', string $routingNumber = '001120100', ?string $district = 'DHAKA'): array
{
    return [
        'generated' => '2026-01-01',
        'counts' => ['banks' => 1, 'payable_banks' => 1, 'branches' => 1, 'districts' => 1],
        'districts' => [$district ?? 'DHAKA'],
        'banks' => [
            [
                'code' => $bankCode,
                'name' => "Test  Bank {$bankCode}",
                'payable' => true,
                'branches' => [
                    ['routing' => $routingNumber, 'name' => 'HEAD OFFICE', 'district' => $district],
                ],
                'source' => ['url' => 'https://bank.example/branches', 'checked' => '2026-01-01', 'kind' => 'first_party'],
            ],
        ],
    ];
}

function bdBankTestDistrict(string $nameEn = 'Dhaka'): BdLocation
{
    $division = BdLocation::query()->create([
        'type' => 'division',
        'source_id' => 'test-division-'.strtolower($nameEn),
        'source_parent_id' => null,
        'name_en' => $nameEn.' Division',
        'name_bn' => $nameEn.' Division',
        'is_active' => true,
    ]);

    return BdLocation::query()->create([
        'type' => 'district',
        'parent_id' => $division->id,
        'source_id' => 'test-district-'.strtolower($nameEn),
        'source_parent_id' => $division->source_id,
        'name_en' => $nameEn,
        'name_bn' => $nameEn,
        'is_active' => true,
    ]);
}

it('validates the bundled bank data with no problems', function () {
    app(ImportBdLocations::class)->handle('import');

    $report = app(ImportBdBanks::class)->handle('validate');

    expect($report->isValid())->toBeTrue()
        ->and($report->problems)->toBe([])
        ->and($report->unmatchedDistricts)->toBe([]);
});

it('imports the bundled bank data, resolving every district including the three reviewed aliases', function () {
    app(ImportBdLocations::class)->handle('import');

    $report = app(ImportBdBanks::class)->handle('import');

    expect($report->isValid())->toBeTrue()
        ->and($report->counts['banks'])->toBe(63)
        ->and($report->counts['branches'])->toBe(11426)
        ->and($report->unmatchedDistricts)->toBe([]);

    expect(BdBankImport::query()->count())->toBe(1);
    // Only the Controller General of Accounts' ministry units have no district.
    expect(BdBankBranch::query()->whereNull('district_location_id')->count())->toBe(10)
        ->and(BdBankBranch::query()->whereNull('district_location_id')->whereHas('bank', fn ($query) => $query->where('bank_code', '405'))->count())->toBe(10);

    $abBank = BdBank::query()->where('bank_code', '020')->first();
    expect($abBank)->not->toBeNull()
        ->and($abBank->name)->toBe('AB BANK PLC')
        ->and($abBank->isSelectable())->toBeTrue()
        ->and($abBank->source_url)->toBe('https://abbl.com/find-branch-and-atm/');

    $cga = BdBank::query()->where('bank_code', '405')->sole();
    expect($cga->name)->toBe('OFFICE OF THE CONTROLLER GENERAL OF ACCOUNTS')
        ->and($cga->isSelectable())->toBeFalse()
        ->and($cga->payable_reason)->not->toBeNull();

    expect(BdBank::query()->where('payable', true)->where('available_in_selector', true)->count())->toBe(61);

    foreach (['BARISHAL' => 'Barisal', 'CUMILLA' => 'Comilla', 'JHALOKATI' => 'Jhalakathi'] as $sourceDistrict => $bdLocationDistrict) {
        $branch = BdBankBranch::query()->where('district_source_name', $sourceDistrict)->first();

        expect($branch)->not->toBeNull("expected at least one branch with district_source_name={$sourceDistrict}")
            ->and($branch->district)->not->toBeNull()
            ->and($branch->district->name_en)->toBe($bdLocationDistrict);
    }
});

it('does not write anything in dry-run mode', function () {
    bdBankTestDistrict();
    $source = bdBankTestFixture();

    $report = app(ImportBdBanks::class)->handleDecoded('dry-run', $source);

    expect($report->isValid())->toBeTrue()
        ->and($report->counts)->toBe([
            'banks' => 1,
            'branches' => 1,
            'deactivated_banks' => 0,
            'deactivated_branches' => 0,
        ]);

    expect(BdBank::query()->count())->toBe(0)
        ->and(BdBankBranch::query()->count())->toBe(0)
        ->and(BdBankImport::query()->count())->toBe(0);
});

it('resolves a district through the reviewed alias map, never by guessing', function () {
    $barisal = bdBankTestDistrict('Barisal');
    $source = bdBankTestFixture(district: 'BARISHAL');

    $report = app(ImportBdBanks::class)->handleDecoded('dry-run', $source);

    expect($report->isValid())->toBeTrue()
        ->and($report->unmatchedDistricts)->toBe([]);
});

it('reports, but does not reject, a district with no match in either a direct name or the reviewed alias map', function () {
    bdBankTestDistrict('Dhaka');
    $source = bdBankTestFixture(district: 'NOT_A_REAL_DISTRICT');

    $report = app(ImportBdBanks::class)->handleDecoded('dry-run', $source);

    expect($report->isValid())->toBeTrue()
        ->and($report->unmatchedDistricts)->toBe(['NOT_A_REAL_DISTRICT'])
        ->and($report->counts['branches'])->toBe(1);
});

it('rejects a duplicate routing number rather than importing either copy', function () {
    bdBankTestDistrict();
    $source = bdBankTestFixture();
    $source['banks'][0]['branches'][] = $source['banks'][0]['branches'][0];

    $report = app(ImportBdBanks::class)->handleDecoded('validate', $source);

    expect($report->isValid())->toBeFalse()
        ->and(collect($report->problems)->contains(fn (string $p) => str_contains($p, 'duplicate routing number')))->toBeTrue();
});

it('rejects a routing number that is not nine digits', function () {
    bdBankTestDistrict();
    $source = bdBankTestFixture(routingNumber: '12345');

    $report = app(ImportBdBanks::class)->handleDecoded('validate', $source);

    expect($report->isValid())->toBeFalse()
        ->and(collect($report->problems)->contains(fn (string $p) => str_contains($p, 'invalid routing number')))->toBeTrue();
});

it('rejects a branch whose routing number belongs to another bank', function () {
    bdBankTestDistrict();
    $source = bdBankTestFixture(bankCode: '001', routingNumber: '002120100');

    $report = app(ImportBdBanks::class)->handleDecoded('validate', $source);

    expect($report->isValid())->toBeFalse()
        ->and(collect($report->problems)->contains(fn (string $p) => str_contains($p, 'does not start with its own bank code')))->toBeTrue();
});

it('refuses a file that does not hold what its own counts say', function () {
    bdBankTestDistrict();
    $source = bdBankTestFixture();
    $source['counts']['branches'] = 2;

    $report = app(ImportBdBanks::class)->handleDecoded('import', $source);

    expect($report->isValid())->toBeFalse()
        ->and(collect($report->problems)->contains(fn (string $p) => str_contains($p, 'counts.branches')))->toBeTrue();

    expect(BdBank::query()->count())->toBe(0)
        ->and(BdBankImport::query()->count())->toBe(0);
});

it('replaces everything an earlier source said about a branch, keeping only what the file says', function () {
    bdBankTestDistrict();
    $bank = BdBank::query()->create([
        'bank_code' => '001', 'name' => 'OLD NAME LIMITED', 'slug' => 'OLD', 'aliases' => ['OLD ALIAS'],
        'payable' => true, 'available_in_selector' => true, 'branch_count' => 1,
    ]);
    $branch = BdBankBranch::query()->create([
        'bank_id' => $bank->id, 'routing_number' => '001120100', 'name' => 'OLD BRANCH', 'slug' => 'OLD_BRANCH',
        'district_source_name' => 'DHAKA', 'branch_code' => '0099', 'swift_code' => 'OLDBDDH',
        'address' => '1 Old Road', 'telephone' => '0200000', 'email' => 'old@bank.example', 'fax' => '0211111',
        'source' => 'uploaded_file', 'source_status' => 'legacy_unverified',
    ]);

    app(ImportBdBanks::class)->handleDecoded('import', bdBankTestFixture());

    expect($bank->refresh()->name)->toBe('Test Bank 001')
        ->and($bank->aliases)->toBe([])
        ->and($bank->source_kind)->toBe('first_party')
        ->and($bank->source_checked_on?->toDateString())->toBe('2026-01-01');

    $branch->refresh();
    expect($branch->name)->toBe('HEAD OFFICE')
        ->and($branch->is_active)->toBeTrue()
        ->and($branch->district_location_id)->not->toBeNull()
        ->and([$branch->branch_code, $branch->swift_code, $branch->address, $branch->telephone, $branch->email, $branch->fax])
        ->each->toBeNull();
});

it('keeps a bank that takes no payments out of the bank list', function () {
    bdBankTestDistrict();
    $source = bdBankTestFixture();
    $source['counts']['payable_banks'] = 0;
    $source['banks'][0]['payable'] = false;
    $source['banks'][0]['payable_reason'] = 'A central bank; nobody holds an account there.';

    app(ImportBdBanks::class)->handleDecoded('import', $source);

    $bank = BdBank::query()->sole();
    expect($bank->isSelectable())->toBeFalse()
        ->and($bank->payable_reason)->toBe('A central bank; nobody holds an account there.');
});

it('deactivates a bank and branch missing from a later import instead of deleting them', function () {
    bdBankTestDistrict();
    $source = bdBankTestFixture(bankCode: '001', routingNumber: '001120100');
    app(ImportBdBanks::class)->handleDecoded('import', $source);

    $firstBank = BdBank::query()->where('bank_code', '001')->sole();
    $firstBranch = BdBankBranch::query()->where('routing_number', '001120100')->sole();

    $source2 = bdBankTestFixture(bankCode: '002', routingNumber: '002120100');
    $report = app(ImportBdBanks::class)->handleDecoded('import', $source2);

    expect($report->counts['deactivated_banks'])->toBe(1)
        ->and($report->counts['deactivated_branches'])->toBe(1);

    expect($firstBank->refresh()->is_active)->toBeFalse()
        ->and($firstBranch->refresh()->is_active)->toBeFalse();

    // Never deleted -- the row is still there, just inactive.
    expect(BdBank::query()->count())->toBe(2)
        ->and(BdBankBranch::query()->count())->toBe(2);
});

it('is idempotent: importing the same batch twice writes the same rows, not duplicates', function () {
    bdBankTestDistrict();
    $source = bdBankTestFixture();

    app(ImportBdBanks::class)->handleDecoded('import', $source);
    $report = app(ImportBdBanks::class)->handleDecoded('import', $source);

    expect($report->counts['deactivated_banks'])->toBe(0)
        ->and($report->counts['deactivated_branches'])->toBe(0);

    expect(BdBank::query()->count())->toBe(1)
        ->and(BdBankBranch::query()->count())->toBe(1);
});

it('writes every row inside its one transaction, with no savepoint per row', function () {
    bdBankTestDistrict();
    $source = bdBankTestFixture();
    $transactionsBegun = 0;
    Event::listen(TransactionBeginning::class, function () use (&$transactionsBegun): void {
        $transactionsBegun++;
    });

    app(ImportBdBanks::class)->handleDecoded('import', $source);

    // A savepoint per new row holds a Postgres lock until the outer commit;
    // the bundled 11,426 branches ran the server out of shared memory.
    expect($transactionsBegun)->toBe(1)
        ->and(BdBank::query()->count())->toBe(1)
        ->and(BdBankBranch::query()->count())->toBe(1);
});

it('never deletes a branch row at the database level either', function () {
    bdBankTestDistrict();
    $source = bdBankTestFixture();
    app(ImportBdBanks::class)->handleDecoded('import', $source);

    $branch = BdBankBranch::query()->sole();

    expect(fn () => $branch->delete())->toThrow(QueryException::class);
});

it('never deletes a bank row at the database level either', function () {
    bdBankTestDistrict();
    $source = bdBankTestFixture();
    app(ImportBdBanks::class)->handleDecoded('import', $source);

    $bank = BdBank::query()->sole();

    expect(fn () => $bank->delete())->toThrow(QueryException::class);
});
