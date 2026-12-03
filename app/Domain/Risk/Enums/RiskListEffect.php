<?php

namespace App\Domain\Risk\Enums;

/** What an entry does: the blacklist blocks, the whitelist trusts. */
enum RiskListEffect: string
{
    case Block = 'block';
    case Allow = 'allow';
}
