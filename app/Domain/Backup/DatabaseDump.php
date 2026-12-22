<?php

namespace App\Domain\Backup;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Makes the locked copy of the database, and reads it back (D97).
 *
 * `pg_dump` is piped straight into `openssl`, so the database is never on disk
 * unlocked, and the site keeps running: a dump holds nothing up. The file opens
 * anywhere with the two everyday tools, Banij not needed:
 *
 *     openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -in FILE | pg_restore ...
 *
 * scripts/restore-database-backup.sh does that. Passwords travel in the
 * environment, never on a command line, where other users of the server could
 * read them.
 */
class DatabaseDump
{
    /** Must match scripts/restore-database-backup.sh, or older copies stop opening. */
    protected const CIPHER = '-aes-256-cbc -pbkdf2 -iter 600000 -pass env:BACKUP_PASSWORD';

    /**
     * @throws RuntimeException
     */
    public function into(string $path, string $password): void
    {
        $this->run(
            'umask 077; pg_dump --format=custom --no-password | openssl enc -salt '.self::CIPHER.' -out "$BACKUP_FILE"',
            $path,
            $password,
            $this->connection(),
        );
    }

    /**
     * Opens the copy with the password and reads it to its last byte, which is
     * what a restore does. A copy cut short, or locked with another password,
     * is found out now rather than on the day it is needed.
     *
     * @throws RuntimeException
     */
    public function check(string $path, string $password): void
    {
        $this->run('openssl enc -d '.self::CIPHER.' -in "$BACKUP_FILE" | pg_restore --file=/dev/null', $path, $password);
    }

    /**
     * Puts a copy into an empty database, as scripts/restore-database-backup.sh
     * does after a crash.
     *
     * @throws RuntimeException
     */
    public function restoreInto(string $path, string $password, string $database): void
    {
        $this->run(
            'openssl enc -d '.self::CIPHER.' -in "$BACKUP_FILE" | pg_restore --no-owner --no-privileges --exit-on-error --single-transaction --dbname="$PGDATABASE"',
            $path,
            $password,
            [...$this->connection(), 'PGDATABASE' => $database],
        );
    }

    /**
     * The live database's server and user, for PostgreSQL's own tools.
     *
     * @return array<string, string>
     */
    protected function connection(): array
    {
        $database = DB::connection()->getConfig();

        return [
            'PGHOST' => (string) ($database['host'] ?? '127.0.0.1'),
            'PGPORT' => (string) ($database['port'] ?? '5432'),
            'PGDATABASE' => (string) ($database['database'] ?? ''),
            'PGUSER' => (string) ($database['username'] ?? ''),
            'PGPASSWORD' => (string) ($database['password'] ?? ''),
            'PGSSLMODE' => (string) ($database['sslmode'] ?? 'prefer'),
        ];
    }

    /**
     * @param  array<string, string>  $environment
     */
    protected function run(string $command, string $path, string $password, array $environment = []): ProcessResult
    {
        $result = Process::timeout((int) config('backup.timeout_seconds'))
            ->env([...$environment, 'BACKUP_FILE' => $path, 'BACKUP_PASSWORD' => $password])
            // Without pipefail a dump that broke off half way would pass as a short one.
            ->run(['bash', '-c', 'set -o pipefail; '.$command]);

        if ($result->failed()) {
            throw new RuntimeException(trim($result->errorOutput()) ?: 'The database could not be copied.');
        }

        return $result;
    }
}
