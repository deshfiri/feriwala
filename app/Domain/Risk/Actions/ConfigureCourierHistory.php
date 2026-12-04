<?php

namespace App\Domain\Risk\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Risk\Courier\CourierHistory;
use App\Domain\Risk\Courier\CourierHistorySettings;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Models\User;
use InvalidArgumentException;

/**
 * Switch a courier service's customer check on or off, and save what it needs
 * (D47). A blank field leaves the saved one alone; nothing saved is shown again,
 * and the audit trail names the fields, never what is in them.
 */
class ConfigureCourierHistory
{
    public function __construct(
        protected SettingsRepository $settings,
        protected CourierHistorySettings $current,
        protected CourierHistory $history,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * Switches one service's customer check on or off. It uses the keys saved
     * under Settings → Couriers, so it can only be switched on once they are.
     *
     * @throws InvalidArgumentException when it is switched on without its keys
     */
    public function handle(User $actor, string $provider, bool $enabled): void
    {
        $service = $this->history->providers()[$provider] ?? throw new InvalidArgumentException('No such courier service.');

        if ($enabled && ! $service->isConfigured()) {
            throw new InvalidArgumentException(__($provider === CourierHistorySettings::PATHAO ? 'fraud.courier.pathao_keys_missing' : 'fraud.courier.steadfast_keys_missing'));
        }

        $key = CourierHistorySettings::key($provider, 'enabled');
        $before = $this->current->enabled($provider);
        $this->settings->define($key, 'fraud', SettingType::Boolean, label: 'Courier history '.$provider);
        $this->settings->set($key, $enabled, $actor->id);

        $this->audit->handle(new AuditEntry(
            action: 'fraud_protection.courier_configured',
            actorId: $actor->id,
            before: ['service' => $provider, 'enabled' => $before],
            after: ['service' => $provider, 'enabled' => $enabled],
            module: 'fraud_protection',
        ));
    }
}
