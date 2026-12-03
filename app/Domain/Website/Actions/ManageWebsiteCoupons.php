<?php

namespace App\Domain\Website\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Website\Data\WebsiteCouponDetails;
use App\Domain\Website\Enums\WebsiteCouponScope;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCoupon;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * A website's own coupons: make, change, switch on or off, and remove them (D44).
 *
 * Every change is audited and tells the storefront to read its site again, so
 * the coupon box appears and goes with the coupons. An order already placed
 * keeps the code and the discount it was placed with.
 */
class ManageWebsiteCoupons
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected AnnounceWebsiteUpdated $announce,
    ) {}

    /**
     * @throws WebsiteRefused
     */
    public function create(Website $website, User $actor, WebsiteCouponDetails $details): WebsiteCoupon
    {
        $this->assertEditable($website);

        $coupon = $this->save(new WebsiteCoupon(['website_id' => $website->id]), $details);

        $this->record($website, $actor, 'website.coupon_created', $coupon);

        return $coupon;
    }

    /**
     * @throws WebsiteRefused
     */
    public function update(WebsiteCoupon $coupon, User $actor, WebsiteCouponDetails $details): WebsiteCoupon
    {
        $this->assertEditable($coupon->website);

        $coupon = $this->save($coupon, $details);

        $this->record($coupon->website, $actor, 'website.coupon_updated', $coupon);

        return $coupon;
    }

    /**
     * @throws WebsiteRefused
     */
    public function setActive(WebsiteCoupon $coupon, User $actor, bool $active): void
    {
        $this->assertEditable($coupon->website);

        $coupon->forceFill(['is_active' => $active])->save();

        $this->record($coupon->website, $actor, $active ? 'website.coupon_enabled' : 'website.coupon_disabled', $coupon);
    }

    /**
     * @throws WebsiteRefused
     */
    public function remove(WebsiteCoupon $coupon, User $actor): void
    {
        $website = $coupon->website;

        $this->assertEditable($website);

        $coupon->delete();

        $this->record($website, $actor, 'website.coupon_removed', $coupon);
    }

    /**
     * @throws WebsiteRefused
     */
    protected function save(WebsiteCoupon $coupon, WebsiteCouponDetails $details): WebsiteCoupon
    {
        try {
            return DB::transaction(function () use ($coupon, $details): WebsiteCoupon {
                $coupon->forceFill($details->attributes())->save();

                $scope = $details->appliesTo;

                // Only the kind chosen is kept: what another kind listed is dropped.
                $coupon->products()->sync($scope === WebsiteCouponScope::Products ? $details->productIds : []);
                $coupon->categories()->sync($scope === WebsiteCouponScope::Categories ? $details->categoryIds : []);
                $coupon->brands()->sync($scope === WebsiteCouponScope::Brands ? $details->brandIds : []);

                return $coupon;
            });
        } catch (UniqueConstraintViolationException) {
            throw WebsiteRefused::couponCodeTaken();
        }
    }

    protected function record(Website $website, User $actor, string $action, WebsiteCoupon $coupon): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: Website::class,
            auditableId: $website->id,
            after: [
                'coupon' => $coupon->code,
                'type' => $coupon->type->value,
                'amount_off' => $coupon->amount_off?->toDecimal(),
                'percent_off' => $coupon->percent_off,
                'applies_to' => $coupon->applies_to->value,
                'is_active' => $coupon->is_active,
            ],
            accountId: $website->business_account_id,
            module: 'website',
        ));

        $this->announce->handle($website);
    }

    /**
     * @throws WebsiteRefused
     */
    protected function assertEditable(Website $website): void
    {
        if ($website->status->isTerminal()) {
            throw WebsiteRefused::notEditable();
        }
    }
}
