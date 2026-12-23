<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The wholesale minimum order rules an order was placed under (D116).
 *
 * Kept on the order so a later change to Admin → Settings → Wholesale order
 * settings never reaches back into it: changing the order is held to the rules
 * it was placed with. Null on every order placed before, which had no such
 * rules and so are held only to each product's own minimum. Adds a column and
 * changes no data; safe to run again and to roll back.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('orders', 'wholesale_minimums')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->json('wholesale_minimums')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('orders', 'wholesale_minimums')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('wholesale_minimums');
        });
    }
};
