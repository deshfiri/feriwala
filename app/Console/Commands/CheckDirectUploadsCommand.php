<?php

namespace App\Console\Commands;

use App\Domain\Storage\Actions\CheckDirectUploads;
use App\Domain\Storage\DirectUploads;
use App\Integrations\Storage\R2Manager;
use Illuminate\Console\Command;

/**
 * `php artisan storage:direct-uploads` -- whether a browser can send files
 * straight to R2, adding the bucket's rule for it where Banij's key may (D73).
 * Run by every deploy, so a new site address or bucket is picked up by itself.
 */
class CheckDirectUploadsCommand extends Command
{
    protected $signature = 'storage:direct-uploads';

    protected $description = 'Check that browsers can send files straight to Cloudflare R2, and allow it where possible';

    public function handle(CheckDirectUploads $check): int
    {
        // A rule just added takes R2 up to half a minute to follow.
        $result = $check->handle(tries: 12);

        if ($result['ok']) {
            $this->components->info('Files go from the browser straight to Cloudflare R2.'.($result['rule_added'] ? ' The bucket\'s rule for it was added.' : ''));

            return self::SUCCESS;
        }

        $this->components->warn("Files reach Cloudflare R2 through the server for now: {$result['reason']}");
        $this->line('To let browsers send them straight there, add this CORS policy to the bucket in Cloudflare (R2 > the bucket > Settings > CORS policy):');
        $this->line((string) json_encode([R2Manager::uploadRule(DirectUploads::origin())], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::FAILURE;
    }
}
