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

    protected $description = 'Add the bundled District → Area address list (a zone or name staff changed is left as it is)';

    public function handle(ImportAddressAreas $import): int
    {
        $added = $import->handle();

        $this->components->info(sprintf(
            'Added %d districts and %d areas; %d postcodes filled, %d renamed, %d moved to the list\'s zone, %d merged.',
            $added['districts'], $added['areas'], $added['filled'], $added['renamed'], $added['rezoned'], $added['merged'],
        ));

        if ($added['missing'] !== []) {
            $this->components->warn('Not in the location directory yet: '.implode(', ', $added['missing']).'. Run bd-locations:import, then this again.');
        }

        return self::SUCCESS;
    }
}
