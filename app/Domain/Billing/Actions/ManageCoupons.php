<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\CouponHistory;
use App\Domain\Billing\Data\CouponDetails;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Enums\DiscountType;
use App\Domain\Billing\Exceptions\CouponRefused;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Billing\Models\CouponCategory;
use App\Domain\Billing\Models\CouponEvent;
use App\Domain\Billing\Models\CouponPackage;
use App\Domain\Billing\Models\CouponPartner;
use App\Domain\Billing\Models\CouponProduct;
use App\Domain\Billing\Models\CouponVersion;
use App\Models\User;
use App\Support\Money\Money;
use Illuminate\Database\DatabaseManager;

/**
 * Banij's own coupons, issued from the admin panel (D118; Coupon Management,
 * D124): made, changed, switched on or off, archived and restored. Never
 * deleted, because a payment that used one names it.
 *
 * Every change to the terms is a new version, kept whole: a purchase names the
 * version it was made under, so nothing already bought changes when a coupon
 * does. Every change is also audited as sensitive and written into the
 * coupon's own history: revenue given away is what a reconciliation goes
 * looking for.
 */
class ManageCoupons
{
    /** 100%, in basis points. */
    public const MAXIMUM_BASIS_POINTS = 10000;

    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected CouponHistory $history,
    ) {}

    public function create(User $actor, CouponDetails $details): Coupon
    {
        $this->guard($details);

        if (Coupon::query()->withCode($details->code)->exists()) {
            throw new CouponRefused('code', __('billing.package_coupons.refused.duplicate'));
        }

        return $this->database->transaction(function () use ($actor, $details) {
            $coupon = Coupon::create([
                ...$details->attributes(),
                'version' => 1,
                'redeemed_count' => 0,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->syncPartners($coupon, $details);
            $this->syncPackages($coupon, $details);
            $this->syncCatalogue($coupon, $details);
            $this->keepVersion($coupon, $details, $actor);

            $this->history->record($coupon, CouponEvent::CREATED, actorId: $actor->id, details: ['version' => 1]);
            $this->log('billing.coupon_created', $actor, $coupon, null, $details->auditable());

            return $coupon;
        });
    }

    public function update(User $actor, Coupon $coupon, CouponDetails $details): Coupon
    {
        $this->guard($details);

        $taken = Coupon::query()->withCode($details->code)->whereKeyNot($coupon->id)->exists();

        if ($taken) {
            throw new CouponRefused('code', __('billing.package_coupons.refused.duplicate'));
        }

        return $this->database->transaction(function () use ($actor, $coupon, $details) {
            $locked = Coupon::query()->lockForUpdate()->findOrFail($coupon->id);

            // A module is chosen once: a package coupon never becomes a
            // wholesale one, or the purchases it made would read wrong.
            if ($locked->module !== $details->module()) {
                throw new CouponRefused('applies_to', __('billing.package_coupons.refused.module'));
            }

            // A total use limit below what was already used would refuse
            // nothing and read as a mistake.
            if ($details->usageLimit !== null && $details->usageLimit < $locked->redeemed_count) {
                throw new CouponRefused('usage_limit', __('billing.package_coupons.refused.limit_below_used', ['used' => $locked->redeemed_count]));
            }

            $before = CouponDetails::fromCoupon($locked)->auditable();
            $after = $details->auditable();
            $wasActive = $locked->is_active;

            // Only the switch is not part of the terms.
            $termsChanged = $before !== $after;

            $locked->forceFill([
                ...$details->attributes(),
                // An archived coupon stays off until it is restored.
                'is_active' => $details->isActive && ! $locked->isArchived(),
                'version' => $termsChanged ? $locked->version + 1 : $locked->version,
                'updated_by' => $actor->id,
            ])->save();

            if ($termsChanged) {
                $this->syncPartners($locked, $details);
                $this->syncPackages($locked, $details);
                $this->syncCatalogue($locked, $details);
                $this->keepVersion($locked, $details, $actor);
                $this->history->record($locked, CouponEvent::CHANGED, actorId: $actor->id, details: [
                    'version' => $locked->version,
                    'changed' => array_keys(array_filter($after, fn ($value, $key) => ($before[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH)),
                ]);
                $this->log('billing.coupon_updated', $actor, $locked, $before, $after);
            }

            if ($wasActive !== $locked->is_active) {
                $this->history->record($locked, $locked->is_active ? CouponEvent::SWITCHED_ON : CouponEvent::SWITCHED_OFF, actorId: $actor->id);
            }

            return $locked;
        });
    }

    /** Switch a coupon on or off. Off refuses the code from now on. */
    public function setActive(User $actor, Coupon $coupon, bool $active): Coupon
    {
        return $this->database->transaction(function () use ($actor, $coupon, $active) {
            $locked = Coupon::query()->lockForUpdate()->findOrFail($coupon->id);

            if ($locked->is_active === $active || ($active && $locked->isArchived())) {
                return $locked;
            }

            $locked->forceFill(['is_active' => $active, 'updated_by' => $actor->id])->save();

            $this->history->record($locked, $active ? CouponEvent::SWITCHED_ON : CouponEvent::SWITCHED_OFF, actorId: $actor->id);
            $this->log($active ? 'billing.coupon_switched_on' : 'billing.coupon_withdrawn', $actor, $locked, ['is_active' => ! $active], ['is_active' => $active]);

            return $locked;
        });
    }

    /**
     * Archive a coupon: switched off and put away, out of the list. Checkouts
     * already holding it keep their hold; nobody new can use it.
     */
    public function archive(User $actor, Coupon $coupon): Coupon
    {
        return $this->database->transaction(function () use ($actor, $coupon) {
            $locked = Coupon::query()->lockForUpdate()->findOrFail($coupon->id);

            if ($locked->isArchived()) {
                return $locked;
            }

            $locked->forceFill(['archived_at' => now(), 'is_active' => false, 'updated_by' => $actor->id])->save();

            $this->history->record($locked, CouponEvent::ARCHIVED, actorId: $actor->id);
            $this->log('billing.coupon_archived', $actor, $locked, ['archived' => false], ['archived' => true]);

            return $locked;
        });
    }

    /** Bring an archived coupon back, still switched off. */
    public function restore(User $actor, Coupon $coupon): Coupon
    {
        return $this->database->transaction(function () use ($actor, $coupon) {
            $locked = Coupon::query()->lockForUpdate()->findOrFail($coupon->id);

            if (! $locked->isArchived()) {
                return $locked;
            }

            $locked->forceFill(['archived_at' => null, 'updated_by' => $actor->id])->save();

            $this->history->record($locked, CouponEvent::RESTORED, actorId: $actor->id);
            $this->log('billing.coupon_restored', $actor, $locked, ['archived' => true], ['archived' => false]);

            return $locked;
        });
    }

    /**
     * @throws CouponRefused
     */
    protected function guard(CouponDetails $details): void
    {
        if ($details->code === '') {
            throw new CouponRefused('code', __('billing.package_coupons.refused.code'));
        }

        if ($details->type === DiscountType::Percentage
            && ($details->basisPoints <= 0 || $details->basisPoints > self::MAXIMUM_BASIS_POINTS)) {
            throw new CouponRefused('value', __('billing.package_coupons.refused.percent'));
        }

        if ($details->type === DiscountType::Fixed && ($details->amount === null || ! $details->amount->isPositive())) {
            throw new CouponRefused('value', __('billing.package_coupons.refused.amount'));
        }

        if ($details->effectiveUntil !== null && ! $details->effectiveUntil->isAfter($details->effectiveFrom)) {
            throw new CouponRefused('expires_at', __('billing.package_coupons.refused.dates'));
        }

        // An empty budget is no budget; one typed in must be worth something.
        foreach (['budget_total' => $details->budgetTotal, 'budget_daily' => $details->budgetDaily, 'budget_per_partner' => $details->budgetPerPartner] as $field => $budget) {
            if ($budget instanceof Money && ! $budget->isPositive()) {
                throw new CouponRefused($field, __('billing.package_coupons.refused.budget'));
            }
        }

        if (array_intersect($details->includedPartnerIds, $details->excludedPartnerIds) !== []) {
            throw new CouponRefused('excluded_partners', __('billing.package_coupons.refused.partner_both'));
        }

        if (array_intersect($details->includedProductIds, $details->excludedProductIds) !== []) {
            throw new CouponRefused('excluded_products', __('billing.package_coupons.refused.product_both'));
        }

        if (array_intersect($details->includedCategoryIds, $details->excludedCategoryIds) !== []) {
            throw new CouponRefused('excluded_categories', __('billing.package_coupons.refused.category_both'));
        }

        if (array_intersect($details->includedPackageIds, $details->excludedPackageIds) !== []) {
            throw new CouponRefused('excluded_packages', __('billing.package_coupons.refused.package_both'));
        }

        // A package coupon works on at least one kind of package purchase (D124).
        if ($details->module() === CouponModule::Package && $details->purchases === []) {
            throw new CouponRefused('purchases', __('billing.package_coupons.refused.purchases'));
        }
    }

    /** The partner lists, written to match what was saved. */
    protected function syncPartners(Coupon $coupon, CouponDetails $details): void
    {
        $coupon->partners()->delete();

        $rows = [];

        foreach ([CouponPartner::INCLUDE => $details->includedPartnerIds, CouponPartner::EXCLUDE => $details->excludedPartnerIds] as $rule => $ids) {
            foreach (array_unique($ids) as $id) {
                $rows[] = ['coupon_id' => $coupon->id, 'business_account_id' => $id, 'rule' => $rule, 'created_at' => now()];
            }
        }

        if ($rows !== []) {
            CouponPartner::query()->insert($rows);
        }
    }

    /** The package lists, written to match what was saved (D124). */
    protected function syncPackages(Coupon $coupon, CouponDetails $details): void
    {
        $coupon->packageRules()->delete();

        $rows = [];

        foreach ([CouponPackage::INCLUDE => $details->includedPackageIds, CouponPackage::EXCLUDE => $details->excludedPackageIds] as $rule => $ids) {
            foreach (array_unique($ids) as $id) {
                $rows[] = ['coupon_id' => $coupon->id, 'package_id' => $id, 'rule' => $rule, 'created_at' => now()];
            }
        }

        if ($rows !== []) {
            CouponPackage::query()->insert($rows);
        }
    }

    /** A wholesale coupon's product and category lists, written to match what was saved (D124). */
    protected function syncCatalogue(Coupon $coupon, CouponDetails $details): void
    {
        $coupon->productRules()->delete();
        $coupon->categoryRules()->delete();

        $products = [];
        $categories = [];

        foreach ([CouponProduct::INCLUDE => $details->includedProductIds, CouponProduct::EXCLUDE => $details->excludedProductIds] as $rule => $ids) {
            foreach (array_unique($ids) as $id) {
                $products[] = ['coupon_id' => $coupon->id, 'product_id' => $id, 'rule' => $rule, 'created_at' => now()];
            }
        }

        foreach ([CouponCategory::INCLUDE => $details->includedCategoryIds, CouponCategory::EXCLUDE => $details->excludedCategoryIds] as $rule => $ids) {
            foreach (array_unique($ids) as $id) {
                $categories[] = ['coupon_id' => $coupon->id, 'category_id' => $id, 'rule' => $rule, 'created_at' => now()];
            }
        }

        if ($products !== []) {
            CouponProduct::query()->insert($products);
        }

        if ($categories !== []) {
            CouponCategory::query()->insert($categories);
        }
    }

    protected function keepVersion(Coupon $coupon, CouponDetails $details, User $actor): void
    {
        CouponVersion::create([
            'coupon_id' => $coupon->id,
            'version' => $coupon->version,
            'terms' => $details->auditable(),
            'changed_by' => $actor->id,
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    protected function log(string $action, User $actor, Coupon $coupon, ?array $before, array $after): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: Coupon::class,
            auditableId: $coupon->id,
            before: $before,
            after: $after,
            module: 'payment',
            isSensitive: true,
        ));
    }
}
