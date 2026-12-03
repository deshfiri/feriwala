<?php

namespace App\Domain\Risk\Enums;

/** How worrying an order looks, from its score. */
enum RiskLevel: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';

    public function label(): string
    {
        return __('fraud.levels.'.$this->value);
    }

    public function tone(): string
    {
        return match ($this) {
            self::Low => 'success',
            self::Medium => 'warning',
            self::High => 'danger',
        };
    }
}
