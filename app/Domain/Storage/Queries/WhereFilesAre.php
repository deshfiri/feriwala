<?php

namespace App\Domain\Storage\Queries;

use App\Domain\Storage\Actions\ClearServerCopies;
use App\Domain\Storage\MigrationSources;
use App\Domain\Storage\Models\StoredFile;

/**
 * Where uploaded files are today, counted from their own records: on Cloudflare
 * R2, or still on this server. Shown under Settings → Storage, so nobody has to
 * take it on trust that a ticket's photos are not kept here (2026-12-17).
 *
 * A private file's address is always Banij's own (`…/attachments/…`), wherever it
 * is kept: Banij checks who asks, then passes it on from R2.
 */
class WhereFilesAre
{
    /** Kinds of private and public files named after the folder they are kept in. */
    private const SUPPORT = 'support-attachments';

    public function __construct(protected ClearServerCopies $copies) {}

    /**
     * @return array{kinds: list<array{kind: string, on_r2: int, on_server: int}>, on_r2: int, on_server: int, copies: array{left: int, checked_at: string}|null, leaves_itself: bool}
     */
    public function handle(): array
    {
        $kinds = [];

        foreach (MigrationSources::all() as $source) {
            $model = $source->modelClass;

            if ($model === StoredFile::class) {
                continue;
            }

            $kinds[] = $this->kind($source->key, $model::query()->where($source->diskColumn, 'r2')->count(), $model::query()->where($source->diskColumn, '<>', 'r2')->count());
        }

        $files = StoredFile::query()
            ->selectRaw('purpose = ? AS support, disk = ? AS r2, COUNT(*) AS files', [self::SUPPORT, 'r2'])
            ->groupByRaw('1, 2')
            ->toBase()
            ->get();
        $count = fn (bool $support, bool $r2): int => (int) $files->where('support', $support)->where('r2', $r2)->sum('files');

        $kinds[] = $this->kind('support_files', $count(true, true), $count(true, false));
        $kinds[] = $this->kind('other_files', $count(false, true), $count(false, false));

        $last = $this->copies->last();

        return [
            'kinds' => $kinds,
            'on_r2' => array_sum(array_column($kinds, 'on_r2')),
            'on_server' => array_sum(array_column($kinds, 'on_server')),
            'copies' => $last === null ? null : [
                'left' => array_sum(array_diff_key($last['counts'], ['removed' => 0])),
                'checked_at' => $last['at'],
            ],
            'leaves_itself' => $this->copies->applies(),
        ];
    }

    /** @return array{kind: string, on_r2: int, on_server: int} */
    protected function kind(string $kind, int $onR2, int $onServer): array
    {
        return ['kind' => $kind, 'on_r2' => $onR2, 'on_server' => $onServer];
    }
}
