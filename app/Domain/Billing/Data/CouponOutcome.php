<?php

namespace App\Domain\Billing\Data;

use App\Domain\Billing\Enums\CouponMethod;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponAssignment;
use App\Support\Money\Money;

/**
 * Whether a coupon applies, and if not, why not (§9).
 *
 * The refusal reason is the point. "That code is not valid" gives somebody no
 * way to act; "this code ended on 30 June", "this code is for the Enterprise
 * package" and "you have already used this code" each tell them something
 * different and each has a different next step.
 *
 * The reason is a translation key rather than a sentence, so the same outcome
 * reads in the applicant's own language on the checkout screen.
 */
readonly class CouponOutcome
{
    private function __construct(
        public bool $isAccepted,
        public ?Coupon $coupon,
        public ?Money $discount,
        public ?string $reason,
        /** What the coupon asked for before a budget lowered it (D124). */
        public ?Money $requested = null,
        public CouponMethod $method = CouponMethod::Manual,
        public ?CouponAssignment $assignment = null,
        /**
         * How the module's own protection worked the discount out (D124), for
         * the purchase's snapshot. Staff only: never sent to a partner.
         *
         * @var array<string, mixed>
         */
        public array $protection = [],
        /**
         * A wholesale product coupon's share on each line, by the line's key (D124).
         *
         * @var array<string, Money>
         */
        public array $allocation = [],
        /** What a wholesale delivery coupon takes off delivery (D124). */
        public ?Money $deliveryDiscount = null,
    ) {}

    /**
     * @param  array<string, mixed>  $protection
     */
    public static function accepted(
        Coupon $coupon,
        Money $discount,
        ?Money $requested = null,
        CouponMethod $method = CouponMethod::Manual,
        ?CouponAssignment $assignment = null,
        array $protection = [],
    ): self {
        return new self(true, $coupon, $discount, null, $requested ?? $discount, $method, $assignment, $protection);
    }

    /** The same outcome, found by Banij rather than typed (D124). */
    public function asAutomatic(): self
    {
        return $this->method === CouponMethod::Manual
            ? new self($this->isAccepted, $this->coupon, $this->discount, $this->reason, $this->requested, CouponMethod::Automatic, $this->assignment, $this->protection, $this->allocation, $this->deliveryDiscount)
            : $this;
    }

    /**
     * The same outcome, with where a wholesale discount lands: its share on
     * each line, or what it takes off delivery. `discount` becomes what was
     * actually placed, so it always equals the shares added up.
     *
     * @param  array<string, Money>  $allocation
     */
    public function withWholesale(array $allocation, ?Money $deliveryDiscount): self
    {
        $placed = $deliveryDiscount ?? array_reduce($allocation, fn (?Money $sum, Money $share) => $sum === null ? $share : $sum->plus($share));

        return new self($this->isAccepted, $this->coupon, $placed ?? $this->discount, $this->reason, $this->requested, $this->method, $this->assignment, $this->protection, $allocation, $deliveryDiscount);
    }

    /** What it takes off the goods: everything but a delivery discount. */
    public function productDiscount(): ?Money
    {
        if (! $this->isAccepted || $this->discount === null) {
            return null;
        }

        return $this->deliveryDiscount === null ? $this->discount : Money::zero($this->discount->currency);
    }

    /**
     * @param  string  $reason  a `billing.coupons.refused.*` translation key
     */
    public static function refused(string $reason, ?Coupon $coupon = null): self
    {
        return new self(false, $coupon, null, $reason);
    }

    /**
     * The message an applicant reads.
     */
    public function message(): ?string
    {
        return $this->reason === null ? null : (string) __($this->reason);
    }

    /**
     * @return array{accepted: bool, code: string|null, name: string|null, discount: array{amount: string, currency: string, formatted: string}|null, reason: string|null, automatic: bool, delivery: bool}
     */
    public function toArray(): array
    {
        return [
            'accepted' => $this->isAccepted,
            'code' => $this->coupon?->code,
            'name' => $this->coupon?->name,
            'discount' => $this->discount?->jsonSerialize(),
            'reason' => $this->message(),
            'automatic' => $this->method === CouponMethod::Automatic,
            // A delivery coupon: what it saves comes off delivery, not the goods.
            'delivery' => $this->deliveryDiscount !== null,
        ];
    }
}
