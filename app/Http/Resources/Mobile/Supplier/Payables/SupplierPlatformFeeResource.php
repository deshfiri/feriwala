<?php

namespace App\Http\Resources\Mobile\Supplier\Payables;

use App\Domain\Supplier\Data\SupplierPayableBreakdown;
use App\Http\Resources\Mobile\MoneyResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Platform fee on what Banij pays a supplier for goods (D140): the rate, the goods
 * it is on, and what it comes to.
 *
 * @property SupplierPayableBreakdown $resource
 */
class SupplierPlatformFeeResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array{percent: string, base: MoneyResource, amount: MoneyResource}
     */
    public function toArray(Request $request): array
    {
        return [
            /** The rate in percent, e.g. `"1.5"`. */
            'percent' => (string) $this->resource->feePercent,
            /** The goods still standing, which it is on. Never delivery, tax or another fee. */
            'base' => new MoneyResource($this->resource->standing),
            'amount' => new MoneyResource($this->resource->fee),
        ];
    }

    /** Null when there is none, or it comes to nothing. */
    public static function nullable(?SupplierPayableBreakdown $breakdown): ?self
    {
        return $breakdown !== null && $breakdown->hasFee() ? new self($breakdown) : null;
    }
}
