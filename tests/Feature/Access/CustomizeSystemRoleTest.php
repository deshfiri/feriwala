<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\Models\Role;
use App\Domain\Audit\Models\AuditLog;
use Database\Seeders\RolesAndPermissionsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A Super Admin choosing exactly which permissions a fixed platform role
 * carries, and resetting it. Nobody else may, the Super Admin role itself is
 * untouchable, and a deploy's seeder never undoes the choice.
 */

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->superAdmin = testPlatformStaff(PlatformRole::SuperAdmin);
});

function customizeSystemRolePut(string $role, array $permissions, string $reason = 'Report viewers also approve withdrawals now')
{
    return test()->actingAs(test()->superAdmin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('admin.roles.permissions.update', $role), ['permissions' => $permissions, 'reason' => $reason]);
}

function customizeSystemRoleRow(PlatformRole $role): Role
{
    return Role::query()->where('name', $role->value)->whereNull('account_id')->firstOrFail();
}

it('lets a Super Admin add and remove a fixed role\'s permissions, and holders get them at once', function () {
    $viewer = testPlatformStaff(PlatformRole::ReportViewer);

    customizeSystemRolePut('report_viewer', ['report.view', 'withdrawal.view', 'withdrawal.approve'])
        ->assertRedirect(route('admin.roles.show', 'report_viewer'))
        ->assertSessionHasNoErrors();

    $row = customizeSystemRoleRow(PlatformRole::ReportViewer);

    expect($row->permissions_customized_at)->not->toBeNull()
        ->and($row->permissions->pluck('name')->sort()->values()->all())->toBe(['report.view', 'withdrawal.approve', 'withdrawal.view'])
        ->and($viewer->fresh()->can('withdrawal.approve'))->toBeTrue()
        ->and($viewer->fresh()->can('report.export'))->toBeFalse();

    $log = AuditLog::query()->where('action', 'access.system_role_customized')->sole();
    expect($log->after['added'])->toBe(['withdrawal.approve', 'withdrawal.view'])
        ->and($log->after['removed'])->toBe(['report.export']);
});

it('keeps a customised role through a deploy, and reset brings the defaults back', function () {
    customizeSystemRolePut('report_viewer', ['report.view'])->assertSessionHasNoErrors();

    $this->seed(RolesAndPermissionsSeeder::class);

    expect(customizeSystemRoleRow(PlatformRole::ReportViewer)->permissions->pluck('name')->all())->toBe(['report.view']);

    $this->actingAs($this->superAdmin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('admin.roles.permissions.reset', 'report_viewer'), ['reason' => 'Back to the platform default'])
        ->assertSessionHasNoErrors();

    $row = customizeSystemRoleRow(PlatformRole::ReportViewer);
    expect($row->permissions_customized_at)->toBeNull()
        ->and($row->permissions->pluck('name')->sort()->values()->all())->toBe(['report.export', 'report.view'])
        ->and(AuditLog::query()->where('action', 'access.system_role_reset')->exists())->toBeTrue();
});

it('makes a second factor mandatory once a role gains a sensitive permission', function () {
    $viewer = testPlatformStaff(PlatformRole::ReportViewer);
    expect($viewer->requiresTwoFactorAuthentication())->toBeFalse();

    customizeSystemRolePut('report_viewer', ['report.view', 'withdrawal.release_payment'])->assertSessionHasNoErrors();

    expect($viewer->fresh()->requiresTwoFactorAuthentication())->toBeTrue();
});

it('refuses anyone but a Super Admin, even one who manages roles', function () {
    $sysAdmin = testPlatformStaff(PlatformRole::SystemAdministrator);

    $this->actingAs($sysAdmin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('admin.roles.permissions.update', 'report_viewer'), ['permissions' => ['report.view'], 'reason' => 'Trying to change it'])
        ->assertForbidden();

    expect(customizeSystemRoleRow(PlatformRole::ReportViewer)->permissions_customized_at)->toBeNull();
});

it('never lets the Super Admin role be changed', function () {
    customizeSystemRolePut('super_admin', ['report.view'])->assertSessionHasErrors('permissions');

    expect(customizeSystemRoleRow(PlatformRole::SuperAdmin)->permissions_customized_at)->toBeNull();
});

it('refuses an unknown permission and a missing reason', function () {
    customizeSystemRolePut('report_viewer', ['report.view', 'nothing.like_this'])->assertSessionHasErrors('permissions.1');

    $this->actingAs($this->superAdmin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('admin.roles.permissions.update', 'report_viewer'), ['permissions' => ['report.view']])
        ->assertSessionHasErrors('reason');
});

it('wants the password confirmed', function () {
    $this->actingAs($this->superAdmin)
        ->put(route('admin.roles.permissions.update', 'report_viewer'), ['permissions' => ['report.view'], 'reason' => 'No fresh password'])
        ->assertRedirect(route('password.confirm'));
});

it('shows a Super Admin the checklist, and others the read-only view', function () {
    customizeSystemRolePut('report_viewer', ['report.view'])->assertSessionHasNoErrors();

    $this->actingAs($this->superAdmin)
        ->get(route('admin.roles.show', 'report_viewer'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('can.customize', true)
            ->where('role.is_customized', true)
            ->where('role.permission_count', 1)
            ->where('assignedPermissionNames', ['report.view']));

    $this->actingAs($this->superAdmin)
        ->get(route('admin.roles.show', 'super_admin'))
        ->assertInertia(fn (Assert $page) => $page->where('can.customize', false));

    $this->actingAs(testPlatformStaff(PlatformRole::SystemAdministrator))
        ->get(route('admin.roles.show', 'report_viewer'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('can.customize', false)
            ->where('editablePermissionGroups', null)
            ->where('permissionGroups.0.module', fn ($module) => is_string($module)));
});
