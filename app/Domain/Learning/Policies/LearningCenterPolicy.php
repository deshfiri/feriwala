<?php

namespace App\Domain\Learning\Policies;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Who may manage the Learning Center (decided 2026-12-14).
 *
 * Platform staff only: belonging to a business account is a refusal rather
 * than a grant, whatever role it was given. Partners only watch.
 */
class LearningCenterPolicy
{
    public static function canView(User $user): bool
    {
        return self::allows($user, PermissionAction::View);
    }

    public static function canCreate(User $user): bool
    {
        return self::allows($user, PermissionAction::Create);
    }

    public static function canEdit(User $user): bool
    {
        return self::allows($user, PermissionAction::Edit);
    }

    /** Publish now, schedule, unpublish or archive. */
    public static function canPublish(User $user): bool
    {
        return self::allows($user, PermissionAction::Publish);
    }

    public static function canDelete(User $user): bool
    {
        return self::allows($user, PermissionAction::Delete);
    }

    /**
     * @throws AuthorizationException
     */
    public static function authorize(bool $allowed, string $message = 'You may not change the Learning Center.'): void
    {
        if (! $allowed) {
            throw new AuthorizationException($message);
        }
    }

    protected static function allows(User $user, PermissionAction $action): bool
    {
        return ! $user->hasAccountMembership()
            && $user->can(PermissionCatalogue::name(PermissionModule::LearningCenter, $action));
    }
}
