<?php

namespace App\Domain\Supplier\Enums;

/**
 * The legal form a Supplier trades under. Also what KYC requirements can be
 * set by: a limited company is asked for papers a sole trader is not.
 */
enum SupplierBusinessType: string
{
    case SoleProprietorship = 'sole_proprietorship';
    case Partnership = 'partnership';
    case PrivateLimited = 'private_limited';
    case PublicLimited = 'public_limited';
    case Cooperative = 'cooperative';
    case NonProfit = 'non_profit';
    case Other = 'other';

    public function label(): string
    {
        return __('supplier.business_types.'.$this->value);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $case) => ['value' => $case->value, 'label' => $case->label()], self::cases());
    }
}
