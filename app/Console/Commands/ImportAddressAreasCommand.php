<?php

namespace App\Console\Commands;

use App\Domain\Location\Actions\ImportAddressAreas;
use Illuminate\Console\Command;

/**
 * `php artisan address-areas:import` — see {@see ImportAddressAreas}. Adds what
 * is missing; never changes what staff have set.
 */
class ImportAddressAreasCommand extends Command
{
    protected $signature = 'address-areas:import';

    protected $description = 'Add the bundled District → Area address list (existing districts, areas and zones are left as they are)';

    public function handle(ImportAddressAreas $import): int
    {
        $added = $import->handle();

        $this->components->info(sprintf('Added %d districts and %d areas.', $added['districts'], $added['areas']));

        if ($added['missing'] !== []) {
            $this->components->warn('Not in the location directory yet: '.implode(', ', $added['missing']).'. Run bd-locations:import, then this again.');
        }

        return self::SUCCESS;
    }
}
