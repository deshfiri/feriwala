<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a storefront shows that is kept in Banij rather than on the shop:
 *
 * - links to the shop's social media accounts, keyed by network;
 * - a favicon, stored like the logo and banner;
 * - an image for each of the shop's own categories.
 *
 * Additive and reversible; no existing row is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->jsonb('social_links')->nullable();
            $table->string('favicon_path')->nullable();
        });

        Schema::table('website_categories', function (Blueprint $table) {
            $table->string('image_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('website_categories', function (Blueprint $table) {
            $table->dropColumn('image_path');
        });

        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn(['social_links', 'favicon_path']);
        });
    }
};
