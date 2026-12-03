<?php

namespace App\Domain\Risk\Actions;

use App\Domain\Risk\Models\CourierCustomerCheck;
use App\Domain\Risk\Models\OrderRiskAssessment;
use App\Domain\Risk\Models\RiskListEntry;
use App\Domain\Risk\RiskSettings;
use Carbon\CarbonImmutable;

/**
 * Forget where old orders came from, what couriers answered, and list entries
 * that ran out (D47). An order keeps its score and why; the rest has done its work.
 */
class ForgetOldRiskData
{
    public function __construct(
        protected RiskSettings $settings,
    ) {}

    public function handle(): void
    {
        OrderRiskAssessment::query()
            ->where('created_at', '<', CarbonImmutable::now()->subDays(max(7, $this->settings->number('retention_days'))))
            ->where(fn ($query) => $query->whereNotNull('ip_hash')->orWhereNotNull('device_hash')->orWhereNotNull('ip_masked')->orWhereNotNull('browser'))
            ->update(['ip_hash' => null, 'device_hash' => null, 'ip_masked' => null, 'browser' => null]);

        CourierCustomerCheck::query()
            ->where('checked_at', '<', CarbonImmutable::now()->subDays(CourierCustomerCheck::KEEP_DAYS))
            ->delete();

        RiskListEntry::query()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', CarbonImmutable::now()->subDays(30))
            ->delete();
    }
}
