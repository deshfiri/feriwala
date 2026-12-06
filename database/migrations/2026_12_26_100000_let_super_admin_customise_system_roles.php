<?php

use App\Domain\Access\Actions\ManageSystemRolePermissions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks a fixed platform role whose permissions a Super Admin has changed
 * ({@see ManageSystemRolePermissions}). While it is set,
 * {@see RolesAndPermissionsSeeder} leaves that role's permissions alone, so a
 * deploy never quietly undoes the Super Admin's choice. Resetting the role to
 * its defaults clears it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->timestamp('permissions_customized_at')->nullable()->after('archived_at');
        });
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('permissions_customized_at');
        });
    }
};
