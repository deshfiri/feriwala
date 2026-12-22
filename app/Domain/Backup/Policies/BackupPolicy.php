<?php

namespace App\Domain\Backup\Policies;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Models\User;

/**
 * Who may see the backups page, and who may change where backups go, start one
 * or turn them off. Held by the Backup Manager and, through the override, the
 * Super Admin; never a partner (§35.2).
 */
class BackupPolicy
{
    public static function canView(User $user): bool
    {
        return $user->can(self::permission(PermissionAction::View));
    }

    public static function canManage(User $user): bool
    {
        return $user->can(self::permission(PermissionAction::ManageBackups));
    }

    public static function permission(PermissionAction $action): string
    {
        return PermissionCatalogue::name(PermissionModule::Backup, $action);
    }
}
