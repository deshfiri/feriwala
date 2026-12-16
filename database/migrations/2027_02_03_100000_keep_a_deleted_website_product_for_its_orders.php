<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a product be deleted from a website (§15).
 *
 * Every order line names the selection it was sold from, and the database
 * refuses to drop one that is named. So a deleted selection stays as a record
 * nothing lists, and its orders, returns and exchanges read it as before.
 *
 * One product is on a website once — counted among the selections still there,
 * so a deleted product can be chosen again, as a new selection.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_products', function (Blueprint $table) {
            $table->softDeletes();
            $table->dropUnique(['website_id', 'product_id']);
        });

        DB::statement(
            'CREATE UNIQUE INDEX website_products_one_per_website ON website_products (website_id, product_id) WHERE deleted_at IS NULL',
        );
    }

    public function down(): void
    {
        if (DB::table('website_products')->whereNotNull('deleted_at')->exists()) {
            throw new RuntimeException('Products were deleted from websites; their selections cannot be put back by a rollback.');
        }

        DB::statement('DROP INDEX website_products_one_per_website');

        Schema::table('website_products', function (Blueprint $table) {
            $table->unique(['website_id', 'product_id']);
            $table->dropSoftDeletes();
        });
    }
};
