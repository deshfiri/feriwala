<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Who at Banij assigned a package to an account still being set up (D103).
 *
 * Set only on a subscription an administrator chose for the partner: the
 * partner is then not asked to choose a package, and cannot swap it. Null on
 * every existing row, which is what they were: chosen by the partner. Adds a
 * column and changes no data, so it is safe to run again and to roll back.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('user_packages', 'assigned_by')) {
            return;
        }

        Schema::table('user_packages', function (Blueprint $table): void {
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('user_packages', 'assigned_by')) {
            return;
        }

        Schema::table('user_packages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('assigned_by');
        });
    }
};
