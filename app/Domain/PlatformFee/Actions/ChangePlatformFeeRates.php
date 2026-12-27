<?php

namespace App\Domain\PlatformFee\Actions;

use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Events\PlatformFeeRatesChanged;
use App\Domain\PlatformFee\Models\PlatformFeeRate;
use App\Domain\PlatformFee\PlatformFeeRates;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Set what the Platform fee is from now on (D140). Each rate that changes gets a
 * new version; the one before stays as it was, and so does every order paid under
 * it. An order still awaiting payment follows the new one. A save that changes
 * nothing writes nothing.
 */
class ChangePlatformFeeRates
{
    /** One change at a time, so two people saving at once each get a version of their own. */
    private const LOCK_KEY = 1402026;

    public function __construct(
        protected DatabaseManager $database,
        protected PlatformFeeRates $rates,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  array<string, array{enabled: bool, percent: string}>  $wanted  keyed by category
     * @return list<PlatformFeeRate> the new versions
     */
    public function handle(User $actor, array $wanted): array
    {
        return $this->database->transaction(function () use ($actor, $wanted): array {
            $this->database->select('SELECT pg_advisory_xact_lock(?)', [self::LOCK_KEY]);

            $changed = $before = $after = [];

            foreach ($this->rates->all() as $key => $rate) {
                if (! isset($wanted[$key])) {
                    continue;
                }

                $enabled = $wanted[$key]['enabled'];
                $percent = PlatformFeeRates::percent($wanted[$key]['percent'])
                    ?? throw new InvalidArgumentException("The Platform fee for {$key} is not a rate from 0 to ".PlatformFeeRates::MAX_PERCENT.'%.');

                if ($rate->is_enabled === $enabled && bccomp($rate->percent, $percent, 2) === 0) {
                    continue;
                }

                $changed[] = $new = PlatformFeeRate::create([
                    'category' => PlatformFeeCategory::from($key),
                    'version' => $rate->version + 1,
                    'is_enabled' => $enabled,
                    'percent' => $percent,
                    'changed_by' => $actor->id,
                    'created_at' => CarbonImmutable::now(),
                ]);

                $before[$key] = ['enabled' => $rate->is_enabled, 'percent' => $rate->percent, 'version' => $rate->version];
                $after[$key] = ['enabled' => $new->is_enabled, 'percent' => $new->percent, 'version' => $new->version];
            }

            if ($changed !== []) {
                $this->audit->handle(new AuditEntry(
                    action: 'platform_fee.rates_changed',
                    actorId: $actor->id,
                    before: $before,
                    after: $after,
                    module: PermissionModule::Payment->value,
                    isSensitive: true,
                ));

                $this->database->afterCommit(fn () => event(new PlatformFeeRatesChanged));
            }

            return $changed;
        });
    }
}
