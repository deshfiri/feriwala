<?php

namespace App\Domain\Restriction\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Restriction\Enums\RestrictedFeature;
use App\Domain\Restriction\Enums\RestrictionLength;
use App\Domain\Restriction\Models\FeatureRestriction;
use App\Domain\Restriction\Models\RestrictedCustomer;
use App\Domain\Restriction\RestrictionEvents;
use App\Domain\Supplier\Models\Supplier;

/**
 * Everything staff see in an account's Restrictions panel (D137): what is in
 * force, what can be restricted, and every change ever made, newest first.
 * Staff only: it carries the reasons and who acted.
 */
class RestrictionPanel
{
    /** The most history entries the panel lists. */
    public const HISTORY_LIMIT = 100;

    public function __construct(
        protected RestrictionOptions $options,
    ) {}

    /**
     * @return array{
     *     may_restrict: bool,
     *     in_force: list<array<string, mixed>>,
     *     offered: list<array{value: string, label: string, description: string, sensitive: bool, in_force: bool}>,
     *     lengths: list<array{value: string, label: string}>,
     *     history: list<array<string, mixed>>,
     * }
     */
    public function for(BusinessAccount|Supplier|RestrictedCustomer $subject): array
    {
        $rows = FeatureRestriction::query()->of($subject)
            ->with(['appliedBy:id,name', 'changedBy:id,name'])
            ->orderBy('starts_at')
            ->get();

        $inForce = $rows->filter(fn (FeatureRestriction $row) => $row->isInForce());
        $restricted = $inForce->map(fn (FeatureRestriction $row) => $row->feature->value)->all();

        return [
            'may_restrict' => $this->options->mayRestrict($subject),
            'in_force' => array_values($inForce->map(fn (FeatureRestriction $row) => [
                'id' => $row->public_id,
                'feature' => $row->feature->value,
                'label' => $row->feature->label(),
                'sensitive' => $row->feature->isSensitive(),
                'reason' => $row->reason,
                'starts_at' => $row->starts_at->toIso8601String(),
                'ends_at' => $row->ends_at?->toIso8601String(),
                'applied_by' => $row->appliedBy?->name,
                'changed_at' => $row->changed_at?->toIso8601String(),
                'changed_by' => $row->changedBy?->name,
            ])->all()),
            'offered' => array_map(fn (RestrictedFeature $feature) => [
                'value' => $feature->value,
                'label' => $feature->label(),
                'description' => $feature->description(),
                'sensitive' => $feature->isSensitive(),
                'in_force' => in_array($feature->value, $restricted, true),
            ], $this->options->offeredFor($subject)),
            'lengths' => array_map(fn (RestrictionLength $length) => [
                'value' => $length->value,
                'label' => $length->label(),
            ], RestrictionLength::cases()),
            'history' => $this->history(array_values($rows->map(fn (FeatureRestriction $row) => $row->id)->all())),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    protected function history(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(AuditLog::query()
            ->where('auditable_type', FeatureRestriction::class)
            ->whereIn('auditable_id', $ids)
            ->where('action', 'like', 'restriction.%')
            ->with('actor:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get()
            ->map(function (AuditLog $entry) {
                $feature = RestrictedFeature::tryFrom((string) ($entry->after['feature'] ?? ''));

                return [
                    'id' => $entry->public_id,
                    'event' => $entry->action,
                    'event_label' => __('restriction.history.events.'.str_replace('restriction.', '', $entry->action)),
                    'feature' => $feature?->label(),
                    'at' => $entry->created_at->toIso8601String(),
                    'by' => $entry->action === RestrictionEvents::EXPIRED ? null : ($entry->actor->name ?? $entry->actor_label),
                    'reason' => $entry->reason,
                    'ends_before' => $entry->before['ends_at'] ?? null,
                    'ends_after' => $entry->after['ends_at'] ?? null,
                    'had_end_before' => is_array($entry->before),
                ];
            })
            ->all());
    }
}
