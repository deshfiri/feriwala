<?php

namespace App\Domain\Order\Data;

use App\Domain\Order\Enums\ChargeResponsibility;
use App\Domain\Order\Enums\DeliveryOutcome;
use App\Domain\Order\Enums\ProductAcceptance;
use App\Domain\Order\Enums\ReturnProgress;
use App\Domain\Order\Queries\DeliveryOutcomeSettlement;
use App\Support\Money\Money;

/**
 * What staff entered in the delivery status modal (D55). Nothing here is
 * trusted: {@see DeliveryOutcomeSettlement} checks it
 * against the order and works every figure out itself.
 */
final readonly class DeliveryOutcomeSubmission
{
    /**
     * @param  array<string, Money>  $split  shared responsibility: each party's part, keyed by party value
     * @param  array<string, int>  $keptQuantities  a partial delivery: units the customer kept, by order line public id (D65)
     */
    public function __construct(
        public DeliveryOutcome $outcome,
        public ?Money $collectedCod = null,
        public ?string $adjustmentReason = null,
        public ?Money $deliveryChargeCollected = null,
        public ?ProductAcceptance $productAcceptance = null,
        public ?ReturnProgress $returnStatus = null,
        public ?ChargeResponsibility $responsibility = null,
        public array $split = [],
        public ?string $courierReference = null,
        public ?string $remarks = null,
        public ?string $evidencePath = null,
        public array $keptQuantities = [],
    ) {}
}
