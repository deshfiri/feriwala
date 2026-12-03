<?php

namespace App\Domain\Risk\Enums;

/** Whether an order is, or was, waiting for a person to look at it. */
enum RiskHoldState: string
{
    case None = 'none';
    case Held = 'held';
    case Released = 'released';
    case Rejected = 'rejected';
}
