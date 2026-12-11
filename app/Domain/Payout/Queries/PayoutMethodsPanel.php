<?php

namespace App\Domain\Payout\Queries;

use App\Domain\Payout\Enums\PayoutMethodStatus;
use App\Domain\Payout\Enums\PayoutMethodType;
use App\Domain\Payout\Enums\PayoutOwnerType;
use App\Domain\Payout\Models\PayoutMethod;
use App\Models\User;

/**
 * What a business account's payout methods panel shows: its methods, the kinds
 * of method it may add, and whether this person may add one. The same panel
 * sits on the Withdrawals page and on the payout methods page, so a Partner
 * adds a method and withdraws in one place.
 */
class PayoutMethodsPanel
{
    public function __construct(protected PayoutMethodsForOwner $methods) {}

    /**
     * @return array{methods: array<int, array<string, mixed>>, types: array<int, array{value: string, label: string, fields: array<int, string>}>, can: array{create: bool}}
     */
    public function for(int $businessAccountId, ?User $user): array
    {
        return [
            'methods' => $this->methods->forOwner(PayoutOwnerType::BusinessAccount, $businessAccountId)
                ->map(fn (PayoutMethod $method) => self::row($method))
                ->values()
                ->all(),
            'types' => array_map(
                fn (PayoutMethodType $case) => ['value' => $case->value, 'label' => $case->label(), 'fields' => $case->detailFields()],
                PayoutMethodType::cases(),
            ),
            'can' => [
                'create' => $user?->can('create', PayoutMethod::class) ?? false,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(PayoutMethod $method): array
    {
        return [
            'id' => $method->public_id,
            'type' => $method->type->value,
            'type_label' => $method->type->label(),
            'label' => $method->label,
            'masked_number' => $method->maskedNumber(),
            'bank_name' => $method->bank?->name,
            'branch_name' => $method->branch?->name,
            'is_default' => $method->is_default,
            'is_active' => $method->status === PayoutMethodStatus::Active,
            'status_label' => $method->status->label(),
            'verified_at' => $method->verified_at?->toIso8601String(),
            'created_at' => $method->created_at->toIso8601String(),
        ];
    }
}
