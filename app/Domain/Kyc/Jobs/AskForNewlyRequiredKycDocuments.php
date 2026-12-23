<?php

namespace App\Domain\Kyc\Jobs;

use App\Domain\Kyc\Actions\AskForNewlyRequiredDocuments;
use App\Domain\Kyc\Models\KycBatchVersion;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Asks the accounts verified on a set for what its newly published version
 * made required (D114). Queued: a set can have hundreds of verified accounts,
 * and the person who pressed Publish should not wait for every one of them.
 */
class AskForNewlyRequiredKycDocuments implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $versionId) {}

    public function handle(AskForNewlyRequiredDocuments $ask): void
    {
        $version = KycBatchVersion::query()->find($this->versionId);

        if ($version !== null) {
            $ask->handle($version);
        }
    }
}
