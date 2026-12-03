<?php

namespace App\Domain\Risk;

use App\Domain\Risk\Enums\RiskLevel;
use App\Domain\Risk\Enums\RiskRule;
use App\Domain\Settings\SettingsRepository;

/**
 * Fraud protection's switches, limits and points (D47), set by staff under
 * Admin → Fraud protection.
 *
 * Off until staff switch it on: until then no order is scored, refused or held
 * and nothing about a visitor is kept. Customer history works either way.
 */
class RiskSettings
{
    public const KEY = 'fraud.protection';

    /** Switches and figures outside the rules, and how each starts out. */
    public const DEFAULTS = [
        'enabled' => false,
        // Hold a risky order for a person to look at.
        'hold' => true,
        // Online (already paid) orders too.
        'hold_online' => false,
        'medium_at' => 40,
        'high_at' => 70,
        // A blocked customer's order: refused, or taken and held.
        'blocked_action' => 'refuse',
        // Ask Steadfast about each new cash-on-delivery order by itself.
        'auto_courier_check' => false,
        'partner_history' => true,
        'partner_courier' => true,
        'partner_lists' => true,
        'partner_review' => false,
        'courier_cache_hours' => 24,
        'retention_days' => 90,
    ];

    public const SWITCHES = [
        'enabled', 'hold', 'hold_online', 'auto_courier_check',
        'partner_history', 'partner_courier', 'partner_lists', 'partner_review',
    ];

    public function __construct(
        protected SettingsRepository $settings,
    ) {}

    public function on(string $switch): bool
    {
        return (bool) ($this->values()[$switch] ?? false);
    }

    public function number(string $name): int
    {
        return (int) ($this->values()[$name] ?? 0);
    }

    public function enabled(): bool
    {
        return $this->on('enabled');
    }

    public function refusesBlocked(): bool
    {
        return $this->values()['blocked_action'] !== 'hold';
    }

    public function levelFor(int $score): RiskLevel
    {
        return match (true) {
            $score >= $this->number('high_at') => RiskLevel::High,
            $score >= $this->number('medium_at') => RiskLevel::Medium,
            default => RiskLevel::Low,
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function values(): array
    {
        $stored = $this->settings->get(self::KEY);
        $stored = is_array($stored) ? $stored : [];

        return array_replace(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
    }

    /**
     * Whether a rule is on, and its figures.
     *
     * @return array{enabled: bool, limit: int, window: int, points: int}
     */
    public function rule(RiskRule $rule): array
    {
        $stored = $this->settings->get(self::KEY);
        $saved = is_array($stored) && is_array($stored['rules'][$rule->value] ?? null) ? $stored['rules'][$rule->value] : [];
        $start = $rule->defaults();

        return [
            'enabled' => (bool) ($saved['enabled'] ?? true),
            'limit' => (int) ($saved['limit'] ?? $start['limit'] ?? 0),
            'window' => (int) ($saved['window'] ?? $start['window'] ?? 0),
            'points' => (int) ($saved['points'] ?? $start['points'] ?? 0),
        ];
    }

    public function ruleOn(RiskRule $rule): bool
    {
        return $this->rule($rule)['enabled'];
    }
}
