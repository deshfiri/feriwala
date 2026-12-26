<?php

namespace App\Domain\Supplier\Enums;

/**
 * Why units were taken off a vendor payable (D131, release 3).
 */
enum PayableReversalKind: string
{
    /** A customer sent the goods back. Only a payable on the old rule is reversed for this. */
    case CustomerReturn = 'customer_return';

    /** Banij checked the goods and did not approve these units, so they were never earned. */
    case NotApproved = 'not_approved';

    /** Banij claimed these units back from the vendor after paying for them, e.g. found faulty. */
    case VendorClaim = 'vendor_claim';
}
