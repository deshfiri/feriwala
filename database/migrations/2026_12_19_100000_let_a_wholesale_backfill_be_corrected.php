<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A reviewed wholesale backfill can be put right. The table stays append-only:
 * a correction is a new row that names the one it supersedes, and the latest
 * row for a line is the figure the line settles on. The wrong figure, who
 * recorded it and why stay where they were.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_item_wholesale_backfills', function (Blueprint $table) {
            $table->dropUnique(['order_item_id']);
            $table->index('order_item_id');
            $table->foreignId('supersedes_id')->nullable()->unique()->after('order_id')
                ->constrained('order_item_wholesale_backfills')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // A line corrected since has more than one row: one per line cannot come back.
        Schema::table('order_item_wholesale_backfills', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supersedes_id');
        });
    }
};
