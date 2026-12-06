<?php

namespace App\Domain\Access\Actions;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\Models\Permission;
use App\Domain\Access\Models\Role;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use Spatie\Permission\PermissionRegistrar;

/**
 * A Super Admin choosing exactly which permissions one of the fixed platform
 * roles carries, and putting it back to its defaults.
 *
 * Only a Super Admin, and never the Super Admin role itself, which holds the
 * whole catalogue by definition. `Gate::before` lets a Super Admin past every
 * policy, so the actor is checked here, in the Action, not only at the route.
 *
 * A customised role is marked `permissions_customized_at`, and
 * {@see RolesAndPermissionsSeeder} then leaves its permissions alone, so a
 * deploy never undoes the choice. A permission added to the catalogue later
 * reaches a customised role only when a Super Admin ticks it. Resetting syncs
 * the role back to {@see PlatformRole::permissions()} and clears the mark.
 */
class ManageSystemRolePermissions
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  list<string>  $permissionNames
     */
    public function update(User $actor, PlatformRole $platformRole, array $permissionNames, string $reason): Role
    {
        $this->guard($actor, $platformRole, $reason);

        $permissionNames = array_values(array_unique($permissionNames));
        $this->assertKnown($permissionNames);

        return $this->database->transaction(function () use ($actor, $platformRole, $permissionNames, $reason) {
            $role = $this->lockedRole($platformRole);
            $before = $role->effectivePermissionNames();

            $role->forceFill(['permissions_customized_at' => now()])->save();
            $role->syncPermissions($permissionNames);
            $this->forgetCache();

            sort($permissionNames);
            sort($before);

            $this->audit->handle(new AuditEntry(
                action: 'access.system_role_customized',
                actorId: $actor->id,
                auditableType: Role::class,
                auditableId: $role->id,
                before: ['permissions' => $before],
                after: [
                    'permissions' => $permissionNames,
                    'added' => array_values(array_diff($permissionNames, $before)),
                    'removed' => array_values(array_diff($before, $permissionNames)),
                ],
                reason: $reason,
                module: 'access',
                isSensitive: true,
            ));

            return $role->refresh();
        });
    }

    public function reset(User $actor, PlatformRole $platformRole, string $reason): Role
    {
        $this->guard($actor, $platformRole, $reason);

        return $this->database->transaction(function () use ($actor, $platformRole, $reason) {
            $role = $this->lockedRole($platformRole);

            if ($role->permissions_customized_at === null) {
                throw new InvalidArgumentException('This role already carries its default permissions.');
            }

            /** @var list<string> $before */
            $before = $role->permissions->pluck('name')->sort()->values()->all();
            $defaults = array_values($platformRole->permissions());

            $role->forceFill(['permissions_customized_at' => null])->save();
            $role->syncPermissions($defaults);
            $this->forgetCache();

            sort($defaults);

            $this->audit->handle(new AuditEntry(
                action: 'access.system_role_reset',
                actorId: $actor->id,
                auditableType: Role::class,
                auditableId: $role->id,
                before: ['permissions' => $before],
                after: ['permissions' => $defaults],
                reason: $reason,
                module: 'access',
                isSensitive: true,
            ));

            return $role->refresh();
        });
    }

    protected function guard(User $actor, PlatformRole $platformRole, string $reason): void
    {
        if (! $actor->hasRole(PlatformRole::SuperAdmin->value)) {
            throw new InvalidArgumentException('Only a Super Admin may change the permissions of a platform role.');
        }

        if ($platformRole->grantsEverything()) {
            throw new InvalidArgumentException('The Super Admin role always holds every permission and cannot be changed.');
        }

        if (trim($reason) === '') {
            throw new InvalidArgumentException('This action requires a recorded reason.');
        }
    }

    /**
     * @param  list<string>  $permissionNames
     */
    protected function assertKnown(array $permissionNames): void
    {
        $known = Permission::query()
            ->where('guard_name', 'web')
            ->whereNull('archived_at')
            ->whereIn('name', $permissionNames)
            ->pluck('name')
            ->all();

        $unknown = array_diff($permissionNames, $known);

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown or archived permission: '.implode(', ', $unknown).'.');
        }
    }

    protected function lockedRole(PlatformRole $platformRole): Role
    {
        /** @var Role $role */
        $role = Role::query()
            ->where('name', $platformRole->value)
            ->where('guard_name', 'web')
            ->whereNull('account_id')
            ->where('is_system', true)
            ->lockForUpdate()
            ->firstOrFail();

        return $role;
    }

    protected function forgetCache(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
