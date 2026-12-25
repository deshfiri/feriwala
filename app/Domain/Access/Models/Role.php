<?php

namespace App\Domain\Access\Models;

use App\Domain\Access\Actions\ManageCustomRole;
use App\Domain\Access\Enums\PlatformRole;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * Spatie's own `Role` model, extended with the columns Role and Permission
 * management adds ({@see ManageCustomRole}) --
 * the package's own documented extension point (`config('permission.models.role')`),
 * not a parallel model or a parallel table.
 *
 * @property bool $is_system Whether this is one of the twenty-one seeded
 *                           {@see PlatformRole} cases, protected
 *                           from rename, permission-set drift and deletion.
 * @property string|null $description
 * @property Carbon|null $archived_at Set once, never cleared -- an archived
 *                                    custom role stays archived.
 * @property Carbon|null $permissions_customized_at When a Super Admin last changed
 *                                                  a fixed role's permissions; null
 *                                                  while it carries its defaults.
 */
class Role extends SpatieRole
{
    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'is_system' => 'boolean',
            'archived_at' => 'datetime',
            'permissions_customized_at' => 'datetime',
        ]);
    }

    /**
     * The fixed platform role this row is, or null for a custom role.
     */
    public function platformRole(): ?PlatformRole
    {
        return $this->is_system ? PlatformRole::tryFrom($this->name) : null;
    }

    /**
     * The permission names this role carries right now. A fixed role still on
     * its defaults answers from {@see PlatformRole::permissions()}, so nothing
     * changes for it until a Super Admin customises it; a customised or custom
     * role answers from its own database rows.
     *
     * @return list<string>
     */
    public function effectivePermissionNames(): array
    {
        $platformRole = $this->platformRole();

        if ($platformRole !== null && ($platformRole->grantsEverything() || $this->permissions_customized_at === null)) {
            return array_values($platformRole->permissions());
        }

        /** @var list<string> */
        return $this->permissions->pluck('name')->values()->all();
    }

    /**
     * Whether holding this role makes a second factor mandatory (§36). A fixed
     * role answers as before; a customised one, and a custom role, is judged on
     * the permissions it now carries, so adding a sensitive verb adds the
     * requirement with it.
     */
    public function requiresTwoFactor(): bool
    {
        $platformRole = $this->platformRole();

        if ($platformRole === null) {
            return PlatformRole::permissionsRequireTwoFactor($this->effectivePermissionNames());
        }

        if ($platformRole->grantsEverything() || $this->permissions_customized_at === null) {
            return $platformRole->requiresTwoFactor();
        }

        return PlatformRole::permissionsRequireTwoFactor($this->effectivePermissionNames());
    }
}
