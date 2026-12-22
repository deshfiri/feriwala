<?php

namespace App\Domain\Account\BusinessIds;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Support\References\BusinessId;
use App\Support\References\PartnerNumber;
use App\Support\References\VendorNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Replaces every partner's and vendor's ID with a business ID (D101).
 *
 * Each kind is numbered on its own, oldest registration first, from 000001; the
 * MMYY is the month the account registered, never the day of the replacement.
 * Closed accounts are numbered too, so no serial is ever given twice. An ID
 * replaced is kept in the private history, and still finds its account.
 *
 * Only the ID changes: no account is created or deleted, and nothing that points
 * at an account changes, because everything points at its database key. All of
 * it happens in one transaction, with registration held off while it runs, and
 * is checked before it is kept: money, records and every link to an account the
 * same as before, every ID in the new form and none twice. Anything wrong and
 * nothing is kept. Run again, it gives an ID only to an account still without
 * one, after the last serial; an ID already given is never given again.
 */
class ReplaceBusinessIds
{
    /** @var array<string, array{table: string, column: string}> */
    public const ACCOUNTS = [
        BusinessId::PARTNER => ['table' => 'business_accounts', 'column' => 'partner_number'],
        BusinessId::VENDOR => ['table' => 'suppliers', 'column' => 'reference'],
    ];

    /** Money that must come out the same to the poisha: table => columns. */
    private const MONEY = [
        'wallets' => ['total', 'reserved', 'pending', 'hold', 'platform_credit', 'cod_receivable'],
        'supplier_wallets' => ['total', 'platform_credit', 'reserved'],
        'wallet_transactions' => ['amount'],
        'supplier_withdrawals' => ['amount'],
        'withdrawals' => ['amount'],
        'orders' => ['grand_total'],
    ];

    public function __construct(protected RecordAuditLog $audit) {}

    /**
     * What a replacement would do now, and anything that stops it.
     *
     * @return array{kinds: array<string, array<string, mixed>>, problems: list<string>}
     */
    public function plan(): array
    {
        $kinds = [];
        $problems = [];

        foreach (self::ACCOUNTS as $kind => ['table' => $table, 'column' => $column]) {
            $rows = DB::table($table)
                ->orderByRaw('created_at ASC NULLS LAST')
                ->orderBy('id')
                ->get(['id', 'public_id', $column.' as current', 'created_at']);

            $given = $rows->map(fn (object $row) => BusinessId::serial($kind, $row->current))->filter();
            $next = max((int) DB::table('business_id_sequences')->where('kind', $kind)->value('last_serial'), (int) $given->max());
            $taken = $rows->pluck('current')->filter()->flip()->all();

            $counts = ['total' => $rows->count(), 'already' => $given->count(), 'old' => 0, 'empty' => 0, 'other' => 0];
            $assignments = [];

            foreach ($rows as $row) {
                $current = $row->current === null || $row->current === '' ? null : (string) $row->current;

                if (BusinessId::matches($kind, $current)) {
                    continue;
                }

                match (true) {
                    $current === null => $counts['empty']++,
                    $kind === BusinessId::PARTNER ? PartnerNumber::matches($current) : VendorNumber::matches($current) => $counts['old']++,
                    default => $counts['other']++,
                };

                if ($row->created_at === null) {
                    $problems[] = sprintf('%s %s has no registration date: give it one, then run this again.', $kind, $row->public_id);

                    continue;
                }

                $registered = CarbonImmutable::parse((string) $row->created_at, (string) config('app.timezone'));
                $new = BusinessId::make($kind, $registered, ++$next);

                if (isset($taken[$new])) {
                    $problems[] = sprintf('%s ID %s is already taken.', $kind, $new);
                }

                $assignments[] = ['id' => (int) $row->id, 'public_id' => (string) $row->public_id, 'old' => $current, 'new' => $new, 'registered' => $registered->toDateString()];
            }

            $duplicates = $rows->pluck('current')->filter()->countBy()->filter(fn (int $times) => $times > 1)->count();

            if ($duplicates > 0) {
                $problems[] = sprintf('%d %s ID(s) are held by more than one account.', $duplicates, $kind);
            }

            $kinds[$kind] = $counts + [
                'to_replace' => count($assignments),
                'next_serial' => $next + 1,
                'assignments' => $assignments,
            ];
        }

        return ['kinds' => $kinds, 'problems' => $problems];
    }

    /**
     * Replace them, checked before anything is kept.
     *
     * @return array{kinds: array<string, array<string, mixed>>, problems: list<string>, check: array{kinds: array<string, array<string, int>>, problems: list<string>, websites: int, store_connections: int}}
     *
     * @throws RuntimeException when something stops it; then nothing was changed
     */
    public function apply(): array
    {
        return DB::transaction(function (): array {
            // Nobody registers, and no ID changes, while this runs; reading goes on.
            DB::statement('LOCK TABLE business_accounts, suppliers IN SHARE ROW EXCLUSIVE MODE');

            $before = $this->fingerprint();
            $plan = $this->plan();

            if ($plan['problems'] !== []) {
                throw new RuntimeException('Nothing was changed: '.implode(' ', $plan['problems']));
            }

            // A vendor's ID is locked against change; unlocked for exactly this, in this transaction.
            DB::statement('ALTER TABLE suppliers DISABLE TRIGGER suppliers_locked_columns');

            try {
                foreach ($plan['kinds'] as $kind => $planned) {
                    ['table' => $table, 'column' => $column] = self::ACCOUNTS[$kind];
                    $now = now();

                    foreach (array_chunk($planned['assignments'], 200) as $chunk) {
                        foreach ($chunk as $assignment) {
                            DB::table($table)->where('id', $assignment['id'])->update([$column => $assignment['new']]);
                        }

                        DB::table('business_id_history')->insert(array_map(fn (array $assignment) => [
                            'kind' => $kind,
                            'owner_id' => $assignment['id'],
                            'old_id' => $assignment['old'],
                            'new_id' => $assignment['new'],
                            'replaced_at' => $now,
                        ], $chunk));
                    }

                    DB::statement(
                        'INSERT INTO business_id_sequences (kind, last_serial, created_at, updated_at) VALUES (?, ?, now(), now())
                         ON CONFLICT (kind) DO UPDATE SET last_serial = GREATEST(business_id_sequences.last_serial, EXCLUDED.last_serial), updated_at = now()',
                        [$kind, $planned['next_serial'] - 1],
                    );
                }
            } finally {
                DB::statement('ALTER TABLE suppliers ENABLE TRIGGER suppliers_locked_columns');
            }

            if ($this->fingerprint() !== $before) {
                throw new RuntimeException('Nothing was changed: something besides the IDs would have changed.');
            }

            $check = $this->check();

            if ($check['problems'] !== []) {
                throw new RuntimeException('Nothing was changed: '.implode(' ', $check['problems']));
            }

            $this->audit->handle(new AuditEntry(
                action: 'account.business_ids_replaced',
                actorType: 'system',
                after: array_map(fn (array $planned) => [
                    'replaced' => $planned['to_replace'],
                    'from_old_format' => $planned['old'],
                    'next_serial' => $planned['next_serial'],
                ], $plan['kinds']),
                reason: 'Business IDs BNJ-P / BNJ-V replace the earlier partner and vendor IDs (D101, Project Owner 2026-12-22).',
                module: 'account',
                isSensitive: true,
            ));

            return $plan + ['check' => $check];
        });
    }

    /**
     * How things stand: every ID in the new form and none twice, the counters
     * past every serial given, and every website still with its account.
     *
     * @return array{kinds: array<string, array<string, int>>, problems: list<string>, websites: int, store_connections: int}
     */
    public function check(): array
    {
        $kinds = [];
        $problems = [];

        foreach (self::ACCOUNTS as $kind => ['table' => $table, 'column' => $column]) {
            $values = DB::table($table)->pluck($column);
            $wrong = $values->reject(fn (?string $value) => BusinessId::matches($kind, $value))->count();
            $twice = $values->filter()->countBy()->filter(fn (int $times) => $times > 1)->count();
            $highest = (int) $values->map(fn (?string $value) => BusinessId::serial($kind, $value))->max();
            $counter = DB::table('business_id_sequences')->where('kind', $kind)->value('last_serial');

            $wrong > 0 && $problems[] = sprintf('%d %s account(s) are not on a business ID.', $wrong, $kind);
            $twice > 0 && $problems[] = sprintf('%d %s business ID(s) are held twice.', $twice, $kind);
            ($counter === null || (int) $counter < $highest) && $problems[] = sprintf('The %s counter is behind serial %d.', $kind, $highest);

            $kinds[$kind] = [
                'accounts' => $values->count(),
                'on_business_id' => $values->count() - $wrong,
                'old_ids_kept' => DB::table('business_id_history')->where('kind', $kind)->whereNotNull('old_id')->count(),
                'next_serial' => (int) $counter + 1,
            ];
        }

        $orphans = DB::table('websites')->whereNotExists(fn ($account) => $account->selectRaw('1')->from('business_accounts')->whereColumn('business_accounts.id', 'websites.business_account_id'))->count();
        $orphans > 0 && $problems[] = sprintf('%d website(s) have lost their account.', $orphans);

        return ['kinds' => $kinds, 'problems' => $problems, 'websites' => DB::table('websites')->count(), 'store_connections' => DB::table('website_credentials')->count()];
    }

    /**
     * Everything that must not change, as one comparable value: every account,
     * every row pointing at one (per account), and the money.
     *
     * @return array<string, string>
     */
    public function fingerprint(): array
    {
        $print = [];

        foreach (self::ACCOUNTS as ['table' => $table]) {
            $print[$table] = (string) DB::selectOne(sprintf("SELECT count(*) || ':' || coalesce(md5(string_agg(id::text, ',' ORDER BY id)), '') AS print FROM %s", $table))->print;
        }

        $links = DB::select(<<<'SQL'
            SELECT table_name, column_name FROM information_schema.columns
            WHERE table_schema = current_schema() AND column_name IN ('business_account_id', 'supplier_id')
              AND table_name NOT IN ('audit_logs', 'business_id_history')
              AND table_name IN (SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE')
            ORDER BY table_name, column_name
        SQL);

        foreach ($links as $link) {
            $print[$link->table_name.'.'.$link->column_name] = (string) DB::selectOne(sprintf(
                'SELECT coalesce(md5(string_agg(owner::text || \'=\' || rows::text, \',\' ORDER BY owner)), \'\') AS print FROM (SELECT %2$s AS owner, count(*) AS rows FROM %1$s GROUP BY %2$s) counted',
                '"'.$link->table_name.'"',
                '"'.$link->column_name.'"',
            ))->print;
        }

        foreach (self::MONEY as $table => $columns) {
            $present = array_values(array_filter($columns, fn (string $column) => DB::getSchemaBuilder()->hasColumn($table, $column)));

            if ($present === []) {
                continue;
            }

            $print['money.'.$table] = (string) DB::selectOne(sprintf(
                'SELECT count(*) || \':\' || %s AS print FROM %s',
                implode(" || ':' || ", array_map(fn (string $column) => sprintf('coalesce(sum("%s"), 0)::text', $column), $present)),
                '"'.$table.'"',
            ))->print;
        }

        return $print;
    }
}
