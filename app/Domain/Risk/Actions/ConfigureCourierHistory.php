<?php

namespace App\Domain\Risk\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Risk\Courier\CourierHistory;
use App\Domain\Risk\Courier\CourierHistorySettings;
use App\Domain\Risk\Courier\PathaoHistory;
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
        protected PathaoHistory $pathao,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  array<string, string|null>  $secrets
     *
     * @throws InvalidArgumentException when it is switched on without what it needs
     */
    public function handle(User $actor, string $provider, bool $enabled, array $secrets): void
    {
        $fields = CourierHistorySettings::SECRETS[$provider] ?? throw new InvalidArgumentException('No such courier service.');
        $given = [];

        foreach ($fields as $field) {
            $value = trim((string) ($secrets[$field] ?? ''));

            if ($value !== '') {
                $given[$field] = $value;
            }
        }

        $ready = $fields === []
            ? ($this->history->providers()[$provider] ?? null)?->isConfigured() === true
            : array_diff($this->current->missing($provider), array_keys($given)) === [];

        if ($enabled && ! $ready) {
            throw new InvalidArgumentException(__($provider === CourierHistorySettings::STEADFAST ? 'fraud.courier.steadfast_keys_missing' : 'fraud.courier.incomplete'));
        }

        foreach ($given as $field => $value) {
            $key = CourierHistorySettings::key($provider, $field);
            $this->settings->define($key, 'fraud', SettingType::String, isEncrypted: true, label: 'Courier history '.$provider.' '.$field);
            $this->settings->set($key, $value, $actor->id);
        }

        $key = CourierHistorySettings::key($provider, 'enabled');
        $before = $this->current->enabled($provider);
        $this->settings->define($key, 'fraud', SettingType::Boolean, label: 'Courier history '.$provider);
        $this->settings->set($key, $enabled, $actor->id);

        if ($provider === CourierHistorySettings::PATHAO && $given !== []) {
            $this->pathao->forgetToken();
        }

        $this->audit->handle(new AuditEntry(
            action: 'fraud_protection.courier_configured',
            actorId: $actor->id,
            before: ['service' => $provider, 'enabled' => $before],
            after: ['service' => $provider, 'enabled' => $enabled, 'fields_set' => array_keys($given)],
            module: 'fraud_protection',
            isSensitive: true,
        ));
    }
}
