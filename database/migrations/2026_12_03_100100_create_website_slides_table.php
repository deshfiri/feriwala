<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The home page slider of a storefront: pictures the shop arranges, each with
 * a caption (its alt text) and a link. The
 * single `websites.banner_path` stays: a shop with no slides keeps its banner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_slides', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('website_id')->constrained('websites')->cascadeOnDelete();
            $table->string('image_path', 500);
            $table->string('title', 160)->nullable();
            $table->string('link_url', 2048)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['website_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_slides');
    }
};
