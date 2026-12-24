<?php

namespace App\Domain\Billing\Policies;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Billing\Models\Coupon;
use App\Models\User;

/**
 * Who may see and shape Banij's coupons (D124).
 *
 * Platform staff only: belonging to a business account is a refusal, whatever
 * role was given, because a coupon is revenue Banij gives away. Making one,
 * changing it, archiving it and giving it to partners are separate
 * permissions under `coupon.*`.
 */
class CouponPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, PermissionAction::View);
    }

    public function view(User $user, Coupon $coupon): bool
    {
        return $this->allows($user, PermissionAction::View);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, PermissionAction::Create);
    }

    public function update(User $user, Coupon $coupon): bool
    {
        return $this->allows($user, PermissionAction::Edit);
    }

    public function archive(User $user, Coupon $coupon): bool
    {
        return $this->allows($user, PermissionAction::Archive);
    }

    public function assign(User $user, Coupon $coupon): bool
    {
        return ! $coupon->isArchived() && $this->allows($user, PermissionAction::Assign);
    }

    protected function allows(User $user, PermissionAction $action): bool
    {
        return ! $user->hasAccountMembership()
            && $user->can(PermissionCatalogue::name(PermissionModule::Coupon, $action));
    }
}
