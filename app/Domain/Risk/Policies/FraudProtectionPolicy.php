<?php

namespace App\Domain\Risk\Policies;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Models\User;

/**
 * Who may work with fraud protection (D47). Platform staff only: the ordered
 * `Gate::before` refuses these to anybody who trades on Banij, whatever they
 * have been handed.
 */
class FraudProtectionPolicy
{
    public const ABILITY_PREFIX = 'fraud_protection.';

    public static function isFraudAbility(string $ability): bool
    {
        return str_starts_with($ability, self::ABILITY_PREFIX);
    }

    public static function canView(User $user): bool
    {
        return self::can($user, PermissionAction::View);
    }

    /** Let held orders through or cancel them, and keep the lists. */
    public static function canReview(User $user): bool
    {
        return self::can($user, PermissionAction::Edit);
    }

    /** Stop a customer's orders, cash on delivery or coupons by number (D137). */
    public static function canRestrictCustomers(User $user): bool
    {
        return self::can($user, PermissionAction::Restrict);
    }

    public static function canManageSettings(User $user): bool
    {
        return self::can($user, PermissionAction::ManageSettings);
    }

    public static function canManageCouriers(User $user): bool
    {
        return self::can($user, PermissionAction::ManageIntegrations);
    }

    protected static function can(User $user, PermissionAction $action): bool
    {
        return $user->can(PermissionCatalogue::name(PermissionModule::FraudProtection, $action));
    }
}
