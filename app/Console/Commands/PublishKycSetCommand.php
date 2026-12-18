<?php

namespace App\Console\Commands;

use App\Domain\Kyc\Actions\BuildBatchDefinition;
use App\Domain\Kyc\Actions\PublishKycBatchVersion;
use App\Domain\Kyc\Exceptions\InvalidKycBatch;
use App\Domain\Kyc\Models\KycBatch;
use Illuminate\Console\Command;

/**
 * `php artisan kyc:publish-set {set?}` — what is waiting to be published in a
 * requirement set, and publishing it, for when nobody can press Publish in
 * Verification requirements (Project Owner, 2026-12-18: "publish the vendor
 * set too").
 *
 * With no set: every set with unpublished changes. With a set (its name or its
 * key): each change waiting in it, line by line, against its newest version.
 * `--apply` publishes it through {@see PublishKycBatchVersion}, which refuses a
 * set an applicant could never complete and returns the newest version when
 * nothing changed, so a repeat changes nothing.
 */
class PublishKycSetCommand extends Command
{
    protected $signature = 'kyc:publish-set {set? : The requirement set\'s name or key} {--apply : Publish it}';

    protected $description = 'List what is waiting to be published in a requirement set, and publish it';

    public function handle(BuildBatchDefinition $definitions, PublishKycBatchVersion $publisher): int
    {
        $wanted = $this->argument('set');

        if (! is_string($wanted) || trim($wanted) === '') {
            $waiting = KycBatch::query()->orderBy('name')->get()
                ->filter(fn (KycBatch $batch) => $publisher->hasUnpublishedChanges($batch));

            if ($waiting->isEmpty()) {
                $this->components->info('Every requirement set is published as it stands.');

                return self::SUCCESS;
            }

            $this->table(['Requirement set', 'Key', 'Published version'], $waiting->map(fn (KycBatch $batch) => [
                $batch->name, $batch->key, $batch->published_version ?: 'never published',
            ])->values()->all());

            return self::SUCCESS;
        }

        $batch = KycBatch::query()->where('key', trim($wanted))->first()
            ?? KycBatch::query()->where('name', trim($wanted))->first();

        if (! $batch instanceof KycBatch) {
            $this->components->error('No requirement set has that name or key.');

            return self::FAILURE;
        }

        $current = $definitions->handle($batch);
        $latest = $batch->latestVersion();
        $changes = $latest === null ? ['Never published: everything in it is new.'] : self::changes($latest->definition, $current);

        if ($changes === []) {
            $this->components->info($batch->name.' is published as it stands (version '.$batch->published_version.'). Nothing to do.');

            return self::SUCCESS;
        }

        $this->line($batch->name.' — waiting to be published, against version '.($batch->published_version ?: '—').':');

        foreach ($changes as $change) {
            $this->line('  • '.$change);
        }

        $problems = $definitions->problems($current);

        if ($problems !== []) {
            $this->components->error('It cannot be published as it stands: '.implode(' ', $problems));

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->components->info('Would be published as version '.($batch->published_version + 1).'. Nothing was changed.');

            return self::SUCCESS;
        }

        try {
            $version = $publisher->handle($batch);
        } catch (InvalidKycBatch $invalid) {
            $this->components->error('Not published: '.implode(' ', $invalid->problems));

            return self::FAILURE;
        }

        $this->components->info($batch->name.' is published as version '.$version->version.'.');

        return self::SUCCESS;
    }

    /**
     * Every difference between two definitions, in words: a group, option or
     * file added or removed by name, and any value changed as before → after.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return list<string>
     */
    public static function changes(array $before, array $after, string $path = ''): array
    {
        if (self::isKeyedList($before) && self::isKeyedList($after)) {
            $was = self::byKey($before);
            $now = self::byKey($after);
            $lines = [];

            foreach ($was as $key => $item) {
                if (! isset($now[$key])) {
                    $lines[] = self::at($path, 'removed "'.self::nameOf($item).'"');
                }
            }

            foreach ($now as $key => $item) {
                if (isset($was[$key])) {
                    array_push($lines, ...self::changes($was[$key], $item, self::join($path, self::nameOf($item))));
                } else {
                    $lines[] = self::at($path, 'added "'.self::nameOf($item).'"');
                }
            }

            return $lines;
        }

        if (array_is_list($before) && array_is_list($after) && ($before !== [] || $after !== [])) {
            return $before === $after ? [] : [self::at($path, self::show($before).' → '.self::show($after))];
        }

        $lines = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            if ($path === '' && $key === 'schema') {
                continue;
            }

            $was = $before[$key] ?? null;
            $now = $after[$key] ?? null;

            if (is_array($was) && is_array($now)) {
                array_push($lines, ...self::changes($was, $now, self::join($path, (string) $key)));
            } elseif ($was !== $now) {
                $lines[] = self::at(self::join($path, (string) $key), self::show($was).' → '.self::show($now));
            }
        }

        return $lines;
    }

    /** @param array<array-key, mixed> $items */
    private static function isKeyedList(array $items): bool
    {
        return $items !== [] && array_is_list($items)
            && array_filter($items, fn ($item) => ! is_array($item) || ! isset($item['key'])) === [];
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return array<string, array<array-key, mixed>>
     */
    private static function byKey(array $items): array
    {
        $keyed = [];

        foreach ($items as $item) {
            if (is_array($item)) {
                $keyed[(string) $item['key']] = $item;
            }
        }

        return $keyed;
    }

    /** @param array<array-key, mixed> $item */
    private static function nameOf(array $item): string
    {
        $name = $item['name'] ?? $item['label'] ?? $item['key'];

        return is_scalar($name) ? (string) $name : '';
    }

    private static function join(string $path, string $part): string
    {
        return $path === '' ? $part : $path.' › '.$part;
    }

    private static function at(string $path, string $what): string
    {
        return $path === '' ? $what : $path.': '.$what;
    }

    private static function show(mixed $value): string
    {
        return match (true) {
            $value === null, $value === '' => '(empty)',
            is_bool($value) => $value ? 'yes' : 'no',
            is_scalar($value) => '"'.$value.'"',
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
    }
}
