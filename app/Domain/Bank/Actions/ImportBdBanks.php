<?php

namespace App\Domain\Bank\Actions;

use App\Domain\Bank\Data\BdBankImportReport;
use App\Domain\Bank\DistrictAliases;
use App\Domain\Bank\Models\BdBank;
use App\Domain\Bank\Models\BdBankBranch;
use App\Domain\Bank\Models\BdBankImport;
use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Models\BdLocation;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * Validate, dry-run or apply an import of the bundled Bangladesh bank and
 * branch directory, `database/data/bangladesh-bank/bdbanks.json` (see
 * NOTICE.md there).
 *
 * The file is the whole directory: every bank, with its branches nested
 * under it. Its own `counts` must agree with what it holds, or nothing is
 * written. Every value a bank or branch had from an earlier source is
 * replaced by what this file says — a field the file does not carry (a
 * branch's address, telephone, SWIFT code and so on) is cleared, never kept.
 * A bank or branch missing from the file is deactivated, never deleted:
 * saved payout methods still point at it.
 *
 * `validate` only inspects the file. `dry-run` runs the exact same upsert
 * inside a transaction that is always rolled back. `import` commits it and
 * appends one row to `bd_bank_imports`.
 */
class ImportBdBanks
{
    public const SOURCE_FILE = 'bdbanks.json';

    public function __construct(protected DatabaseManager $database) {}

    /**
     * @param  'validate'|'dry-run'|'import'  $mode
     */
    public function handle(string $mode): BdBankImportReport
    {
        $path = $this->dataPath();

        if (! is_file($path)) {
            throw new RuntimeException("Bundled bank data file missing: {$path}");
        }

        $contents = (string) file_get_contents($path);
        $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new RuntimeException("Bundled bank data file is not a JSON object: {$path}");
        }

        return $this->handleDecoded($mode, $decoded, hash('sha256', $contents));
    }

    /**
     * The same logic {@see handle()} uses, taking an already-decoded file
     * instead of reading the bundled one — what a test exercises to prove
     * duplicate, orphan and alias-resolution behaviour without needing every
     * real row to do it.
     *
     * @param  'validate'|'dry-run'|'import'  $mode
     * @param  array<string, mixed>  $source
     */
    public function handleDecoded(string $mode, array $source, ?string $checksum = null): BdBankImportReport
    {
        $problems = [];

        $districtsByNormalizedName = $this->districtLookup();
        [$banks, $branches, $unmatchedDistricts] = $this->parse($source, $districtsByNormalizedName, $problems);
        $this->checkCounts($source, $banks, $branches, $problems);

        if ($problems !== [] || $mode === 'validate') {
            return new BdBankImportReport($mode, $problems, [], array_values($unmatchedDistricts));
        }

        if ($mode === 'dry-run') {
            $counts = $this->dryRun($banks, $branches);

            return new BdBankImportReport($mode, [], $counts, array_values($unmatchedDistricts));
        }

        $counts = $this->database->transaction(function () use ($banks, $branches, $source, $checksum, $unmatchedDistricts) {
            $counts = $this->upsert($banks, $branches);

            BdBankImport::create([
                'checksum_source' => $checksum ?? hash('sha256', (string) json_encode($source)),
                'source_generated_utc' => (string) ($source['generated'] ?? ''),
                'coverage' => self::SOURCE_FILE,
                'mode' => 'import',
                'banks_count' => $counts['banks'],
                'branches_count' => $counts['branches'],
                'deactivated_banks_count' => $counts['deactivated_banks'],
                'deactivated_branches_count' => $counts['deactivated_branches'],
                'unmatched_district_count' => count($unmatchedDistricts),
                'excluded_by_source_count' => 0,
                'imported_at' => now(),
            ]);

            return $counts;
        });

        return new BdBankImportReport($mode, [], $counts, array_values($unmatchedDistricts));
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, int>  $districtsByNormalizedName
     * @param  list<string>  $problems
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: array<string, string>}
     */
    private function parse(array $source, array $districtsByNormalizedName, array &$problems): array
    {
        $knownDistricts = array_fill_keys(array_map('strval', $source['districts'] ?? []), true);
        $banks = [];
        $branches = [];
        $seenCodes = [];
        $seenRouting = [];
        $unmatchedDistricts = [];

        foreach (($source['banks'] ?? []) as $raw) {
            $code = (string) ($raw['code'] ?? '');

            if (! preg_match('/^\d{3}$/', $code)) {
                $problems[] = "bank has an invalid code: '{$code}'";

                continue;
            }

            if (isset($seenCodes[$code])) {
                $problems[] = "duplicate bank code={$code}";

                continue;
            }

            $seenCodes[$code] = true;
            $name = $this->cleanName($raw['name'] ?? '');

            if ($name === '') {
                $problems[] = "bank code={$code} has no name";

                continue;
            }

            if (! is_bool($raw['payable'] ?? null)) {
                $problems[] = "bank code={$code} does not say whether it is payable";

                continue;
            }

            $bankBranches = [];

            foreach (($raw['branches'] ?? []) as $rawBranch) {
                $routing = (string) ($rawBranch['routing'] ?? '');

                if (! preg_match('/^\d{9}$/', $routing)) {
                    $problems[] = "invalid routing number '{$routing}' (bank code={$code})";

                    continue;
                }

                if (isset($seenRouting[$routing])) {
                    $problems[] = "duplicate routing number={$routing}";

                    continue;
                }

                $seenRouting[$routing] = true;

                if (substr($routing, 0, 3) !== $code) {
                    $problems[] = "routing number={$routing} does not start with its own bank code={$code}";

                    continue;
                }

                $branchName = $this->cleanName($rawBranch['name'] ?? '');

                if ($branchName === '') {
                    $problems[] = "routing number={$routing} has no branch name";

                    continue;
                }

                $districtRaw = trim((string) ($rawBranch['district'] ?? ''));
                $districtLocationId = null;

                if ($districtRaw !== '') {
                    if (! isset($knownDistricts[$districtRaw])) {
                        $problems[] = "routing number={$routing} names district '{$districtRaw}', which is not in the file's district list";

                        continue;
                    }

                    $districtLocationId = $districtsByNormalizedName[DistrictAliases::resolve($districtRaw)] ?? null;

                    if ($districtLocationId === null) {
                        $unmatchedDistricts[$districtRaw] = $districtRaw;
                    }
                }

                $bankBranches[] = [
                    'bank_code' => $code,
                    'routing_number' => $routing,
                    'name' => $branchName,
                    'slug' => $this->slug($branchName, $routing),
                    'district_source_name' => $districtRaw,
                    'district_location_id' => $districtLocationId,
                    'source' => (string) ($raw['source']['kind'] ?? 'bdbanks'),
                ];
            }

            $branches = [...$branches, ...$bankBranches];
            $payable = $raw['payable'];

            $banks[] = [
                'bank_code' => $code,
                'name' => $name,
                'slug' => $this->slug($name, $code),
                'payable' => $payable,
                'payable_reason' => $this->nullableString($raw['payable_reason'] ?? null),
                'available_in_selector' => $payable && $bankBranches !== [],
                'branch_count' => count($bankBranches),
                'source_url' => $this->nullableString($raw['source']['url'] ?? null),
                'source_kind' => $this->nullableString($raw['source']['kind'] ?? null),
                'source_checked_on' => $this->nullableString($raw['source']['checked'] ?? null),
            ];
        }

        return [$banks, $branches, $unmatchedDistricts];
    }

    /**
     * The file states its own totals; a file that does not hold what it says
     * it holds is refused rather than half-imported.
     *
     * @param  array<string, mixed>  $source
     * @param  list<array<string, mixed>>  $banks
     * @param  list<array<string, mixed>>  $branches
     * @param  list<string>  $problems
     */
    private function checkCounts(array $source, array $banks, array $branches, array &$problems): void
    {
        $stated = $source['counts'] ?? null;

        if (! is_array($stated)) {
            $problems[] = 'the file has no counts to check it against';

            return;
        }

        $actual = [
            'banks' => count($banks),
            'payable_banks' => count(array_filter($banks, static fn (array $bank): bool => $bank['payable'] === true)),
            'branches' => count($branches),
            'districts' => count($source['districts'] ?? []),
        ];

        foreach ($actual as $key => $count) {
            if ((int) ($stated[$key] ?? -1) !== $count) {
                $problems[] = "counts.{$key} says ".($stated[$key] ?? 'nothing')." but the file holds {$count}";
            }
        }
    }

    /**
     * `bd_locations` district names, normalized, mapped to their id — the
     * table a branch's district text is matched against.
     *
     * @return array<string, int>
     */
    private function districtLookup(): array
    {
        return BdLocation::query()
            ->ofType(BdLocationType::District)
            ->where('is_active', true)
            ->pluck('id', 'name_en')
            ->mapWithKeys(fn (int $id, string $name): array => [DistrictAliases::normalize($name) => $id])
            ->all();
    }

    /**
     * Trimmed, with runs of spaces collapsed (the file has the odd double
     * space, e.g. "GENERAL  OF ACCOUNTS").
     */
    private function cleanName(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) $value));
    }

    private function slug(string $name, string $fallback): string
    {
        $slug = trim((string) preg_replace('/[^A-Z0-9]+/', '_', strtoupper($name)), '_');

        return $slug === '' ? $fallback : $slug;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * @param  list<array<string, mixed>>  $banks
     * @param  list<array<string, mixed>>  $branches
     * @return array<string, int>
     */
    private function dryRun(array $banks, array $branches): array
    {
        $counts = null;

        try {
            $this->database->transaction(function () use ($banks, $branches, &$counts): void {
                $counts = $this->upsert($banks, $branches);

                throw new BdBankDryRunRollback;
            });
        } catch (BdBankDryRunRollback) {
            // Expected — the transaction above never commits.
        }

        return $counts ?? [];
    }

    /**
     * Writes each row with `firstOrNew()` + `save()`, never `updateOrCreate()`:
     * inside a transaction that wraps every new row in its own savepoint, and
     * Postgres keeps each savepoint's lock until the outer commit — 11,426
     * branches overran its lock table ("out of shared memory").
     *
     * @param  list<array<string, mixed>>  $banks
     * @param  list<array<string, mixed>>  $branches
     * @return array<string, int>
     */
    private function upsert(array $banks, array $branches): array
    {
        $bankIdsByCode = [];
        $seenBankIds = [];

        foreach ($banks as $bank) {
            $model = BdBank::query()->firstOrNew(['bank_code' => $bank['bank_code']]);
            $model->fill([
                'name' => $bank['name'],
                'slug' => $bank['slug'],
                'aliases' => [],
                'payable' => $bank['payable'],
                'payable_reason' => $bank['payable_reason'],
                'available_in_selector' => $bank['available_in_selector'],
                'branch_count' => $bank['branch_count'],
                'source_url' => $bank['source_url'],
                'source_kind' => $bank['source_kind'],
                'source_checked_on' => $bank['source_checked_on'],
                'is_active' => true,
            ])->save();

            $bankIdsByCode[$bank['bank_code']] = $model->id;
            $seenBankIds[] = $model->id;
        }

        $seenBranchIds = [];

        foreach ($branches as $branch) {
            $model = BdBankBranch::query()->firstOrNew(['routing_number' => $branch['routing_number']]);
            $model->fill([
                'bank_id' => $bankIdsByCode[$branch['bank_code']],
                'name' => $branch['name'],
                'slug' => $branch['slug'],
                'district_location_id' => $branch['district_location_id'],
                'district_source_name' => $branch['district_source_name'],
                'branch_code' => null,
                'original_branch_code' => null,
                'swift_code' => null,
                'address' => null,
                'telephone' => null,
                'email' => null,
                'fax' => null,
                'source' => $branch['source'],
                'source_status' => 'checked',
                'is_active' => true,
            ])->save();

            $seenBranchIds[] = $model->id;
        }

        $deactivatedBanks = $seenBankIds === [] ? 0 : BdBank::query()
            ->whereNotIn('id', $seenBankIds)
            ->where('is_active', true)
            ->update(['is_active' => false, 'available_in_selector' => false]);

        $deactivatedBranches = $seenBranchIds === [] ? 0 : BdBankBranch::query()
            ->whereNotIn('id', $seenBranchIds)
            ->where('is_active', true)
            ->update(['is_active' => false]);

        return [
            'banks' => count($banks),
            'branches' => count($branches),
            'deactivated_banks' => $deactivatedBanks,
            'deactivated_branches' => $deactivatedBranches,
        ];
    }

    private function dataPath(): string
    {
        return database_path('data/bangladesh-bank/'.self::SOURCE_FILE);
    }
}

/**
 * Thrown only to force {@see ImportBdBanks}'s dry-run transaction to roll
 * back after its callback has already computed the counts it needs to
 * report.
 */
final class BdBankDryRunRollback extends RuntimeException {}
