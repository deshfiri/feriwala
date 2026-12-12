<?php

namespace App\Domain\Address\Actions;

use App\Domain\Address\Models\SharedAddress;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;

/**
 * Deletes an address from the account's address book.
 *
 * An address nothing points at is removed outright. One that a record still
 * points at — a damage pickup keeps the address it was sent to — is archived
 * instead, so that record keeps its address; either way it leaves the
 * book.
 */
class DeleteSharedAddress
{
    /**
     * Postgres's words for "another row still points here": a foreign key
     * refusing the delete (23503), or one declared RESTRICT (23001), as the
     * damage pickups' is.
     */
    protected const STILL_REFERENCED = ['23503', '23001'];

    public function __construct(
        protected DatabaseManager $database,
        protected ArchiveSharedAddress $archive,
    ) {}

    /**
     * @return bool Whether the row was removed (true) or archived (false).
     */
    public function handle(SharedAddress $address): bool
    {
        return $this->database->transaction(function () use ($address): bool {
            $locked = SharedAddress::query()->whereKey($address->id)->lockForUpdate()->firstOrFail();

            try {
                // A savepoint of its own, so a refused delete leaves the
                // outer transaction usable for the archive below.
                $this->database->transaction(fn () => $locked->delete());

                return true;
            } catch (QueryException $exception) {
                if (! in_array((string) $exception->getCode(), self::STILL_REFERENCED, true)) {
                    throw $exception;
                }

                $this->archive->handle($locked);

                return false;
            }
        });
    }
}
