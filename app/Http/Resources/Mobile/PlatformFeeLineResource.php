<?php

namespace App\Http\Resources\Mobile;

use App\Domain\PlatformFee\Data\PlatformFeeCharge;
use App\Domain\PlatformFee\PlatformFeeRates;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Platform fee on wholesale products (D140), shown on a line of its own.
 *
 * @property PlatformFeeCharge $resource
 */
class PlatformFeeLineResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array{percent: string, amount: MoneyResource}
     */
    public function toArray(Request $request): array
    {
        return [
            /** The rate as people read it, e.g. `"3"` or `"1.5"`. */
            'percent' => PlatformFeeRates::shown($this->resource->rate->charged()),
            'amount' => new MoneyResource($this->resource->amount),
        ];
    }

    /** Null when it comes to nothing: no line to show. */
    public static function nullable(PlatformFeeCharge $charge): ?self
    {
        return $charge->amount->isPositive() ? new self($charge) : null;
    }
}
