<?php

use App\Domain\Kyc\Actions\SplitSharedKycBatches;
use Illuminate\Database\Migrations\Migration;

/**
 * Partner KYC and vendor KYC become separate batches: each batch made for
 * "Partners and Vendors" is split into a partners' batch and a vendors' copy
 * ({@see SplitSharedKycBatches}). Whoever got the shared batch keeps getting the
 * same requirements, now from their own side's batch.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(SplitSharedKycBatches::class)->handle();
    }

    /**
     * Not undone: the two batches may have been changed separately since, and
     * merging them back would decide which side's changes to throw away.
     */
    public function down(): void {}
};
