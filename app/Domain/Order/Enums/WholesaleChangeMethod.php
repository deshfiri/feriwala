<?php

namespace App\Domain\Order\Enums;

/**
 * How a business means to pay for a change its wallet cannot cover yet (D71).
 */
enum WholesaleChangeMethod: string
{
    /** Add money to the wallet first, then finish the change. */
    case TopUp = 'top_up';

    /** Pay all of it through the gateway. */
    case Online = 'online';

    /** What the wallet has, and the rest through the gateway. */
    case WalletAndOnline = 'wallet_online';

    public function usesGateway(): bool
    {
        return $this !== self::TopUp;
    }
}
