<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\FeeRuleResolver;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Website\Jobs\AnnounceDeliveryChanged;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * What Admin → Delivery settings does, on the existing `fee_rules`: the rate of
 * each zone (Inside Dhaka, Sub-Dhaka and Outside Dhaka; D37, D46), for customer
 * orders and wholesale purchases alike (D160), and wholesale's own where staff
 * set one (D166). Global only -- the same for every Partner and plan.
 *
 * **A rate is never edited in place.** Setting a new amount closes the rule in
 * force and opens the next at the same instant ({@see ManageFeeRules}), so
 * every order keeps the charge it was placed with and each rule is a pricing
 * version an order can name. Every change is audited by ManageFeeRules.
 */
class ManageDeliveryCharges
{
    public function __construct(
        protected ManageFeeRules $feeRules,
        protected FeeRuleResolver $resolver,
        protected DatabaseManager $database,
    ) {}

    /**
     * The rates this screen manages, by the key the screen and its form use.
     *
     * @return array<string, FeeType>
     */
    public static function rates(): array
    {
        return [
            DeliveryArea::InsideDhaka->value => DeliveryArea::InsideDhaka->feeType(),
            DeliveryArea::SubDhaka->value => DeliveryArea::SubDhaka->feeType(),
            DeliveryArea::OutsideDhaka->value => DeliveryArea::OutsideDhaka->feeType(),
        ];
    }

    /**
     * Set what a zone costs from now, and what wholesale pays there instead;
     * null is the same charge as everybody (D166).
     *
     * @throws InvalidArgumentException
     */
    public function setZone(User $actor, DeliveryArea $zone, Money $amount, ?Money $wholesale, ?string $note = null): void
    {
        $this->database->transaction(function () use ($actor, $zone, $amount, $wholesale, $note): void {
            $this->set($actor, $zone->feeType(), $amount, $note);

            $wholesale === null
                ? $this->closeWholesale($actor, $zone)
                : $this->set($actor, $zone->wholesaleFeeType(), $wholesale, $note);
        });
    }

    /**
     * Set a rate from now. Zero is free delivery.
     *
     * @throws InvalidArgumentException
     */
    public function set(User $actor, FeeType $type, Money $amount, ?string $note = null): FeeRule
    {
        $this->assertManaged($type);

        return $this->database->transaction(function () use ($actor, $type, $amount, $note) {
            $now = CarbonImmutable::now();
            $current = $this->resolver->ruleFor($type, null, $now);

            if ($current !== null && $current->amount->currency === $amount->currency && $current->amount->equals($amount)) {
                return $current;
            }

            if ($current !== null) {
                $this->feeRules->close($actor, $current, $now);
            }

            $rule = $this->feeRules->create(
                actor: $actor,
                type: $type,
                amount: $amount,
                effectiveFrom: $now,
                note: $note,
            );

            // Storefronts sell to customers: wholesale's own rate is not theirs to know.
            if (in_array($type, self::rates(), true)) {
                $this->announce();
            }

            return $rule;
        });
    }

    /**
     * Switch a zone's rate off from now, wholesale's own with it. Nobody can
     * check out to a zone with no rate until one is set again (fail closed, D37,
     * D160).
     *
     * @throws InvalidArgumentException
     */
    public function deactivate(User $actor, FeeRule $rule): void
    {
        $zone = DeliveryArea::tryFrom((string) array_search($rule->fee_type, self::rates(), true))
            ?? throw new InvalidArgumentException('Only delivery charges are managed here.');

        if ($rule->package_id !== null) {
            throw new InvalidArgumentException('Only the global delivery rates are managed here.');
        }

        $this->database->transaction(function () use ($actor, $rule, $zone): void {
            $this->feeRules->close($actor, $rule);
            $this->closeWholesale($actor, $zone);
            $this->announce();
        });
    }

    /** Wholesale pays the zone's normal charge from now. */
    protected function closeWholesale(User $actor, DeliveryArea $zone): void
    {
        $own = $this->resolver->ruleFor($zone->wholesaleFeeType(), null, CarbonImmutable::now());

        if ($own !== null) {
            $this->feeRules->close($actor, $own);
        }
    }

    /** Storefronts read their zones again. */
    protected function announce(): void
    {
        AnnounceDeliveryChanged::dispatch()->afterCommit();
    }

    protected function assertManaged(FeeType $type): void
    {
        $wholesale = array_map(fn (DeliveryArea $zone): FeeType => $zone->wholesaleFeeType(), DeliveryArea::cases());

        if (! in_array($type, [...self::rates(), ...$wholesale], true)) {
            throw new InvalidArgumentException('Only delivery charges are managed here.');
        }
    }
}
