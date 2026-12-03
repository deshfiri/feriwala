<?php

namespace App\Domain\Risk\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Risk\Enums\RiskRule;
use App\Domain\Risk\RiskSettings;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Models\User;

/**
 * Save fraud protection's switches, limits and points (D47). What was and what
 * is now are both in the audit trail.
 */
class ConfigureFraudProtection
{
    public function __construct(
        protected SettingsRepository $settings,
        protected RiskSettings $current,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $values  any of {@see RiskSettings::DEFAULTS}; what is left out stays
     * @param  array<string, array{enabled: bool, limit?: int|null, window?: int|null, points?: int|null}>  $rules
     */
    public function handle(User $actor, array $values, array $rules = []): void
    {
        $before = $this->snapshot();
        $after = array_replace($before, array_intersect_key($values, RiskSettings::DEFAULTS));

        foreach ($rules as $code => $figures) {
            $rule = RiskRule::tryFrom((string) $code);

            if ($rule === null) {
                continue;
            }

            $now = ['enabled' => (bool) $figures['enabled']];

            foreach (array_keys($rule->defaults()) as $figure) {
                $now[$figure] = isset($figures[$figure]) ? (int) $figures[$figure] : $before['rules'][$rule->value][$figure];
            }

            $after['rules'][$rule->value] = $now;
        }

        if ($after === $before) {
            return;
        }

        $this->settings->define(RiskSettings::KEY, 'fraud', SettingType::Json, label: 'Fraud protection');
        $this->settings->set(RiskSettings::KEY, $after, $actor->id);

        $changed = array_filter($after, fn (mixed $value, string $key) => $key !== 'rules' && $value !== $before[$key], ARRAY_FILTER_USE_BOTH);
        $changedRules = array_filter($after['rules'], fn (array $figures, string $code) => $figures !== $before['rules'][$code], ARRAY_FILTER_USE_BOTH);

        $this->audit->handle(new AuditEntry(
            action: 'fraud_protection.settings_updated',
            actorId: $actor->id,
            before: array_intersect_key($before, $changed) + ['rules' => array_intersect_key($before['rules'], $changedRules)],
            after: $changed + ['rules' => $changedRules],
            module: 'fraud_protection',
        ));
    }

    /**
     * @return array<string, mixed>
     */
    protected function snapshot(): array
    {
        $rules = [];

        foreach (RiskRule::cases() as $rule) {
            $figures = $this->current->rule($rule);
            $rules[$rule->value] = ['enabled' => $figures['enabled']] + array_intersect_key($figures, $rule->defaults());
        }

        return [...$this->current->values(), 'rules' => $rules];
    }
}
