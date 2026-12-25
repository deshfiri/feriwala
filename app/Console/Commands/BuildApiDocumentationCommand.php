<?php

namespace App\Console\Commands;

use App\Providers\ApiServiceProvider;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Builds each API's OpenAPI document once, into a file that `/docs/{api}.json`
 * then serves as it is.
 *
 * Building one takes seconds and a lot of memory, and the mobile API's document
 * is open to anyone, so the deploy builds them rather than each visit. Scramble's
 * own cache cannot carry it: the cache refuses to unserialize objects
 * (`cache.serializable_classes`), so a cached document never comes back. A
 * document that is missing is built on its visit, as before.
 */
class BuildApiDocumentationCommand extends Command
{
    protected $signature = 'api-docs:build';

    protected $description = 'Build each API\'s OpenAPI document into the file its docs address serves';

    public function handle(Generator $generator): int
    {
        File::ensureDirectoryExists((string) config('scramble.built_path'));

        foreach (array_keys(ApiServiceProvider::DOCUMENTS) as $api) {
            $path = ApiServiceProvider::builtDocumentPath($api);

            // Never leave the last release's document behind if this one fails.
            File::delete($path);

            $config = Scramble::getGeneratorConfig(ApiServiceProvider::SCRAMBLE_APIS[$api]);
            $json = json_encode($generator->generate($config)->spec($config->openApiVersion()), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

            File::put($path.'.tmp', $json);
            File::move($path.'.tmp', $path);

            $this->info("Built the {$api} API document.");
        }

        return self::SUCCESS;
    }
}
