<?php

namespace App\Domain\Backup;

use Carbon\CarbonImmutable;

/**
 * What a copy is called in the bucket. Its name carries the moment it was made,
 * so what is there can be told apart, and deleted when its time is up, from the
 * bucket alone: also after Banij itself was restored from an older copy.
 */
class BackupKey
{
    public const FOLDER = 'database/';

    public static function at(CarbonImmutable $moment): string
    {
        $moment = $moment->utc();

        return self::FOLDER.$moment->format('Y/m').'/banij-'.$moment->format('Y-m-d-His').'Z.dump.enc';
    }

    /** Null for anything Banij did not put there, which is then never touched. */
    public static function madeAt(string $key): ?CarbonImmutable
    {
        if (preg_match('#^database/\d{4}/\d{2}/banij-(\d{4}-\d{2}-\d{2}-\d{6})Z\.dump\.enc$#D', $key, $match) !== 1) {
            return null;
        }

        return CarbonImmutable::createFromFormat('Y-m-d-His', $match[1], 'UTC') ?: null;
    }
}
