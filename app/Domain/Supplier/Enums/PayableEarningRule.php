<?php

namespace App\Domain\Supplier\Enums;

/**
 * When a vendor payable is earned (D131, release 3).
 *
 * Every payable keeps the rule it was made under, for good: the database locks it.
 */
enum PayableEarningRule: string
{
    /** The rule before release 3: delivered to the customer and paid for, then settled by staff. */
    case DeliveryAndPayment = 'delivery_and_payment';

    /** Earned, and paid into the vendor's wallet, when Banij approves the goods: approved units only. */
    case GoodsApproval = 'goods_approval';
}
