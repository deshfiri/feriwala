<?php

namespace App\Domain\Risk\Enums;

/** What a blacklist or whitelist entry names. */
enum RiskListKind: string
{
    case Mobile = 'mobile';
    case Ip = 'ip';
    case Device = 'device';

    public function label(): string
    {
        return __('fraud.kinds.'.$this->value);
    }
}
