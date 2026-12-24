<?php

namespace App\Domain\Wholesale\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Wholesale\Models\WholesaleProfitRule;
use App\Domain\Wholesale\WholesaleProfitProtection;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Staff set what wholesale products must still earn after a coupon (D124):
 * the general rule, and a change for one category or one product. Every
 * change is audited as sensitive: it decides how much revenue a coupon may
 * give away.
 */
class ManageWholesaleProfitRules
{
    public function __construct(
        protected DatabaseManager $database,
        protected RecordAuditLog $audit,
        protected WholesaleProfitProtection $protection,
    ) {}

    /**
     * The general rule. A running cost and a minimum profit are both needed:
     * without them no wholesale coupon works.
     */
    public function saveGeneral(User $actor, ?Money $minimumProfit, ?int $basisPoints, Money $operationalCost): WholesaleProfitRule
    {
        if ($minimumProfit === null && $basisPoints === null) {
            throw new InvalidArgumentException(__('billing.profit_rules.refused.minimum'));
        }

        return $this->save($actor, WholesaleProfitRule::query()->general()->first() ?? new WholesaleProfitRule(['scope' => WholesaleProfitRule::GLOBAL]), [
            'minimum_profit' => $minimumProfit,
            'minimum_profit_basis_points' => $basisPoints,
            'operational_cost' => $operationalCost,
            'coupons_allowed' => true,
        ]);
    }

    /**
     * One category's or one product's own rule. An empty figure follows the
     * rule above it.
     */
    public function saveFor(User $actor, Category|Product $target, ?Money $minimumProfit, ?int $basisPoints, ?Money $operationalCost, bool $couponsAllowed): WholesaleProfitRule
    {
        $scope = $target instanceof Category ? WholesaleProfitRule::CATEGORY : WholesaleProfitRule::PRODUCT;
        $column = $target instanceof Category ? 'category_id' : 'product_id';

        $rule = WholesaleProfitRule::query()->where($column, $target->id)->first()
            ?? new WholesaleProfitRule(['scope' => $scope, $column => $target->id]);

        return $this->save($actor, $rule, [
            'minimum_profit' => $minimumProfit,
            'minimum_profit_basis_points' => $basisPoints,
            'operational_cost' => $operationalCost,
            'coupons_allowed' => $couponsAllowed,
        ]);
    }

    /** Take a category's or a product's own rule away: it follows the rule above again. */
    public function remove(User $actor, WholesaleProfitRule $rule): void
    {
        if ($rule->scope === WholesaleProfitRule::GLOBAL) {
            throw new InvalidArgumentException(__('billing.profit_rules.refused.general'));
        }

        $this->database->transaction(function () use ($actor, $rule) {
            $before = $this->terms($rule);
            $rule->delete();
            $this->log('billing.profit_rule_removed', $actor, $rule, $before, []);
        });

        $this->protection->forget();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function save(User $actor, WholesaleProfitRule $rule, array $attributes): WholesaleProfitRule
    {
        foreach (['minimum_profit', 'operational_cost'] as $field) {
            if ($attributes[$field] instanceof Money && $attributes[$field]->isNegative()) {
                throw new InvalidArgumentException(__('billing.profit_rules.refused.negative'));
            }
        }

        if ($attributes['minimum_profit_basis_points'] !== null && $attributes['minimum_profit_basis_points'] > 10000) {
            throw new InvalidArgumentException(__('billing.profit_rules.refused.percent'));
        }

        $saved = $this->database->transaction(function () use ($actor, $rule, $attributes) {
            $before = $rule->exists ? $this->terms($rule) : null;
            $rule->forceFill([...$attributes, 'currency_code' => Currency::base()->value, 'updated_by' => $actor->id])->save();
            $this->log('billing.profit_rule_saved', $actor, $rule, $before, $this->terms($rule));

            return $rule;
        });

        $this->protection->forget();

        return $saved;
    }

    /**
     * @return array<string, mixed>
     */
    protected function terms(WholesaleProfitRule $rule): array
    {
        return [
            'scope' => $rule->scope,
            'category_id' => $rule->category_id,
            'product_id' => $rule->product_id,
            'minimum_profit' => $rule->minimum_profit?->toDecimal(),
            'minimum_profit_basis_points' => $rule->minimum_profit_basis_points,
            'operational_cost' => $rule->operational_cost?->toDecimal(),
            'coupons_allowed' => $rule->coupons_allowed,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    protected function log(string $action, User $actor, WholesaleProfitRule $rule, ?array $before, array $after): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: WholesaleProfitRule::class,
            auditableId: $rule->id,
            before: $before,
            after: $after,
            module: 'payment',
            isSensitive: true,
        ));
    }
}
